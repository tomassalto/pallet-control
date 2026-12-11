<?php

declare(strict_types=1);

// Restauración AISLADA de un run de respaldo productivo — fase TÉCNICA.
// - DB: pg_restore sobre RESTORE_DATABASE_URL (base vacía verificada,
//   nunca el origen del manifiesto).
// - Esquema: dump schema-only restaurado vs. esquema respaldado; se
//   conservan las diferencias CRUDAS y sólo se admite equivalencia
//   canonicalizada para divergencias justificadas documentadas.
// - Datos: conteos + secuencias + fingerprints SHA256 de filas
//   (representación determinista) — todo ANTES de cualquier remapeo.
//   La captura de verificación del manifiesto es obligatoria y completa.
// - Objetos: destino seleccionado de un registro de destinos
//   EXPLÍCITAMENTE autorizados (nunca lista de prohibidos); identidad e
//   aislamiento verificados antes de escribir. Tipos: 'local' (directorio
//   privado local) y 's3' (bucket aislado). 'pallet-control' y el bucket
//   origen del respaldo están prohibidos.
// - TODOS los destinos (DB y objetos) se resuelven y verifican ANTES de
//   ejecutar pg_restore o escribir datos restaurados. El destino DB exige
//   autorización explícita de host/puerto/base/rol en el registro
//   (database_targets), no sólo exclusión de producción.
// - Remapea paths en las 3 tablas de fotos (transaccional).
//
// Uso: php restore-rehearsal.php <workDir> <keyDir> <pgBinDir>
//      <targetDbEnvFile> <targetsRegistryFile> <backendPath> <restorePrefix>
//      [--target <id>]
//   targetDbEnvFile:   env con RESTORE_DATABASE_URL (postgres(ql)://...)
//   targetsRegistryFile: JSON de destinos autorizados — 'targets' (objetos)
//                      y 'database_targets' (DB: host/puerto/base/rol);
//                      ver load_restore_targets_registry en backup-common.php
//   restorePrefix:     DEBE ser 'dr-restore/<runId>' (el prefijo fijado en
//                      el respaldo de objetos)
//
// Resultado: RESTORE_TECHNICO_OK acredita la restauración técnica.
// La RECUPERACIÓN FUNCIONAL acreditada exige además functional-acceptance.php
// (Laravel/modelos/Storage) — no es un paso opcional posterior informal.
//
// PROHIBIDO apuntar RESTORE_DATABASE_URL a producción ni el bucket R2 a
// 'pallet-control' o al bucket origen: el script lo rechaza. La
// restauración jamás se conecta a integraciones productivas.

[$script, $workDir, $keyDir, $pgBinDir, $dbEnvFile, $targetsFile, $backendPath, $restorePrefix] =
    $argv + [null, null, null, null, null, null, null, null];
$args = array_slice($argv, 8);
$wantedTarget = null;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--target' && isset($args[$i + 1])) {
        $wantedTarget = $args[$i + 1];
        $i++;
    }
}
if (!$workDir || !$keyDir || !$pgBinDir || !$dbEnvFile || !$targetsFile || !$backendPath || !$restorePrefix) {
    fwrite(STDERR, "Uso: restore-rehearsal.php <workDir> <keyDir> <pgBinDir> <targetDbEnvFile> <targetsRegistryFile> <backendPath> <restorePrefix> [--target <id>]\n");
    exit(2);
}
require $backendPath . '/vendor/autoload.php';
require __DIR__ . '/backup-common.php';

$report = ['started_at' => utc_now(), 'phases' => []];
$restoreInput = $workDir . '/restore-input';
$failure = null;
$secrets = [];

$fail = static function (string $msg, array $extraSecrets = []) use ($workDir, &$report, &$secrets): never {
    $allSecrets = array_merge($secrets, $extraSecrets);
    $report['finished_at'] = utc_now();
    $report['result'] = 'FAIL';
    $report['error'] = sanitize_text($msg, $allSecrets);
    // Nunca sobrescribir un restore-report.json existente: la evidencia de
    // un intento previo se preserva y el fallo se registra aparte.
    $reportPath = $workDir . '/restore-report.json';
    if (!is_file($reportPath)) {
        @write_json($reportPath, $report);
    } else {
        @write_json(
            $workDir . '/restore-report-failed-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3)) . '.json',
            $report
        );
    }
    fwrite(STDERR, "ERROR: " . sanitize_text($msg, $allSecrets) . "\n");
    exit(1);
};

try {
    // ---- 0) Guardas de run y custodia de rutas --------------------------------
    $pgManifestPath = $workDir . '/pg-backup-manifest.json';
    $objManifestPath = $workDir . '/object-manifest-plaintext-copy.json';
    foreach ([$pgManifestPath, $objManifestPath] as $p) {
        if (!is_file($p)) {
            $fail('Falta manifiesto requerido: ' . basename($p));
        }
    }
    $pgManifest = read_json($pgManifestPath);
    $objManifest = read_json($objManifestPath);
    $runId = (string)($pgManifest['run_id'] ?? '');
    if ($runId === '' || $runId !== ($objManifest['recovery_id'] ?? '')) {
        $fail('run_id inconsistente entre manifiestos pg y objetos');
    }

    // El prefijo de restauración queda fijado por el respaldo de objetos.
    $expectedPrefix = 'dr-restore/' . $runId;
    if (trim($restorePrefix, '/') !== $expectedPrefix) {
        $fail("restorePrefix debe ser '{$expectedPrefix}' (fijado en el respaldo de objetos)");
    }
    if (str_contains($restorePrefix, '..')) {
        $fail('restorePrefix inválido');
    }

    // No sobrescribir evidencia de intentos previos.
    assert_outputs_fresh([
        $workDir . '/restore-report.json',
        $workDir . '/path-map.json',
        $workDir . '/restore-command-log.json',
        $workDir . '/functional-acceptance-report.json',
        $restoreInput,
    ]);
    $keyIsolation = assert_key_dir_isolated($keyDir, $workDir, [dirname($backendPath)]);
    $report['phases']['layout'] = ['key_dir_isolation' => $keyIsolation];

    $pgDumpEnv = $keyDir . '/postgresql-backup-key-' . $runId . '.bin';
    $pgSchemaEnv = $keyDir . '/postgresql-schema-key-' . $runId . '.bin';
    $objEnv = $keyDir . '/object-backup-key-' . $runId . '.bin';
    foreach ([$pgDumpEnv, $pgSchemaEnv, $objEnv] as $k) {
        if (!is_file($k)) {
            $fail('Falta clave de backup: ' . basename($k));
        }
    }

    // ---- 1) Destinos autorizados: resolución y verificación ANTES de escribir --
    // Ni pg_restore ni los objetos restaurados pueden ejecutarse hasta que
    // AMBOS destinos (DB y objetos) estén resueltos y verificados contra el
    // registro de autorizados. Todo lo que sigue hasta el final de esta
    // sección son lecturas/verificaciones; la primera escritura es pg_restore.
    $dbEnv = parse_dotenv_secure($dbEnvFile);
    $targetUrl = $dbEnv['RESTORE_DATABASE_URL'] ?? '';
    if ($targetUrl === '') {
        $fail('Falta RESTORE_DATABASE_URL en ' . basename($dbEnvFile));
    }
    $target = parse_database_url($targetUrl);
    $secrets[] = $target['password'];

    // Aislamiento: nunca el origen del respaldo ni el host productivo conocido.
    $srcTarget = $pgManifest['target'] ?? [];
    if (($srcTarget['host'] ?? '') !== ''
        && strcasecmp((string)$srcTarget['host'], (string)$target['host']) === 0
        && (string)$srcTarget['database'] === (string)$target['database']) {
        $fail('RESTORE_DATABASE_URL apunta al mismo host+base del respaldo (origen); la restauración debe ser aislada');
    }
    $prodHostHint = 'ep-wandering-smoke-aqeojm0u';
    if (str_contains((string)$target['host'], $prodHostHint)) {
        $fail('RESTORE_DATABASE_URL apunta al host productivo conocido; restauración debe ser aislada');
    }

    // 1a) Autorización explícita del destino DB: host/puerto/base/rol deben
    // coincidir nominalmente con un database_targets autorizado. Se evalúa
    // ANTES de conectar: sin autorización no hay ni conexión.
    $targetsRegistry = load_restore_targets_registry($targetsFile);
    $dbAuth = select_restore_db_target($targetsRegistry, $target);
    $report['db_target_authorization'] = [
        'id' => $dbAuth['id'],
        'host' => $dbAuth['host'],
        'port' => (int)($dbAuth['port'] ?? 5432),
        'database' => $dbAuth['database'],
        'role' => $dbAuth['role'],
        'isolation_basis' => $dbAuth['isolation_basis'],
        'authorized_by' => $targetsRegistry['authorized_by'],
        'authorized_at_utc' => $targetsRegistry['authorized_at_utc'],
    ];

    // 1b) Destino de objetos: selección + validación completa del spec.
    // 'local': aislamiento en ambos sentidos + git + prefijo vacío si existe
    // (sin crear nada todavía). 's3': campos, bucket no prohibido, env del
    // destino, endpoint exacto y probes de sólo lectura (prefijo vacío).
    // Ninguna de estas verificaciones escribe datos restaurados.
    $targetSpec = select_restore_target($targetsRegistry, $wantedTarget);
    $sourceBucket = (string)($objManifest['bucket'] ?? '');
    $objectStore = null;   // ['type'=>'s3', client, bucket] | ['type'=>'local', root]
    if ($targetSpec['type'] === 's3') {
        foreach (['bucket', 'endpoint_host', 'env_file'] as $f) {
            if (!is_string($targetSpec[$f] ?? null) || trim($targetSpec[$f]) === '') {
                $fail("Destino s3 '{$targetSpec['id']}' sin campo {$f}");
            }
        }
        $destBucket = $targetSpec['bucket'];
        if ($destBucket === 'pallet-control' || ($sourceBucket !== '' && $destBucket === $sourceBucket)) {
            $fail("El bucket de restauración '{$destBucket}' está prohibido (producción/origen)");
        }
        $r2Env = parse_dotenv_secure($targetSpec['env_file']);
        foreach (['R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENDPOINT'] as $req) {
            if (empty($r2Env[$req])) {
                $fail("Falta {$req} en el env R2 del destino autorizado");
            }
        }
        $secrets = array_merge($secrets, [$r2Env['R2_ACCESS_KEY_ID'], $r2Env['R2_SECRET_ACCESS_KEY']]);
        // Identidad: el endpoint del env debe ser EXACTAMENTE el autorizado.
        $envHost = strtolower((string)parse_url($r2Env['R2_ENDPOINT'], PHP_URL_HOST));
        if ($envHost !== strtolower($targetSpec['endpoint_host'])) {
            $fail("R2_ENDPOINT del env ({$envHost}) no coincide con el endpoint autorizado ({$targetSpec['endpoint_host']})");
        }
        $s3 = make_s3_client($r2Env);
        // Aislamiento/verificación ANTES de escribir: probe de acceso y
        // prefijo de este run debe estar vacío.
        $s3->listObjectsV2(['Bucket' => $destBucket, 'MaxKeys' => 1]);
        $prefixProbe = $s3->listObjectsV2(['Bucket' => $destBucket, 'Prefix' => 'dr-restore/' . $runId . '/', 'MaxKeys' => 1]);
        if (((int)($prefixProbe['KeyCount'] ?? 0)) > 0) {
            $fail("El prefijo 'dr-restore/{$runId}/' ya tiene objetos en el bucket aislado; se exige vacío para este run");
        }
        $objectStore = ['type' => 's3', 'client' => $s3, 'bucket' => $destBucket];
        $report['target_bucket'] = $destBucket;
        $report['target_endpoint_host'] = $envHost;
    } else { // local
        $root = $targetSpec['root'] ?? null;
        if (!is_string($root) || trim($root) === '') {
            $fail("Destino local '{$targetSpec['id']}' sin root");
        }
        // Aislamiento en ambos sentidos: el root no puede contener ni estar
        // contenido por workDir/keyDir/repo, y tampoco en un worktree git.
        foreach (['workDir' => $workDir, 'keyDir' => $keyDir, 'repo' => dirname($backendPath)] as $label => $base) {
            if (path_is_within($root, $base) || path_is_within($base, $root)) {
                $fail("root del destino local se solapa con {$label}: " . resolve_absolute_path($root));
            }
        }
        $gitTop = git_toplevel_for($root);
        if ($gitTop !== null) {
            $fail('root del destino local está dentro de un worktree git: ' . $gitTop);
        }
        $resolvedRoot = rtrim(resolve_absolute_path($root), '/');
        // El root debe ser un directorio (o crearse en un padre existente y
        // escribible); un archivo u otro no-directorio en esa ruta es fallo.
        // El prefijo del run, si ya existe, debe estar vacío. No se crea
        // nada en esta fase.
        if (file_exists($resolvedRoot) && !is_dir($resolvedRoot)) {
            $fail("root del destino local existe y no es un directorio: {$resolvedRoot}");
        }
        if (!is_dir($resolvedRoot)) {
            if (!is_dir(dirname($resolvedRoot)) || !is_writable(dirname($resolvedRoot))) {
                $fail("root del destino local no existe y su padre no es escribible: {$resolvedRoot}");
            }
        } elseif (!is_writable($resolvedRoot)) {
            $fail("root del destino local no es escribible: {$resolvedRoot}");
        }
        $destPrefixDir = $resolvedRoot . '/dr-restore/' . $runId . '/';
        if (is_dir($destPrefixDir)) {
            $existing = array_diff(scandir($destPrefixDir) ?: [], ['.', '..']);
            if ($existing !== []) {
                $fail("El prefijo local 'dr-restore/{$runId}/' ya contiene archivos; se exige vacío para este run");
            }
        }
        $objectStore = ['type' => 'local', 'root' => $resolvedRoot];
        $report['target_local_root'] = $resolvedRoot;
    }
    $report['restore_target'] = [
        'id' => $targetSpec['id'],
        'type' => $targetSpec['type'],
        'isolation_basis' => $targetSpec['isolation_basis'],
        'authorized_by' => $targetsRegistry['authorized_by'],
        'authorized_at_utc' => $targetsRegistry['authorized_at_utc'],
    ];
    $report['phases']['destinations_validated'] = [
        'db' => $report['db_target_authorization'],
        'objects' => $report['restore_target'],
        'note' => 'destinos DB y objetos resueltos y verificados antes de pg_restore; la primera escritura es el restore',
    ];

    // 1c) Verificación de la base destino (sólo lecturas): identidad y vacía.
    $pdoT = pdo_connect_readonly(pdo_pgsql_dsn($target), $target['user'], $target['password']);
    $targetIdent = $pdoT->query(
        "SELECT current_database() AS db, current_user AS usr, current_setting('server_version') AS pg"
    )->fetch(PDO::FETCH_ASSOC);
    $targetIdent['data_directory'] = null;
    try {
        $targetIdent['data_directory'] = $pdoT->query("SELECT current_setting('data_directory')")->fetchColumn() ?: null;
    } catch (Throwable) {
        // No todos los roles pueden leer data_directory; se registra null.
    }
    $publicTables = (int)$pdoT->query("SELECT count(*) FROM pg_tables WHERE schemaname='public'")->fetchColumn();
    $pdoT->exec('ROLLBACK');
    if ($publicTables !== 0) {
        $fail("La base destino no está vacía ({$publicTables} tablas en public); se exige base vacía");
    }
    $report['target_db'] = $targetIdent;
    $report['phases']['target_checked'] = ['public_tables' => 0];

    $pgRestore = $pgBinDir . '/pg_restore.exe';
    $pgDump = $pgBinDir . '/pg_dump.exe';
    $childEnvDb = ['PGPASSWORD' => $target['password']];
    $targetConninfo = pg_conninfo($target, true);
    $commandLog = [];
    $runCmd = static function (array $command, string $label) use (&$commandLog, &$secrets, $workDir, $childEnvDb): array {
        $result = run_command($command, null, 900, $childEnvDb);
        $result['stdout'] = sanitize_text($result['stdout'], [$childEnvDb['PGPASSWORD']]);
        $result['stderr'] = sanitize_text($result['stderr'], [$childEnvDb['PGPASSWORD']]);
        $result['label'] = $label;
        $commandLog[] = $result;
        return require_command_success($result, $label, [$childEnvDb['PGPASSWORD']]);
    };

    // ---- 2) Restaurar DB desde el sobre cifrado --------------------------------
    $t = microtime(true);
    $dumpPlain = decrypt_envelope_to_bytes(
        $workDir . '/postgresql-backup.encrypted.json',
        $pgDumpEnv,
        'pallet-control-prod-postgresql-backup-v1|' . $runId
    );
    ensure_private_dir($restoreInput);
    $dumpPath = $restoreInput . '/postgresql.dump';
    write_file_all($dumpPath, $dumpPlain);
    unset($dumpPlain);
    if (!hash_equals((string)($pgManifest['postgresql_dump']['plaintext_sha256'] ?? ''), sha256_file($dumpPath))) {
        $fail('El dump descifrado no coincide con el SHA256 del manifiesto');
    }
    $runCmd([
        $pgRestore, '--no-owner', '--no-privileges', '--exit-on-error',
        '--dbname=' . $targetConninfo, $dumpPath,
    ], 'pg-restore-target');
    delete_own_temp_file($dumpPath);
    $report['phases']['db_restore'] = ['duration_ms' => (int)round((microtime(true) - $t) * 1000)];

    // ---- 3) Esquema: diferencias crudas + equivalencias justificadas -----------
    $t = microtime(true);
    $restoredSchemaPath = $restoreInput . '/schema-restored.sql';
    $runCmd([
        $pgDump, '--schema-only', '--no-owner', '--no-privileges',
        '--restrict-key=palletprodbackupfixedkey17',
        '--dbname=' . $targetConninfo, '-f', $restoredSchemaPath,
    ], 'pg-dump-schema-restored');
    $sourceSchemaPlain = decrypt_envelope_to_bytes(
        $workDir . '/postgresql-schema-backup.encrypted.json',
        $pgSchemaEnv,
        'pallet-control-prod-postgresql-schema-v1|' . $runId
    );
    // Equivalencias canonicalizadas JUSTIFICADAS (documentadas; cada una
    // corrige una diferencia cosmética de renderizado de pg_dump, nunca de
    // semántica):
    //  a) pg_dump >=17.6 alterna ANY ((ARRAY[...])::text[]) y
    //     ANY (ARRAY[...]) según versión/contexto — mismo predicado;
    //  b) pg_dump emite (('x'::character varying)::text) vs 'x'::character
    //     varying en CHECKs — mismo cast efectivo.
    $justifiedEquivalences = [
        'ANY ((ARRAY[...])::text[]) <=> ANY (ARRAY[...]) — renderizado equivalente de pg_dump',
        "('x'::character varying)::text <=> 'x'::character varying — cast equivalente en CHECK",
    ];
    $normalize = static function (string $sql): string {
        $sql = (string)preg_replace('/ANY \(\(ARRAY\[([^\]]+)\]\)::text\[\]\)/', 'ANY (ARRAY[$1])', $sql);
        return (string)preg_replace("/\\('([^']+)'::character varying\\)::text/", "'$1'::character varying", $sql);
    };
    $restoredSchemaSql = (string)file_get_contents($restoredSchemaPath);
    $rawDiff = raw_schema_differences($sourceSchemaPlain, $restoredSchemaSql);
    $schemaCompare = [
        'raw_identical' => hash('sha256', $sourceSchemaPlain) === hash_file('sha256', $restoredSchemaPath),
        'normalized_identical' => hash('sha256', $normalize($sourceSchemaPlain)) === hash('sha256', $normalize($restoredSchemaSql)),
        'raw_differences' => $rawDiff,
        'justified_equivalences' => $justifiedEquivalences,
        'note' => 'las diferencias crudas se conservan siempre; sólo las equivalencias listadas pueden canonicalizarse',
    ];
    $report['phases']['schema_compare'] = $schemaCompare;
    if (!$schemaCompare['normalized_identical']) {
        $fail('El esquema restaurado difiere del respaldado más allá de las equivalencias justificadas');
    }
    delete_own_temp_file($restoredSchemaPath);

    // ---- 4) Datos: captura de verificación COMPLETA + comparación --------------
    // La captura del manifiesto es obligatoria: sin ella no hay referencia
    // para acreditar la restauración y el ensayo FALLA.
    $verification = $pgManifest['verification_snapshot'] ?? null;
    if (!is_array($verification)) {
        $fail('El manifiesto no tiene verification_snapshot: captura de verificación ausente');
    }
    $expectedCounts = $verification['table_counts'] ?? null;
    $expectedFingerprints = $verification['table_fingerprints'] ?? null;
    $expectedSeqs = $verification['sequence_states'] ?? null;
    if (!is_array($expectedCounts) || $expectedCounts === []) {
        $fail('verification_snapshot.table_counts ausente o vacío: captura incompleta');
    }
    if (!is_array($expectedFingerprints) || $expectedFingerprints === []) {
        $fail('verification_snapshot.table_fingerprints ausente o vacío: captura incompleta');
    }
    $fpProblems = validate_fingerprints($expectedFingerprints, count($expectedCounts));
    if ($fpProblems !== []) {
        $fail('verification_snapshot.table_fingerprints incompleto: ' . implode('; ', $fpProblems));
    }
    if (!is_array($expectedSeqs)) {
        $fail('verification_snapshot.sequence_states ausente: captura incompleta');
    }

    $t = microtime(true);
    $pdoR = pdo_connect_readonly(pdo_pgsql_dsn($target), $target['user'], $target['password']);
    $actualFingerprints = capture_table_fingerprints($pdoR);
    $countDiffs = [];
    $contentDiffs = [];
    $expectedTables = array_keys($expectedCounts);
    sort($expectedTables);
    $actualTables = array_keys($actualFingerprints);
    sort($actualTables);
    if ($expectedTables !== $actualTables) {
        $contentDiffs['table_set'] = ['expected' => $expectedTables, 'actual' => $actualTables];
    }
    foreach ($expectedCounts as $table => $expected) {
        $actual = $actualFingerprints[$table]['row_count'] ?? null;
        if ($actual !== (int)$expected) {
            $countDiffs[$table] = ['expected' => (int)$expected, 'actual' => $actual];
        }
        $expectedFp = $expectedFingerprints[$table]['rows_sha256'] ?? null;
        $actualFp = $actualFingerprints[$table]['rows_sha256'] ?? null;
        if ($expectedFp !== null && $actualFp !== null && $expectedFp !== $actualFp) {
            $contentDiffs[$table] = [
                'expected_rows_sha256' => $expectedFp,
                'actual_rows_sha256' => $actualFp,
                'row_count_expected' => (int)$expected,
                'row_count_actual' => $actual,
            ];
        }
    }
    $seqDiffs = [];
    foreach ($expectedSeqs as $seq => $expected) {
        if (!is_array($expected)) {
            continue;
        }
        $row = $pdoR->query('SELECT last_value, is_called FROM ' . quote_ident((string)$seq))->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['last_value'] !== (int)$expected['last_value'] || (bool)$row['is_called'] !== (bool)$expected['is_called']) {
            $seqDiffs[$seq] = ['expected' => $expected, 'actual' => $row];
        }
    }
    $pdoR->exec('ROLLBACK');
    $report['phases']['data_compare'] = [
        'duration_ms' => (int)round((microtime(true) - $t) * 1000),
        'tables_compared' => count($expectedCounts),
        'count_differences' => $countDiffs,
        'content_differences' => $contentDiffs,
        'sequences_compared' => count($expectedSeqs),
        'sequence_differences' => $seqDiffs,
    ];
    if ($countDiffs !== [] || $contentDiffs !== [] || $seqDiffs !== []) {
        $fail('Diferencias de datos/filas/secuencias tras la restauración (antes de remapeo): '
            . json_encode(['counts' => $countDiffs, 'content' => $contentDiffs, 'seqs' => $seqDiffs]));
    }

    // ---- 5) Objetos: escritura en el destino YA verificado en §1 ------------
    // La selección, autorización, aislamiento e identidad del destino se
    // resolvieron antes de pg_restore; aquí sólo se escriben los objetos.
    $t = microtime(true);
    $prefix = trim($restorePrefix, '/') . '/';
    $pathMap = ['recovery_id' => $runId, 'restore_prefix' => $prefix, 'target' => $targetSpec['id'], 'entries' => []];
    $objectResults = [];
    ensure_private_dir($restoreInput . '/objects');

    $objPlain = decrypt_envelope_to_bytes(
        $workDir . '/object-backup.encrypted.json',
        $objEnv,
        'pallet-control-prod-object-backup-v1|' . $runId
    );
    $objPackage = json_decode($objPlain, true);
    unset($objPlain);
    if (!is_array($objPackage) || ($objPackage['manifest']['recovery_id'] ?? '') !== $runId) {
        $fail('El paquete de objetos no corresponde al run_id');
    }
    $entries = $objPackage['manifest']['objects'] ?? null;
    if (!is_array($entries)) {
        $fail('El paquete de objetos no tiene lista de objetos');
    }
    foreach ($entries as $entry) {
        foreach (['archive_path', 'sha256', 'size_bytes', 'table', 'row_id', 'key', 'content_type', 'cache_control', 'user_metadata'] as $f) {
            if (!array_key_exists($f, (array)$entry)) {
                $fail('Entrada de objeto incompleta (falta ' . $f . '): ' . json_encode($entry));
            }
        }
    }

    if ($objectStore['type'] === 'local') {
        // Primera escritura de objetos restaurados: crear root y prefijo
        // (su validación de aislamiento ya se hizo en §1).
        ensure_private_dir($objectStore['root']);
        ensure_dir($objectStore['root'] . '/' . $prefix);
    }
    $localMetaEntries = [];
    foreach ($entries as $entry) {
        $archivePath = $entry['archive_path'];
        $encoded = $objPackage['objects_base64'][$archivePath] ?? null;
        if (!is_string($encoded)) {
            $fail('Falta payload en el paquete de objetos: ' . $archivePath);
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || !hash_equals((string)$entry['sha256'], hash('sha256', $bytes)) || strlen($bytes) !== (int)$entry['size_bytes']) {
            $fail('Payload del paquete no coincide con el manifiesto: ' . $archivePath);
        }
        $localPath = $restoreInput . '/objects/' . basename($archivePath);
        write_file_all($localPath, $bytes);
        unset($bytes);

        $restoredKey = $prefix . basename($archivePath);
        // Coherencia con la clave prevista en el respaldo.
        if (($entry['restored_key'] ?? null) !== null && $entry['restored_key'] !== $restoredKey) {
            $fail('restored_key del manifiesto no coincide con el prefijo autorizado: ' . $archivePath);
        }

        if ($objectStore['type'] === 's3') {
            $destKey = $restoredKey;
            if (object_exists($objectStore['client'], $objectStore['bucket'], $destKey)) {
                $fail('Clave de restauración ya existe en bucket aislado: ' . $destKey);
            }
            upload_s3_object($objectStore['client'], $objectStore['bucket'], $destKey, $localPath, $entry['user_metadata'], $entry['content_type'], $entry['cache_control']);

            // Verificación: descargar de vuelta y comparar bytes/sha/metadatos.
            $verifyPath = $restoreInput . '/objects/verify-' . basename($archivePath);
            download_s3_object($objectStore['client'], $objectStore['bucket'], $destKey, $verifyPath);
            $restoredSha = sha256_file($verifyPath);
            $head = head_object_array($objectStore['client'], $objectStore['bucket'], $destKey);
            $metaDiffs = compare_expected_metadata($entry['content_type'], $entry['cache_control'], $entry['user_metadata'], $head);
            if (!hash_equals($entry['sha256'], $restoredSha) || filesize($verifyPath) !== (int)$entry['size_bytes'] || $metaDiffs !== []) {
                $fail('Objeto restaurado no coincide: ' . $destKey);
            }
            delete_own_temp_file($verifyPath);
            $objectResults[] = ['restored_key' => $destKey, 'sha256' => $restoredSha, 'bytes' => (int)$entry['size_bytes'], 'meta_diffs' => $metaDiffs];
        } else {
            $destAbs = $objectStore['root'] . '/' . $restoredKey;
            if (file_exists($destAbs)) {
                $fail('Destino local ya existe: ' . $destAbs);
            }
            ensure_dir(dirname($destAbs));
            if (!@copy($localPath, $destAbs)) {
                $fail('No se pudo escribir el objeto restaurado: ' . $destAbs);
            }
            clearstatcache(true, $destAbs);
            $restoredSha = sha256_file($destAbs);
            if (!hash_equals($entry['sha256'], $restoredSha) || filesize($destAbs) !== (int)$entry['size_bytes']) {
                $fail('Objeto restaurado local no coincide: ' . $restoredKey);
            }
            $localMetaEntries[] = [
                'restored_key' => $restoredKey,
                'sha256' => $restoredSha,
                'size_bytes' => (int)$entry['size_bytes'],
                'content_type' => $entry['content_type'],
                'cache_control' => $entry['cache_control'],
                'user_metadata' => $entry['user_metadata'],
            ];
            $objectResults[] = ['restored_key' => $restoredKey, 'sha256' => $restoredSha, 'bytes' => (int)$entry['size_bytes'], 'backend' => 'local'];
        }

        $pathMap['entries'][] = [
            'table' => $entry['table'],
            'row_id' => (int)$entry['row_id'],
            'source_key' => $entry['key'],
            'restored_key' => $restoredKey,
        ];
    }
    if ($objectStore['type'] === 'local') {
        // Manifiesto de metadatos del destino local (evidencia saneada).
        write_json(
            $objectStore['root'] . '/_restore-' . $runId . '-objects.json',
            [
                'run_id' => $runId,
                'restore_prefix' => $prefix,
                'target_id' => $targetSpec['id'],
                'objects' => $localMetaEntries,
            ]
        );
    }
    write_json($workDir . '/path-map.json', $pathMap);
    $report['phases']['objects_restore'] = [
        'duration_ms' => (int)round((microtime(true) - $t) * 1000),
        'objects' => $objectResults,
        'target' => $report['restore_target'],
        'prefix' => $prefix,
    ];

    // ---- 6) Remapeo de paths en la DB restaurada (transaccional) ---------------
    $t = microtime(true);
    $pdoW = new PDO(
        pdo_pgsql_dsn($target),
        $target['user'],
        $target['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdoW->exec('SET statement_timeout = \'120s\'');
    $remapResults = [];
    $pdoW->beginTransaction();
    try {
        foreach ($pathMap['entries'] as $e) {
            $table = $e['table'];
            $allowed = ['pallet_photos', 'pallet_base_photos', 'order_ticket_photos'];
            if (!in_array($table, $allowed, true)) {
                throw new RuntimeException('Tabla no permitida para remapeo: ' . $table);
            }
            $stmt = $pdoW->prepare(
                'UPDATE "' . $table . '" SET path = :new WHERE id = :id AND path = :old'
            );
            $stmt->execute(['new' => $e['restored_key'], 'id' => $e['row_id'], 'old' => $e['source_key']]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException("Remapeo afectó {$stmt->rowCount()} filas en {$table}#{$e['row_id']} (se esperaba 1)");
            }
            $remapResults[] = ['table' => $table, 'row_id' => $e['row_id'], 'restored_key' => $e['restored_key']];
        }
        $pdoW->commit();
    } catch (Throwable $e) {
        $pdoW->rollBack();
        throw $e;
    }
    $report['phases']['path_remap'] = [
        'duration_ms' => (int)round((microtime(true) - $t) * 1000),
        'rows_updated' => count($remapResults),
        'entries' => $remapResults,
    ];

    // ---- 7) Verificación post-remapeo: paths quedan consistentes -----------------
    $pdoV = pdo_connect_readonly(pdo_pgsql_dsn($target), $target['user'], $target['password']);
    $pathCheck = [];
    foreach ($pathMap['entries'] as $e) {
        $stmt = $pdoV->prepare('SELECT path FROM "' . $e['table'] . '" WHERE id = ?');
        $stmt->execute([$e['row_id']]);
        $actual = $stmt->fetchColumn();
        $pathCheck[] = [
            'table' => $e['table'],
            'row_id' => $e['row_id'],
            'expected' => $e['restored_key'],
            'actual' => $actual,
            'ok' => $actual === $e['restored_key'],
        ];
    }
    $pdoV->exec('ROLLBACK');
    $report['phases']['post_remap_verify'] = $pathCheck;
    foreach ($pathCheck as $c) {
        if (!$c['ok']) {
            $fail('Verificación post-remapeo falló en ' . $c['table'] . '#' . $c['row_id']);
        }
    }

    // Guards: funciones/triggers del candidato NO deben existir aún en el
    // backup pre-migración (runbook §3: backup ANTES de migrar). Sólo se
    // reporta el estado, no se exige ausencia.
    $pdoG = pdo_connect_readonly(pdo_pgsql_dsn($target), $target['user'], $target['password']);
    $guards = $pdoG->query(
        "SELECT p.proname AS func, t.tgname AS trig, t.tgenabled
           FROM pg_proc p
           LEFT JOIN pg_trigger t ON t.tgfoid = p.oid
          WHERE p.proname LIKE 'pallet_guard_%' OR t.tgname LIKE 'trg_%'
          ORDER BY 1, 2"
    )->fetchAll(PDO::FETCH_ASSOC);
    $pdoG->exec('ROLLBACK');
    $report['phases']['guards_state'] = $guards;

    // RESTORE_TECHNICO_OK: acredita restauración técnica. La recuperación
    // FUNCIONAL acreditada exige functional-acceptance.php (Laravel,
    // modelos y Storage) — paso obligatorio documentado en LEEME.md.
    $report['result'] = 'RESTORE_TECHNICO_OK';
    $report['functional_acceptance'] = [
        'status' => 'pendiente',
        'required_for' => 'recuperacion funcional acreditada',
        'script' => 'functional-acceptance.php',
    ];
    $report['finished_at'] = utc_now();
    write_json($workDir . '/restore-report.json', $report);
    write_json($workDir . '/restore-command-log.json', ['commands' => $commandLog]);

    echo "RESTORE_TECHNICO_OK run_id={$runId}\n";
    echo "db_tablas_con_diferencias=0 secuencias_ok fingerprints_ok objects=" . count($objectResults)
        . " remapped=" . count($remapResults) . " target={$targetSpec['id']}\n";
    echo "reporte: {$workDir}/restore-report.json\n";
    echo "PENDIENTE para recuperación funcional acreditada: functional-acceptance.php (Laravel/modelos/Storage)\n";
} catch (Throwable $e) {
    $failure = $e;
} finally {
    // Limpieza de intermedios en claro SIEMPRE (éxito y fallo): dump
    // descifrado y objetos extraídos nunca quedan en el workDir.
    // exit() dentro de catch no ejecuta finally en PHP; el fallo se
    // atiende después con $failure.
    if (is_dir($restoreInput)) {
        delete_tree($restoreInput);
        if (is_dir($workDir)) {
            log_event($workDir, 'restore_plaintext_intermediates_cleaned', ['after_failure' => $failure !== null]);
        }
    }
}
if ($failure !== null) {
    $fail($failure->getMessage(), []);
}
