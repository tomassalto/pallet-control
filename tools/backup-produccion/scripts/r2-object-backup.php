<?php

declare(strict_types=1);

// Respaldo de objetos R2 referenciados por la DB de producción.
// Lee el manifiesto de db-path-manifest.php, descarga CADA clave
// referenciada (Head+Get), verifica SHA256/tamaño/metadatos y empaqueta
// todo en un sobre AES-256-GCM. Además registra un inventario List-only
// del bucket completo para detectar huérfanos en la restauración.
//
// Uso: php r2-object-backup.php <r2EnvFile> <dbManifestJson> <backendPath>
//      <bucket> <runId> <workDir> <keyDir>
//   r2EnvFile: env con R2_ENDPOINT/R2_ACCESS_KEY_ID/R2_SECRET_ACCESS_KEY
//              (credenciales PRODUCTIVAS del bucket indicado)
//   dbManifestJson: salida de db-path-manifest.php
//   bucket:    'pallet-control'
//   NUNCA escribe objetos en el bucket; sólo Head/Get/List.
//
// Endurecimientos (2026-12-04): no sobrescribe salidas/claves existentes;
// keyDir verificado fuera de workDir y del repo; object-inputs/ (datos en
// claro) con ACL restringida y borrado garantizado en éxito Y en fallo.

[$script, $r2EnvFile, $dbManifestJson, $backendPath, $bucket, $runId, $workDir, $keyDir] =
    $argv + [null, null, null, null, null, null, null, null];
if (!$r2EnvFile || !$dbManifestJson || !$backendPath || !$bucket || !$runId || !$workDir || !$keyDir) {
    fwrite(STDERR, "Uso: r2-object-backup.php <r2EnvFile> <dbManifestJson> <backendPath> <bucket> <runId> <workDir> <keyDir>\n");
    exit(2);
}
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
    fwrite(STDERR, "ERROR: runId con formato inválido\n");
    exit(2);
}
require $backendPath . '/vendor/autoload.php';
require __DIR__ . '/backup-common.php';

if ($bucket !== 'pallet-control') {
    fwrite(STDERR, "ERROR: este script está preparado para el bucket productivo pallet-control; bucket recibido: {$bucket}\n");
    exit(2);
}

$secrets = [];
$timings = [];
$objectInputs = $workDir . '/backup-work/object-inputs';
$failure = null;

try {
    // ---- Custodia de rutas ANTES de crear nada --------------------------------
    $keyIsolation = assert_key_dir_isolated($keyDir, $workDir, [dirname($backendPath)]);
    assert_outputs_fresh([
        $workDir . '/object-backup.encrypted.json',
        $workDir . '/object-manifest-plaintext-copy.json',
        $workDir . '/bucket-inventory.json',
        $workDir . '/object-backup-results.json',
        $keyDir . '/object-backup-key-' . $runId . '.bin',
    ]);
    ensure_dir($workDir);
    ensure_private_dir($objectInputs);
    ensure_dir($keyDir);
    acl_restrict_or_fail($keyDir, true, true);
    log_event($workDir, 'r2_backup_layout_verified', $keyIsolation);

    $totalStart = microtime(true);
    $env = parse_dotenv_secure($r2EnvFile);
    foreach (['R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENDPOINT'] as $req) {
        if (empty($env[$req])) {
            throw new RuntimeException("Falta {$req} en el env R2");
        }
    }
    $secrets = [$env['R2_ACCESS_KEY_ID'], $env['R2_SECRET_ACCESS_KEY']];
    $endpointHost = parse_url($env['R2_ENDPOINT'], PHP_URL_HOST);
    if (!is_string($endpointHost) || !str_ends_with($endpointHost, '.r2.cloudflarestorage.com')) {
        throw new RuntimeException('R2_ENDPOINT no es cloudflarestorage.com');
    }
    $client = make_s3_client($env);

    // Prueba de acceso mínima: ListObjectsV2 MaxKeys=1 (HeadBucket puede
    // fallar con tokens Object Read aunque las operaciones necesarias sí).
    $client->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1]);
    log_event($workDir, 'r2_access_probe_ok', ['bucket' => $bucket]);

    $manifest = read_json($dbManifestJson);
    if (($manifest['manifest_version'] ?? 0) !== 1 || !is_array($manifest['references'] ?? null)) {
        throw new RuntimeException('Manifiesto de referencias inválido');
    }
    if (($manifest['problems'] ?? []) !== []) {
        throw new RuntimeException('El manifiesto de referencias tiene problemas: ' . json_encode($manifest['problems']));
    }

    // 1) Descargar y verificar cada objeto referenciado --------------------------
    $objectsForBackup = [];
    $objectPayloads = [];
    $phaseStart = microtime(true);
    foreach ($manifest['references'] as $i => $ref) {
        $key = (string)$ref['path'];
        if ($key === '' || str_contains($key, '..')) {
            throw new RuntimeException('Clave inválida en manifiesto: ' . $key);
        }
        $localPath = $objectInputs . '/' . sprintf('%04d', $i) . '-' . basename(str_replace('\\', '/', $key));
        download_s3_object($client, $bucket, $key, $localPath);
        $sha = sha256_file($localPath);
        $bytes = filesize($localPath);
        $head = head_object_array($client, $bucket, $key);
        $entry = [
            'table' => $ref['table'],
            'row_id' => (int)$ref['row_id'],
            'key' => $key,
            'archive_path' => 'objects/' . sprintf('%04d', $i) . '-' . basename(str_replace('\\', '/', $key)),
            'restored_key_prefix' => 'dr-restore/' . $runId . '/',
            'size_bytes' => $bytes,
            'sha256' => $sha,
            'content_type' => $head['content_type'],
            'cache_control' => $head['cache_control'],
            'user_metadata' => $head['metadata'],
        ];
        $entry['restored_key'] = $entry['restored_key_prefix'] . basename($entry['archive_path']);
        $objectsForBackup[] = $entry;
        $objectPayloads[$entry['archive_path']] = base64_encode((string)file_get_contents($localPath));
        // Verificación cruzada: la descarga debe coincidir con Head.
        if ($bytes !== $head['content_length']) {
            throw new RuntimeException('Tamaño descargado no coincide con Head para ' . $key);
        }
        log_event($workDir, 'object_backed_up', ['key' => $key, 'bytes' => $bytes, 'sha256' => $sha]);
    }
    $timings['referenced_objects_ms'] = (int)round((microtime(true) - $phaseStart) * 1000);

    // 2) Inventario List-only del bucket completo (huérfanos / alcance real) -----
    $phaseStart = microtime(true);
    $inventory = ['object_count' => 0, 'total_bytes' => 0, 'by_first_segment' => [], 'keys' => []];
    $continuation = null;
    do {
        $params = ['Bucket' => $bucket, 'MaxKeys' => 1000];
        if ($continuation !== null) {
            $params['ContinuationToken'] = $continuation;
        }
        $res = $client->listObjectsV2($params);
        foreach (($res['Contents'] ?? []) as $obj) {
            $k = (string)$obj['Key'];
            $inventory['object_count']++;
            $inventory['total_bytes'] += (int)$obj['Size'];
            $seg = explode('/', $k, 2)[0];
            $inventory['by_first_segment'][$seg] = ($inventory['by_first_segment'][$seg] ?? 0) + 1;
            $inventory['keys'][] = ['key' => $k, 'size' => (int)$obj['Size']];
        }
        $continuation = $res['NextContinuationToken'] ?? null;
        $truncated = (bool)($res['IsTruncated'] ?? false);
    } while ($truncated && $continuation !== null);
    $timings['bucket_inventory_ms'] = (int)round((microtime(true) - $phaseStart) * 1000);

    // Referencias cuya clave no aparece en el inventario del bucket.
    $listedKeys = array_fill_keys(array_column($inventory['keys'], 'key'), true);
    $missingInBucket = [];
    foreach ($objectsForBackup as $e) {
        if (!isset($listedKeys[$e['key']])) {
            $missingInBucket[] = $e['key'];
        }
    }
    if ($missingInBucket !== []) {
        throw new RuntimeException('Referencias de DB sin objeto en bucket: ' . json_encode($missingInBucket));
    }

    // 3) Paquete + sobre cifrado -------------------------------------------------
    $objectManifest = [
        'manifest_version' => 1,
        'created_at' => utc_now(),
        'recovery_id' => $runId,
        'bucket' => $bucket,
        'backup_scope' => 'objects referenced by pallet_photos/pallet_base_photos/order_ticket_photos rows',
        'hash_algorithm' => 'sha256',
        'consistency' => 'frozen writers required; DB manifest generated in same window',
        'objects' => $objectsForBackup,
        'bucket_inventory_summary' => [
            'object_count' => $inventory['object_count'],
            'total_bytes' => $inventory['total_bytes'],
            'by_first_segment' => $inventory['by_first_segment'],
        ],
    ];
    write_json($workDir . '/object-manifest-plaintext-copy.json', $objectManifest);
    write_json($workDir . '/bucket-inventory.json', $inventory);

    $package = [
        'format' => 'pallet-prod-object-backup-package-v1',
        'manifest' => $objectManifest,
        'objects_base64' => $objectPayloads,
    ];
    $packageJson = json_encode($package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($packageJson)) {
        throw new RuntimeException('No se pudo serializar el paquete de objetos');
    }
    $objectBackup = encrypt_bytes_to_envelope(
        $packageJson,
        $workDir . '/object-backup.encrypted.json',
        $keyDir . '/object-backup-key-' . $runId . '.bin',
        'pallet-control-prod-object-backup-v1|' . $runId
    );
    unset($packageJson, $objectPayloads);

    $timings['total_ms'] = (int)round((microtime(true) - $totalStart) * 1000);
    write_json($workDir . '/object-backup-results.json', [
        'execution' => 'ok',
        'run_id' => $runId,
        'bucket' => $bucket,
        'referenced_objects' => count($objectsForBackup),
        'bucket_object_count' => $inventory['object_count'],
        'bucket_total_bytes' => $inventory['total_bytes'],
        'envelope' => 'object-backup.encrypted.json',
        'envelope_sha256' => $objectBackup['sha256'],
        'key_file' => basename($objectBackup['key_path']),
        'key_acl' => $objectBackup['key_acl'],
        'timings_ms' => $timings,
    ]);
    log_event($workDir, 'r2_object_backup_finished', ['run_id' => $runId, 'objects' => count($objectsForBackup)]);

    echo "OK run_id={$runId} objetos=" . count($objectsForBackup)
        . " bucket_total={$inventory['object_count']} objects / {$inventory['total_bytes']} bytes\n";
    echo "envelope: object-backup.encrypted.json (clave en {$keyDir})\n";
} catch (Throwable $e) {
    $failure = $e;
} finally {
    // Limpieza de intermedios con datos en claro SIEMPRE (éxito y fallo);
    // se conservan sobres, manifiestos, inventario y logs (evidencia saneada).
    if (is_dir($objectInputs)) {
        delete_tree($objectInputs);
        if (is_dir($workDir)) {
            log_event($workDir, 'object_plaintext_intermediates_cleaned', ['after_failure' => $failure !== null]);
        }
    }
}
if ($failure !== null) {
    fail_lab($workDir, $failure->getMessage(), $secrets);
}
