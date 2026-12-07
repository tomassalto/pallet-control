<?php

declare(strict_types=1);

// Verificación LOCAL de un respaldo de bucket completo ya generado.
// Descifra bucket-backup.encrypted.json con su clave en custodia separada y
// escribe una copia de preservación en almacenamiento local privado bajo
// bucket-full/<runId>/<clave-original>. NO conecta DB, NO conecta la
// aplicación, NO publica objetos y NO crea referencias en las tablas de fotos.
// Los objetos classified=preserved_only quedan sólo preservados.
//
// Uso: php verify-bucket-backup.php <workDir> <keyDir> <verifyRoot>
//   verifyRoot: directorio local privado dedicado, fuera del repo/workDir/keyDir
//               y de cualquier worktree git. Debe estar vacío para el runId.

[$script, $workDir, $keyDir, $verifyRoot] = $argv + [null, null, null, null];
if (!$workDir || !$keyDir || !$verifyRoot) {
    fwrite(STDERR, "Uso: verify-bucket-backup.php <workDir> <keyDir> <verifyRoot>\n");
    exit(2);
}
require __DIR__ . '/backup-common.php';

$report = ['started_at' => utc_now(), 'result' => 'IN_PROGRESS'];
$secrets = [];
$reportPath = null;
$sidecarPath = null;
$preservedPrefix = null;

$fail = static function (string $msg) use ($verifyRoot, &$report, &$reportPath, &$secrets): never {
    $report['finished_at'] = utc_now();
    $report['result'] = 'FAIL';
    $report['error'] = sanitize_text($msg, $secrets);
    if ($reportPath !== null && is_dir($verifyRoot) && !is_file($reportPath)) {
        @write_json($reportPath, $report);
    } elseif (is_dir($verifyRoot) && $reportPath !== null) {
        @write_json(
            $verifyRoot . '/_bucket-full-verify-failed-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3)) . '.json',
            $report
        );
    }
    fwrite(STDERR, 'ERROR: ' . sanitize_text($msg, $secrets) . "\n");
    exit(1);
};

try {
    // ---- Entradas y custodia ----------------------------------------------------
    $keyIsolation = assert_key_dir_isolated($keyDir, $workDir);
    foreach (['db-path-manifest.json', 'bucket-manifest-plaintext-copy.json', 'bucket-backup.encrypted.json'] as $f) {
        if (!is_file($workDir . '/' . $f)) {
            $fail('Falta ' . $f . ' en workDir');
        }
    }
    $dbManifest = read_json($workDir . '/db-path-manifest.json');
    $bucketPlainManifest = read_json($workDir . '/bucket-manifest-plaintext-copy.json');
    $runId = (string)($bucketPlainManifest['recovery_id'] ?? '');
    if ($runId === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
        $fail('bucket-manifest-plaintext-copy.json sin recovery_id válido');
    }
    // Consistencia del recovery ID con los demás manifiestos presentes.
    foreach (['pg-backup-manifest.json' => 'run_id', 'object-manifest-plaintext-copy.json' => 'recovery_id'] as $file => $field) {
        $path = $workDir . '/' . $file;
        if (is_file($path)) {
            $other = read_json($path);
            if ((string)($other[$field] ?? '') !== $runId) {
                $fail("{$file} no corresponde al recovery_id del respaldo de bucket");
            }
        }
    }
    $keyPath = $keyDir . '/bucket-backup-key-' . $runId . '.bin';
    if (!is_file($keyPath)) {
        $fail('Falta clave bucket-backup-key-' . $runId . '.bin');
    }

    // Clasificación referenciada vs sólo preservada desde la DB manifest.
    if (($dbManifest['manifest_version'] ?? 0) !== 1 || !is_array($dbManifest['references'] ?? null)) {
        $fail('db-path-manifest.json inválido');
    }
    $referencedPaths = [];
    foreach ($dbManifest['references'] as $ref) {
        $path = (string)($ref['path'] ?? '');
        validate_bucket_object_key($path);
        $referencedPaths[$path] = true;
    }

    // Aislamiento del destino local antes de escribir nada.
    foreach (['workDir' => $workDir, 'keyDir' => $keyDir] as $label => $base) {
        if (path_is_within($verifyRoot, $base) || path_is_within($base, $verifyRoot)) {
            $fail("verifyRoot se solapa con {$label}: " . resolve_absolute_path($verifyRoot));
        }
    }
    $gitTop = git_toplevel_for($verifyRoot);
    if ($gitTop !== null) {
        $fail('verifyRoot está dentro de un worktree git: ' . $gitTop);
    }
    $resolvedVerifyRoot = rtrim(resolve_absolute_path($verifyRoot), '/');
    if (file_exists($resolvedVerifyRoot) && !is_dir($resolvedVerifyRoot)) {
        $fail('verifyRoot existe y no es un directorio: ' . $resolvedVerifyRoot);
    }
    if (!is_dir($resolvedVerifyRoot)) {
        if (!is_dir(dirname($resolvedVerifyRoot)) || !is_writable(dirname($resolvedVerifyRoot))) {
            $fail('verifyRoot no existe y su padre no es escribible: ' . $resolvedVerifyRoot);
        }
    } elseif (!is_writable($resolvedVerifyRoot)) {
        $fail('verifyRoot no es escribible: ' . $resolvedVerifyRoot);
    }

    $preservedPrefix = 'bucket-full/' . $runId;
    $preservedAbsPrefix = $resolvedVerifyRoot . '/' . $preservedPrefix . '/';
    $reportPath = $resolvedVerifyRoot . '/_bucket-full-' . $runId . '-verify-report.json';
    $sidecarPath = $resolvedVerifyRoot . '/_bucket-full-' . $runId . '-objects.json';
    assert_outputs_fresh([$resolvedVerifyRoot . '/' . $preservedPrefix, $reportPath, $sidecarPath]);

    // Crear raíz de evidencia local privada antes de descifrar para poder
    // registrar fallos de verificación sin tocar workDir/keyDir.
    ensure_private_dir($resolvedVerifyRoot);
    $report['verify_root'] = $resolvedVerifyRoot;
    $report['key_dir_isolation'] = $keyIsolation;

    // ---- Descifrado y verificación íntegra en memoria ----------------------------
    $plain = decrypt_envelope_to_bytes(
        $workDir . '/bucket-backup.encrypted.json',
        $keyPath,
        'pallet-control-prod-bucket-backup-v1|' . $runId
    );
    $package = json_decode($plain, true);
    unset($plain);
    if (!is_array($package) || ($package['format'] ?? '') !== 'pallet-prod-bucket-backup-package-v1') {
        $fail('Paquete de bucket con formato no reconocido');
    }
    $manifest = $package['manifest'] ?? null;
    if (!is_array($manifest) || ($manifest['recovery_id'] ?? '') !== $runId || ($manifest['bucket'] ?? '') !== 'pallet-control') {
        $fail('Manifiesto del paquete de bucket no corresponde al run/bucket esperado');
    }
    $objects = $manifest['objects'] ?? null;
    $payloads = $package['objects_base64'] ?? null;
    if (!is_array($objects) || !is_array($payloads)) {
        $fail('Paquete de bucket sin objects/objects_base64');
    }

    $verified = [];
    $seenKeys = [];
    $referencedMissing = [];
    foreach ($referencedPaths as $path => $_) {
        $seenKeys[$path] = false;
    }
    foreach ($objects as $i => $entry) {
        foreach (['key', 'archive_path', 'size_bytes', 'sha256', 'reference_status'] as $f) {
            if (!array_key_exists($f, (array)$entry)) {
                $fail("Entrada de objeto incompleta (falta {$f}) en índice {$i}");
            }
        }
        $key = (string)$entry['key'];
        validate_bucket_object_key($key);
        if (bucket_archive_path($key) !== (string)$entry['archive_path']) {
            $fail('archive_path no preserva la clave original: ' . $key);
        }
        $status = (string)$entry['reference_status'];
        if (!in_array($status, ['referenced', 'preserved_only'], true)) {
            $fail('reference_status inválido para ' . $key);
        }
        $expectedStatus = isset($referencedPaths[$key]) ? 'referenced' : 'preserved_only';
        if ($status !== $expectedStatus) {
            $fail("Clasificación incorrecta para {$key}: {$status} != {$expectedStatus}");
        }
        if (isset($seenKeys[$key])) {
            $seenKeys[$key] = true;
        }
        $archivePath = (string)$entry['archive_path'];
        $encoded = $payloads[$archivePath] ?? null;
        if (!is_string($encoded)) {
            $fail('Falta payload en el paquete de bucket: ' . $archivePath);
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || base64_encode($bytes) !== $encoded) {
            $fail('Payload base64 inválido o no canónico: ' . $archivePath);
        }
        if (strlen($bytes) !== (int)$entry['size_bytes'] || !hash_equals((string)$entry['sha256'], hash('sha256', $bytes))) {
            $fail('Payload del paquete de bucket no coincide con el manifiesto: ' . $archivePath);
        }
        $verified[] = ['entry' => $entry, 'bytes' => $bytes];
    }
    foreach ($seenKeys as $path => $found) {
        if (!$found) {
            $referencedMissing[] = $path;
        }
    }
    if ($referencedMissing !== []) {
        $fail('Referencias DB ausentes del respaldo de bucket: ' . json_encode($referencedMissing));
    }

    // ---- Escritura de la copia de preservación local -----------------------------
    $written = [];
    $prefixAbs = $resolvedVerifyRoot . '/' . $preservedPrefix;
    ensure_dir($prefixAbs);
    foreach ($verified as $item) {
        $entry = $item['entry'];
        $key = (string)$entry['key'];
        $rel = bucket_preserved_relative_path($runId, $key);
        $dest = $resolvedVerifyRoot . '/' . $rel;
        if (!path_is_within($dest, $resolvedVerifyRoot)) {
            $fail('Destino de preservación fuera de verifyRoot: ' . $key);
        }
        if (file_exists($dest)) {
            $fail('Destino de preservación ya existe: ' . $rel);
        }
        ensure_dir(dirname($dest));
        write_file_all($dest, $item['bytes'], true);
        clearstatcache(true, $dest);
        if (!hash_equals((string)$entry['sha256'], sha256_file($dest)) || filesize($dest) !== (int)$entry['size_bytes']) {
            $fail('Objeto preservado no coincide tras escritura: ' . $key);
        }
        $written[] = [
            'key' => $key,
            'reference_status' => $entry['reference_status'],
            'relative_path' => $rel,
            'size_bytes' => (int)$entry['size_bytes'],
            'sha256' => (string)$entry['sha256'],
            'content_type' => $entry['content_type'] ?? null,
            'cache_control' => $entry['cache_control'] ?? null,
            'metadata' => $entry['metadata'] ?? [],
        ];
        unset($item['bytes']);
    }
    unset($verified, $package);

    $referencedCount = 0;
    $preservedCount = 0;
    $totalBytes = 0;
    foreach ($written as $w) {
        $totalBytes += (int)$w['size_bytes'];
        if ($w['reference_status'] === 'referenced') {
            $referencedCount++;
        } else {
            $preservedCount++;
        }
    }
    write_json($sidecarPath, [
        'run_id' => $runId,
        'created_at' => utc_now(),
        'verify_root' => $resolvedVerifyRoot,
        'preserved_prefix' => $preservedPrefix . '/',
        'objects' => $written,
    ]);
    $report['result'] = 'BUCKET_PRESERVED_VERIFIED';
    $report['finished_at'] = utc_now();
    $report['summary'] = [
        'objects' => count($written),
        'referenced' => $referencedCount,
        'preserved_only' => $preservedCount,
        'total_bytes' => $totalBytes,
        'preserved_prefix' => $preservedPrefix . '/',
        'sidecar' => basename($sidecarPath),
    ];
    $report['scope'] = 'copia local privada de preservación; sin DB, sin aplicación, sin publicación, sin creación de referencias';
    $report['database_writes'] = false;
    $report['application_connected'] = false;
    $report['remote_operations'] = false;
    write_json($reportPath, $report);

    echo "BUCKET_PRESERVED_VERIFIED run_id={$runId} objects=" . count($written)
        . " referenced={$referencedCount} preserved_only={$preservedCount} bytes={$totalBytes}\n";
    echo "verify_root={$resolvedVerifyRoot}\n";
} catch (Throwable $e) {
    $fail($e->getMessage());
}
