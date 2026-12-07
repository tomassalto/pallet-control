<?php

declare(strict_types=1);

// Respaldo CIFRADO INDEPENDIENTE del bucket R2 completo (no sólo los objetos
// referenciados por la DB). Se ejecuta dentro de la ventana congelada.
// Operaciones sobre el bucket: ListObjectsV2 paginado, HeadObject y GetObject.
// NUNCA escribe ni borra objetos en R2.
//
// Salidas en workDir:
//   bucket-inventory-window.json          — inventario fresco de la ventana
//   bucket-manifest-plaintext-copy.json   — manifiesto legible (sin bytes)
//   bucket-backup.encrypted.json          — sobre AES-256-GCM con todo el bucket
//   bucket-backup-results.json            — resultado saneado
// Clave en keyDir: bucket-backup-key-<runId>.bin (custodia separada).
//
// Uso: php r2-bucket-backup.php <r2EnvFile> <dbManifestJson> <backendPath>
//      <bucket> <runId> <workDir> <keyDir>

use Aws\Exception\AwsException;

[$script, $r2EnvFile, $dbManifestJson, $backendPath, $bucket, $runId, $workDir, $keyDir] =
    $argv + [null, null, null, null, null, null, null, null];
if (!$r2EnvFile || !$dbManifestJson || !$backendPath || !$bucket || !$runId || !$workDir || !$keyDir) {
    fwrite(STDERR, "Uso: r2-bucket-backup.php <r2EnvFile> <dbManifestJson> <backendPath> <bucket> <runId> <workDir> <keyDir>\n");
    exit(2);
}
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
    fwrite(STDERR, "ERROR: runId con formato inválido\n");
    exit(2);
}
if ($bucket !== 'pallet-control') {
    fwrite(STDERR, "ERROR: este script está preparado para el bucket productivo pallet-control; bucket recibido: {$bucket}\n");
    exit(2);
}
require $backendPath . '/vendor/autoload.php';
require __DIR__ . '/backup-common.php';

function s3_error_summary(Throwable $e): string
{
    if ($e instanceof AwsException) {
        return 'status=' . $e->getStatusCode() . ' code=' . ($e->getAwsErrorCode() ?? '');
    }
    return 'class=' . get_class($e);
}

$secrets = [];
$failure = null;

try {
    // ---- Custodia de rutas ANTES de crear nada --------------------------------
    $keyIsolation = assert_key_dir_isolated($keyDir, $workDir, [dirname($backendPath)]);
    assert_outputs_fresh([
        $workDir . '/bucket-inventory-window.json',
        $workDir . '/bucket-manifest-plaintext-copy.json',
        $workDir . '/bucket-backup.encrypted.json',
        $workDir . '/bucket-backup-results.json',
        $keyDir . '/bucket-backup-key-' . $runId . '.bin',
    ]);
    ensure_dir($workDir);
    ensure_dir($keyDir);
    acl_restrict_or_fail($keyDir, true, true);
    log_event($workDir, 'bucket_backup_layout_verified', $keyIsolation);

    $totalStart = microtime(true);
    $env = parse_dotenv_secure($r2EnvFile);
    foreach (['R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENDPOINT', 'R2_BUCKET'] as $req) {
        if (empty($env[$req])) {
            throw new RuntimeException("Falta {$req} en el env R2");
        }
    }
    if ($env['R2_BUCKET'] !== $bucket) {
        throw new RuntimeException('R2_BUCKET del env no coincide con el bucket autorizado');
    }
    $secrets = [$env['R2_ACCESS_KEY_ID'], $env['R2_SECRET_ACCESS_KEY']];
    $endpoint = (string)$env['R2_ENDPOINT'];
    $endpointHost = parse_url($endpoint, PHP_URL_HOST);
    $endpointScheme = strtolower((string)parse_url($endpoint, PHP_URL_SCHEME));
    $isCloudflareR2 = is_string($endpointHost) && str_ends_with(strtolower($endpointHost), '.r2.cloudflarestorage.com');
    // Mock local de validación: sólo loopback HTTP y sólo si el env lo declara
    // explícitamente. Nunca aplica a endpoints remotos ni a producción real.
    $isLocalMock = ($env['R2_MOCK_LOCAL'] ?? '') === '1'
        && $endpointScheme === 'http'
        && is_string($endpointHost)
        && (in_array(strtolower($endpointHost), ['127.0.0.1', 'localhost', '::1'], true) || str_ends_with(strtolower($endpointHost), '.localhost'));
    if (!$isCloudflareR2 && !$isLocalMock) {
        throw new RuntimeException('R2_ENDPOINT no es cloudflarestorage.com ni mock local declarado');
    }
    $client = make_s3_client($env);

    // Referencias DB: sólo sirven para CLASIFICAR referenced vs preserved_only.
    // El respaldo del bucket completo no depende de que la lista sea fija:
    // el inventario se vuelve a listar dentro de la ventana.
    $dbManifest = read_json($dbManifestJson);
    if (($dbManifest['manifest_version'] ?? 0) !== 1 || !is_array($dbManifest['references'] ?? null)) {
        throw new RuntimeException('Manifiesto de referencias inválido');
    }
    if (($dbManifest['problems'] ?? []) !== []) {
        throw new RuntimeException('El manifiesto de referencias tiene problemas: ' . json_encode($dbManifest['problems']));
    }
    $referencedPaths = [];
    foreach ($dbManifest['references'] as $ref) {
        $path = (string)($ref['path'] ?? '');
        validate_bucket_object_key($path);
        $referencedPaths[$path] = true;
    }

    // 1) Inventario fresco del bucket completo (ListObjectsV2 paginado).
    $inventory = [
        'complete' => false,
        'object_count' => 0,
        'total_bytes' => 0,
        'pages' => 0,
        'by_first_segment' => [],
        'by_extension' => [],
        'last_modified_min' => null,
        'last_modified_max' => null,
        'objects' => [],
    ];
    $listedKeys = [];
    $continuation = null;
    try {
        do {
            $params = ['Bucket' => $bucket, 'MaxKeys' => 1000];
            if ($continuation !== null) {
                $params['ContinuationToken'] = $continuation;
            }
            $res = $client->listObjectsV2($params);
            $inventory['pages']++;
            foreach (($res['Contents'] ?? []) as $obj) {
                $key = (string)($obj['Key'] ?? '');
                validate_bucket_object_key($key);
                $size = (int)($obj['Size'] ?? 0);
                $lastModified = format_utc_datetime($obj['LastModified'] ?? null);
                $inventory['object_count']++;
                $inventory['total_bytes'] += $size;
                $listedKeys[$key] = true;
                $firstSegment = explode('/', $key, 2)[0];
                $inventory['by_first_segment'][$firstSegment] = ($inventory['by_first_segment'][$firstSegment] ?? 0) + 1;
                $dot = strrpos($key, '.');
                $ext = $dot === false ? '(sin extensión)' : strtolower(substr($key, $dot));
                $inventory['by_extension'][$ext] = ($inventory['by_extension'][$ext] ?? 0) + 1;
                if ($lastModified !== null) {
                    if ($inventory['last_modified_min'] === null || $lastModified < $inventory['last_modified_min']) {
                        $inventory['last_modified_min'] = $lastModified;
                    }
                    if ($inventory['last_modified_max'] === null || $lastModified > $inventory['last_modified_max']) {
                        $inventory['last_modified_max'] = $lastModified;
                    }
                }
                $inventory['objects'][] = [
                    'key' => $key,
                    'size' => $size,
                    'last_modified' => $lastModified,
                ];
            }
            $continuation = $res['NextContinuationToken'] ?? null;
            $isTruncated = (bool)($res['IsTruncated'] ?? false);
            if ($isTruncated && $continuation === null) {
                throw new RuntimeException('ListObjectsV2 truncado sin NextContinuationToken');
            }
        } while ($isTruncated);
        $inventory['complete'] = true;
    } catch (Throwable $e) {
        throw new RuntimeException('Inventario ListObjectsV2 falló tras ' . $inventory['object_count'] . ' objetos: ' . s3_error_summary($e));
    }
    if (!$inventory['complete']) {
        throw new RuntimeException('Inventario del bucket incompleto');
    }

    // 2) Head+Get de CADA objeto listado. Cualquier fallo aborta el run:
    //    no se declara respaldo completo con omisiones.
    $objectsForBackup = [];
    $objectPayloads = [];
    $referencedMissing = [];
    foreach ($referencedPaths as $path => $_) {
        if (!isset($listedKeys[$path])) {
            $referencedMissing[] = $path;
        }
    }
    sort($referencedMissing);

    foreach ($inventory['objects'] as $listed) {
        $key = (string)$listed['key'];
        $archivePath = bucket_archive_path($key);
        try {
            $head = $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
        } catch (Throwable $e) {
            throw new RuntimeException('HeadObject falló para ' . $key . ': ' . s3_error_summary($e));
        }
        try {
            $get = $client->getObject(['Bucket' => $bucket, 'Key' => $key]);
            $bytes = (string)$get['Body'];
        } catch (Throwable $e) {
            throw new RuntimeException('GetObject falló para ' . $key . ': ' . s3_error_summary($e));
        }
        $size = strlen($bytes);
        $headSize = (int)($head['ContentLength'] ?? -1);
        $listedSize = (int)$listed['size'];
        if ($size !== $headSize || $size !== $listedSize) {
            throw new RuntimeException("Tamaño inconsistente para {$key}: get={$size} head={$headSize} list={$listedSize}");
        }
        $sha = hash('sha256', $bytes);
        $entry = [
            'key' => $key,
            'archive_path' => $archivePath,
            'reference_status' => isset($referencedPaths[$key]) ? 'referenced' : 'preserved_only',
            'size_bytes' => $size,
            'sha256' => $sha,
            'listed_size_bytes' => $listedSize,
            'head_size_bytes' => $headSize,
            'content_type' => (string)($head['ContentType'] ?? ''),
            'cache_control' => (string)($head['CacheControl'] ?? ''),
            'content_disposition' => (string)($head['ContentDisposition'] ?? ''),
            'content_encoding' => (string)($head['ContentEncoding'] ?? ''),
            'storage_class' => isset($head['StorageClass']) ? (string)$head['StorageClass'] : null,
            'last_modified' => format_utc_datetime($head['LastModified'] ?? ($listed['last_modified'] ?? null)),
            'etag' => isset($head['ETag']) ? trim((string)$head['ETag'], '"') : null,
            'metadata' => metadata_lower((array)($head['Metadata'] ?? [])),
        ];
        $objectsForBackup[] = $entry;
        $objectPayloads[$archivePath] = base64_encode($bytes);
        unset($bytes, $get, $head);
        log_event($workDir, 'bucket_object_backed_up', [
            'key' => $key,
            'bytes' => $size,
            'sha256' => $sha,
            'reference_status' => $entry['reference_status'],
        ]);
    }

    // 3) Resúmenes y evidencias saneadas (sin bytes en claro).
    $referencedCount = 0;
    $preservedCount = 0;
    $referencedBytes = 0;
    $preservedBytes = 0;
    foreach ($objectsForBackup as $entry) {
        if ($entry['reference_status'] === 'referenced') {
            $referencedCount++;
            $referencedBytes += (int)$entry['size_bytes'];
        } else {
            $preservedCount++;
            $preservedBytes += (int)$entry['size_bytes'];
        }
    }
    $inventoryFile = [
        'generated_at_utc' => utc_now(),
        'bucket' => $bucket,
        'complete' => true,
        'object_count' => $inventory['object_count'],
        'total_bytes' => $inventory['total_bytes'],
        'pages' => $inventory['pages'],
        'by_first_segment' => $inventory['by_first_segment'],
        'by_extension' => $inventory['by_extension'],
        'last_modified_min' => $inventory['last_modified_min'],
        'last_modified_max' => $inventory['last_modified_max'],
        'objects' => $inventory['objects'],
    ];
    write_json($workDir . '/bucket-inventory-window.json', $inventoryFile);

    $bucketManifest = [
        'manifest_version' => 1,
        'created_at' => utc_now(),
        'recovery_id' => $runId,
        'bucket' => $bucket,
        'backup_scope' => 'full bucket pallet-control at freeze window; referenced vs preserved_only classified from db-path-manifest.json',
        'hash_algorithm' => 'sha256',
        'reference_classification' => [
            'source' => 'db-path-manifest.json',
            'referenced_status' => 'referenced',
            'preserved_only_status' => 'preserved_only',
            'note' => 'preserved_only objects are not referenced by pallet_photos/pallet_base_photos/order_ticket_photos in this snapshot; they do not create rows, are not auto-reincorporated into the application and are not deleted from the origin bucket',
        ],
        'consistency' => 'fresh ListObjectsV2 inside frozen window; HeadObject+GetObject per listed object; any object failure aborts the run before declaring complete',
        'referenced_missing_from_bucket' => $referencedMissing,
        'objects' => $objectsForBackup,
        'summary' => [
            'object_count' => count($objectsForBackup),
            'total_bytes' => $inventory['total_bytes'],
            'referenced_count' => $referencedCount,
            'referenced_bytes' => $referencedBytes,
            'preserved_only_count' => $preservedCount,
            'preserved_only_bytes' => $preservedBytes,
        ],
    ];
    write_json($workDir . '/bucket-manifest-plaintext-copy.json', $bucketManifest);

    $package = [
        'format' => 'pallet-prod-bucket-backup-package-v1',
        'manifest' => $bucketManifest,
        'objects_base64' => $objectPayloads,
    ];
    $packageJson = json_encode($package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($packageJson)) {
        throw new RuntimeException('No se pudo serializar el paquete del bucket');
    }
    $bucketBackup = encrypt_bytes_to_envelope(
        $packageJson,
        $workDir . '/bucket-backup.encrypted.json',
        $keyDir . '/bucket-backup-key-' . $runId . '.bin',
        'pallet-control-prod-bucket-backup-v1|' . $runId
    );
    unset($packageJson, $objectPayloads, $objectsForBackup);

    write_json($workDir . '/bucket-backup-results.json', [
        'execution' => 'ok',
        'run_id' => $runId,
        'bucket' => $bucket,
        'object_count' => $inventory['object_count'],
        'total_bytes' => $inventory['total_bytes'],
        'referenced_count' => $referencedCount,
        'referenced_bytes' => $referencedBytes,
        'preserved_only_count' => $preservedCount,
        'preserved_only_bytes' => $preservedBytes,
        'referenced_missing_from_bucket' => $referencedMissing,
        'inventory_complete' => true,
        'envelope' => 'bucket-backup.encrypted.json',
        'envelope_sha256' => $bucketBackup['sha256'],
        'key_file' => basename($bucketBackup['key_path']),
        'key_acl' => $bucketBackup['key_acl'],
        'operations' => ['ListObjectsV2', 'HeadObject', 'GetObject'],
        'remote_writes' => false,
        'timings_ms' => (int)round((microtime(true) - $totalStart) * 1000),
    ]);
    log_event($workDir, 'bucket_backup_finished', ['run_id' => $runId, 'objects' => $inventory['object_count']]);

    echo "OK run_id={$runId} bucket_objects={$inventory['object_count']} bytes={$inventory['total_bytes']} "
        . "referenced={$referencedCount} preserved_only={$preservedCount}\n";
    echo "envelope: bucket-backup.encrypted.json (clave en {$keyDir})\n";
} catch (Throwable $e) {
    $failure = $e;
}
if ($failure !== null) {
    fail_lab($workDir, 'Respaldo de bucket incompleto: ' . $failure->getMessage(), $secrets);
}
