<?php

declare(strict_types=1);

// Diagnóstico mínimo: HeadBucket + ListObjectsV2(MaxKeys=1) sobre un bucket dado.
// Uso: php r2-head-debug.php <envFile> <backendPath> <bucket>
// Imprime clase de excepción, status y código AWS; nunca secretos.

[$script, $envFile, $backendPath, $bucket] = $argv + [null, null, null, null, null];
if (!$envFile || !$backendPath || !$bucket) {
    fwrite(STDERR, "Uso: r2-head-debug.php <envFile> <backendPath> <bucket>\n");
    exit(2);
}
require $backendPath . '/vendor/autoload.php';

$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim(trim($v), " \t\"'");
}

$client = new Aws\S3\S3Client([
    'version' => 'latest',
    'region' => 'auto',
    'endpoint' => $env['R2_ENDPOINT'],
    'use_path_style_endpoint' => true,
    'credentials' => new Aws\Credentials\Credentials($env['R2_ACCESS_KEY_ID'], $env['R2_SECRET_ACCESS_KEY']),
    'retries' => 0,
    'http' => ['connect_timeout' => 10, 'timeout' => 30],
]);

foreach ([['headBucket', ['Bucket' => $bucket]], ['listObjectsV2', ['Bucket' => $bucket, 'MaxKeys' => 1]]] as [$op, $args]) {
    try {
        $r = $client->{$op}($args);
        echo strtoupper($op) . " OK";
        if ($op === 'listObjectsV2') {
            echo " KeyCount=" . ($r['KeyCount'] ?? '?') . " IsTruncated=" . var_export($r['IsTruncated'] ?? null, true);
        }
        echo "\n";
    } catch (Throwable $e) {
        $status = $e instanceof Aws\Exception\AwsException ? $e->getStatusCode() : '-';
        $code = $e instanceof Aws\Exception\AwsException ? $e->getAwsErrorCode() : '';
        // Mensaje puede contener la URL firmada: recortar query string.
        $msg = preg_replace('/\?.*$/', '?<query-redacted>', $e->getMessage());
        echo strtoupper($op) . " FAIL class=" . get_class($e) . " status={$status} code={$code} msg=" . substr((string)$msg, 0, 240) . "\n";
    }
}
