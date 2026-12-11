<?php

declare(strict_types=1);

// HARNESS DE VALIDACIÓN (sólo datos ficticios): produce el paquete de
// objetos equivalente al que genera r2-object-backup.php, sin tocar R2.
// Lee db-path-manifest.json del run + archivos ficticios en objects-src/
// y escribe object-backup.encrypted.json + object-manifest-plaintext-copy.json
// + bucket-inventory.json + object-backup-results.json + la clave en keyDir.
// Uso: php make-object-run.php <runWorkDir> <runKeyDir> <dbManifestJson> <objectsSrcDir> <runId>

[$script, $workDir, $keyDir, $dbManifestJson, $objectsSrc, $runId] =
    $argv + [null, null, null, null, null, null];
if (!$workDir || !$keyDir || !$dbManifestJson || !$objectsSrc || !$runId) {
    fwrite(STDERR, "Uso: make-object-run.php <workDir> <keyDir> <dbManifestJson> <objectsSrcDir> <runId>\n");
    exit(2);
}
require __DIR__ . '/../scripts/backup-common.php';

try {
    $manifest = read_json($dbManifestJson);
    if (($manifest['manifest_version'] ?? 0) !== 1 || ($manifest['problems'] ?? []) !== []) {
        throw new RuntimeException('db-path-manifest inválido o con problemas');
    }
    $objectsForBackup = [];
    $objectPayloads = [];
    $i = 0;
    foreach ($manifest['references'] as $ref) {
        $key = (string)$ref['path'];
        $srcFile = $objectsSrc . '/' . $key;
        if (!is_file($srcFile)) {
            throw new RuntimeException('Falta objeto ficticio: ' . $srcFile);
        }
        $bytes = (string)file_get_contents($srcFile);
        $archivePath = 'objects/' . sprintf('%04d', $i) . '-' . basename($key);
        $entry = [
            'table' => $ref['table'],
            'row_id' => (int)$ref['row_id'],
            'key' => $key,
            'archive_path' => $archivePath,
            'restored_key_prefix' => 'dr-restore/' . $runId . '/',
            'size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'content_type' => 'image/webp',
            'cache_control' => 'no-cache',
            'user_metadata' => ['origen' => 'validacion-ficticia'],
        ];
        $entry['restored_key'] = $entry['restored_key_prefix'] . basename($archivePath);
        $objectsForBackup[] = $entry;
        $objectPayloads[$archivePath] = base64_encode($bytes);
        $i++;
    }
    $objectManifest = [
        'manifest_version' => 1,
        'created_at' => utc_now(),
        'recovery_id' => $runId,
        'bucket' => 'pallet-control',
        'backup_scope' => 'objects referenced by pallet_photos/pallet_base_photos/order_ticket_photos rows (VALIDACION ficticia)',
        'hash_algorithm' => 'sha256',
        'consistency' => 'harness local; frozen writers required',
        'objects' => $objectsForBackup,
        'bucket_inventory_summary' => ['object_count' => count($objectsForBackup), 'total_bytes' => array_sum(array_column($objectsForBackup, 'size_bytes')), 'by_first_segment' => ['ficticio' => count($objectsForBackup)]],
    ];
    write_json($workDir . '/object-manifest-plaintext-copy.json', $objectManifest);
    write_json($workDir . '/bucket-inventory.json', ['object_count' => count($objectsForBackup), 'keys' => array_map(static fn($e) => ['key' => $e['key'], 'size' => $e['size_bytes']], $objectsForBackup)]);
    $package = [
        'format' => 'pallet-prod-object-backup-package-v1',
        'manifest' => $objectManifest,
        'objects_base64' => $objectPayloads,
    ];
    $packageJson = json_encode($package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $backup = encrypt_bytes_to_envelope(
        $packageJson,
        $workDir . '/object-backup.encrypted.json',
        $keyDir . '/object-backup-key-' . $runId . '.bin',
        'pallet-control-prod-object-backup-v1|' . $runId
    );
    write_json($workDir . '/object-backup-results.json', [
        'execution' => 'ok-harness-local',
        'run_id' => $runId,
        'referenced_objects' => count($objectsForBackup),
        'envelope_sha256' => $backup['sha256'],
    ]);
    echo "OK objects=" . count($objectsForBackup) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
