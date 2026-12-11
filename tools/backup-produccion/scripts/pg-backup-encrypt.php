<?php

declare(strict_types=1);

// Backup de la base de producción: pg_dump custom + pg_dump schema-only,
// cada uno cifrado en sobre AES-256-GCM con clave en custodia separada.
// PGPASSWORD viaja sólo por entorno del proceso hijo; nunca en comandos.
//
// Uso: php pg-backup-encrypt.php <dbEnvFile> <pgBinDir> <runId> <workDir> <keyDir>
//   dbEnvFile: env con PRODUCTION_DATABASE_URL
//   pgBinDir:  directorio bin de PostgreSQL 17 (psql/pg_dump)
//   runId:     identificador único de recuperación (ej. 20261210T030000Z-abcd1234)
//   workDir:   directorio de evidencia del run (debe ser nuevo/vacío)
//   keyDir:    directorio de claves FUERA del workDir, fuera del repo y de
//              cualquier worktree git (se verifica antes de escribir)
//
// Endurecimientos (2026-12-04):
//  - no sobrescribe runs, sobres ni claves existentes;
//  - backup-work/ (intermedios en claro) con ACL restringida y borrado
//    garantizado en éxito Y en fallo (finally);
//  - la captura de verificación (conteos + fingerprints de filas +
//    secuencias) es FATAL si falla o queda incompleta — nunca se continúa
//    con arrays vacíos tras una advertencia;
//  - fingerprints de filas = representación determinista (row_to_json +
//    orden canónico + SHA256), sólo el hash queda en el manifiesto.

[$script, $dbEnvFile, $pgBinDir, $runId, $workDir, $keyDir] = $argv + [null, null, null, null, null, null];
if (!$dbEnvFile || !$pgBinDir || !$runId || !$workDir || !$keyDir) {
    fwrite(STDERR, "Uso: pg-backup-encrypt.php <dbEnvFile> <pgBinDir> <runId> <workDir> <keyDir>\n");
    exit(2);
}
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
    fwrite(STDERR, "ERROR: runId con formato inválido\n");
    exit(2);
}
require __DIR__ . '/backup-common.php';

$secrets = [];
$commandLog = [];
$backupWork = $workDir . '/backup-work';
$failure = null;

try {
    // ---- Custodia de rutas ANTES de crear nada --------------------------------
    $keyIsolation = assert_key_dir_isolated($keyDir, $workDir);
    assert_outputs_fresh([
        $workDir . '/postgresql-backup.encrypted.json',
        $workDir . '/postgresql-schema-backup.encrypted.json',
        $workDir . '/pg-backup-manifest.json',
        $keyDir . '/postgresql-backup-key-' . $runId . '.bin',
        $keyDir . '/postgresql-schema-key-' . $runId . '.bin',
    ]);
    ensure_dir($workDir);
    ensure_private_dir($backupWork);
    ensure_dir($keyDir);
    acl_restrict_or_fail($keyDir, true, true);
    log_event($workDir, 'pg_backup_layout_verified', $keyIsolation);

    $totalStart = microtime(true);
    $env = parse_dotenv_secure($dbEnvFile);
    $db = parse_database_url($env['PRODUCTION_DATABASE_URL'] ?? '');
    $secrets[] = $db['password'];
    if ($db['password'] === '') {
        throw new RuntimeException('PRODUCTION_DATABASE_URL sin contraseña');
    }

    // Identidad efectiva antes de dumpear.
    $pdo = pdo_connect_readonly(pdo_pgsql_dsn($db), $db['user'], $db['password']);
    $ident = $pdo->query(
        "SELECT current_database() AS db, current_user AS usr,
                current_setting('server_version') AS pg,
                host(inet_server_addr()) AS proxy_host"
    )->fetch(PDO::FETCH_ASSOC);
    $pdo->exec('ROLLBACK');
    if (!$ident || $ident['db'] !== $db['database'] || $ident['usr'] !== $db['user']) {
        throw new RuntimeException('Identidad efectiva no coincide con la URL de conexión');
    }
    log_event($workDir, 'pg_backup_identity_verified', $ident);

    $pgDump = $pgBinDir . '/pg_dump.exe';
    $conninfo = pg_conninfo($db, true);
    $childEnv = ['PGPASSWORD' => $db['password']];

    $runCmd = static function (array $command, string $label) use (&$commandLog, &$secrets, $workDir, $childEnv): array {
        $result = run_command($command, null, 900, $childEnv);
        $safe = $result;
        $safe['stdout'] = sanitize_text($safe['stdout'], $secrets);
        $safe['stderr'] = sanitize_text($safe['stderr'], $secrets);
        $safe['label'] = $label;
        $commandLog[] = $safe;
        return require_command_success($result, $label, $secrets);
    };

    // 1) Dump custom (datos + esquema) ------------------------------------------
    $dumpStart = utc_now();
    $plainDump = $backupWork . '/postgresql-plain.dump';
    $runCmd([
        $pgDump, '--format=custom', '--no-owner', '--no-privileges',
        '--dbname=' . $conninfo, '-f', $plainDump,
    ], 'pg-dump-custom');
    $dumpEnd = utc_now();
    $dumpBytes = filesize($plainDump);
    $dumpSha = sha256_file($plainDump);
    if ($dumpBytes === false || $dumpSha === false) {
        throw new RuntimeException('No se pudo medir el dump');
    }

    $dumpPlain = file_get_contents($plainDump);
    if ($dumpPlain === false) {
        throw new RuntimeException('No se pudo leer el dump generado');
    }
    $dbBackup = encrypt_bytes_to_envelope(
        $dumpPlain,
        $workDir . '/postgresql-backup.encrypted.json',
        $keyDir . '/postgresql-backup-key-' . $runId . '.bin',
        'pallet-control-prod-postgresql-backup-v1|' . $runId,
        $dumpSha
    );
    unset($dumpPlain);
    delete_own_temp_file($plainDump);
    log_event($workDir, 'postgresql_dump_encrypted', ['sha256' => $dbBackup['sha256'], 'bytes' => $dumpBytes]);

    // 2) Dump schema-only (referencia para verificación de restauración) --------
    $plainSchema = $backupWork . '/postgresql-schema.sql';
    $runCmd([
        $pgDump, '--schema-only', '--no-owner', '--no-privileges',
        '--restrict-key=palletprodbackupfixedkey17',
        '--dbname=' . $conninfo, '-f', $plainSchema,
    ], 'pg-dump-schema-only');
    $schemaBytes = filesize($plainSchema);
    $schemaSha = sha256_file($plainSchema);
    $schemaPlain = file_get_contents($plainSchema);
    if ($schemaPlain === false) {
        throw new RuntimeException('No se pudo leer el schema dump');
    }
    $schemaBackup = encrypt_bytes_to_envelope(
        $schemaPlain,
        $workDir . '/postgresql-schema-backup.encrypted.json',
        $keyDir . '/postgresql-schema-key-' . $runId . '.bin',
        'pallet-control-prod-postgresql-schema-v1|' . $runId,
        $schemaSha
    );
    unset($schemaPlain);
    delete_own_temp_file($plainSchema);
    log_event($workDir, 'postgresql_schema_encrypted', ['sha256' => $schemaBackup['sha256'], 'bytes' => $schemaBytes]);

    // 2b) Captura de verificación: conteos + fingerprints de filas + secuencias.
    //     FATAL si falla o queda incompleta: la restauración depende de este
    //     snapshot para acreditar integridad; no se admiten arrays vacíos.
    $pdo2 = pdo_connect_readonly(pdo_pgsql_dsn($db), $db['user'], $db['password']);
    $tableCounts = [];
    $tableFingerprints = [];
    $seqStates = [];
    try {
        $tables = $pdo2->query(
            "SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename"
        )->fetchAll(PDO::FETCH_COLUMN);
        $tableFingerprints = capture_table_fingerprints($pdo2);
        foreach ($tableFingerprints as $t => $fp) {
            $tableCounts[$t] = $fp['row_count'];
        }
        $publicTableCount = count($tables);
        $fpProblems = validate_fingerprints($tableFingerprints, $publicTableCount);
        if ($fpProblems !== []) {
            throw new RuntimeException('Captura de verificación incompleta: ' . implode('; ', $fpProblems));
        }
        $seqs = $pdo2->query(
            "SELECT sequencename FROM pg_sequences WHERE schemaname='public' ORDER BY sequencename"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($seqs as $s) {
            $row = $pdo2->query('SELECT last_value, is_called FROM ' . quote_ident((string)$s))->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new RuntimeException('Secuencia sin estado legible: ' . $s);
            }
            $seqStates[$s] = $row;
        }
        $pdo2->exec('ROLLBACK');
    } catch (Throwable $e) {
        throw new RuntimeException('Captura de verificación falló o quedó incompleta (backup abortado): ' . $e->getMessage());
    }

    // 3) Manifiesto del run ------------------------------------------------------
    $manifest = [
        'run_id' => $runId,
        'created_at' => utc_now(),
        'dump_window_utc' => ['start' => $dumpStart, 'end' => $dumpEnd],
        'target' => [
            'database' => $db['database'],
            'user' => $db['user'],
            'host' => $db['host'],
            'port' => $db['port'],
            'server_version' => $ident['pg'] ?? null,
        ],
        'pg_dump' => [
            'binary' => $pgDump,
            'version' => $runCmd([$pgDump, '--version'], 'pg-dump-version')['stdout'],
        ],
        'postgresql_dump' => [
            'format' => 'custom',
            'plaintext_sha256' => $dumpSha,
            'plaintext_bytes' => $dumpBytes,
            'envelope' => 'postgresql-backup.encrypted.json',
            'envelope_sha256' => $dbBackup['sha256'],
            'key_file' => basename($dbBackup['key_path']),
            'key_acl' => $dbBackup['key_acl'],
        ],
        'postgresql_schema' => [
            'format' => 'plain schema-only',
            'plaintext_sha256' => $schemaSha,
            'plaintext_bytes' => $schemaBytes,
            'envelope' => 'postgresql-schema-backup.encrypted.json',
            'envelope_sha256' => $schemaBackup['sha256'],
            'key_file' => basename($schemaBackup['key_path']),
            'key_acl' => $schemaBackup['key_acl'],
        ],
        'verification_snapshot' => [
            'captured_at' => utc_now(),
            'capture' => 'fatal-on-incomplete: conteos + fingerprints SHA256 de filas (row_to_json canonico) + secuencias, en una sola transaccion READ ONLY',
            'consistency_note' => 'el snapshot se lee despues del dump; su equivalencia con el punto del dump exige escritores congelados acreditados (writers-check.php --assert con atestacion). Si el snapshot detecta deriva respecto al dump, la restauracion lo reporta como diferencia de fingerprints.',
            'table_counts' => $tableCounts,
            'table_fingerprints' => $tableFingerprints,
            'sequence_states' => $seqStates,
        ],
        'key_dir_isolation' => $keyIsolation,
        'encryption' => 'AES-256-GCM envelopes; keys raw 32-byte in separate keyDir',
        'consistency' => 'pg_dump snapshot; requires frozen writers (writers-check.php --assert + freeze attestation) beforehand',
        'elapsed_ms' => (int)round((microtime(true) - $totalStart) * 1000),
        'commands' => $commandLog,
    ];
    write_json($workDir . '/pg-backup-manifest.json', $manifest);
    log_event($workDir, 'pg_backup_finished', ['run_id' => $runId]);

    echo "OK run_id={$runId} dump_bytes={$dumpBytes} dump_sha256={$dumpSha}\n";
    echo "tables={$publicTableCount} fingerprints_ok sequences=" . count($seqStates) . "\n";
    echo "envelopes: postgresql-backup.encrypted.json + postgresql-schema-backup.encrypted.json\n";
    echo "keys en: {$keyDir} (fuera del workDir — copiar a custodia separada)\n";
} catch (Throwable $e) {
    $failure = $e;
} finally {
    // Limpieza de intermedios en claro SIEMPRE (éxito y fallo).
    // OJO: exit() dentro de catch NO ejecuta finally en PHP; por eso el
    // fallo se captura en $failure y fail_lab se llama después.
    // Se conservan sobres, manifiestos y logs como evidencia saneada.
    if (is_dir($backupWork)) {
        delete_tree($backupWork);
        if (is_dir($workDir)) {
            log_event($workDir, 'plaintext_intermediates_cleaned', ['dir' => 'backup-work', 'after_failure' => $failure !== null]);
        }
    }
}
if ($failure !== null) {
    fail_lab($workDir, $failure->getMessage(), $secrets);
}
