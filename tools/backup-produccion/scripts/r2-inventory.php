<?php

declare(strict_types=1);

// Comprobación de acceso + inventario de sólo lectura (List/Head) sobre el
// bucket R2 productivo `pallet-control`. NUNCA descarga objetos ni escribe.
// Sólo operaciones: HeadBucket, ListObjectsV2 (paginado).
//
// Uso: php r2-inventory.php <envFile> <backendPath> <bucket> <outJson>
//   envFile:    archivo con R2_ENDPOINT/R2_ACCESS_KEY_ID/R2_SECRET_ACCESS_KEY
//   backendPath: raíz de pallet-backend (vendor/autoload.php con aws-sdk-php)
//   bucket:     'pallet-control' en producción

if ($argc !== 5) {
    fwrite(STDERR, "Uso: r2-inventory.php <envFile> <backendPath> <bucket> <outJson>\n");
    exit(2);
}

[$script, $envFile, $backendPath, $bucket, $outJson] = $argv;
require $backendPath . '/vendor/autoload.php';

use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;

function fail_out(string $msg): never
{
    fwrite(STDERR, "ERROR: {$msg}\n");
    exit(1);
}

$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $k = trim($k);
    $v = trim($v);
    if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
        $v = substr($v, 1, -1);
    }
    $env[$k] = $v;
}

foreach (['R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENDPOINT'] as $req) {
    if (empty($env[$req])) {
        fail_out("Falta {$req} en {$envFile}");
    }
}
if ($bucket === '' || $bucket === 'pallet-control-staging') {
    fail_out('Bucket inválido para este chequeo (se esperaba pallet-control u otro explícito)');
}

$endpoint = $env['R2_ENDPOINT'];
$host = parse_url($endpoint, PHP_URL_HOST);
if (!is_string($host) || !str_ends_with($host, '.r2.cloudflarestorage.com')) {
    fail_out('R2_ENDPOINT no es un endpoint cloudflarestorage.com');
}

$client = new S3Client([
    'version' => 'latest',
    'region' => 'auto',
    'endpoint' => $endpoint,
    'use_path_style_endpoint' => true,
    'credentials' => new Credentials($env['R2_ACCESS_KEY_ID'], $env['R2_SECRET_ACCESS_KEY']),
    'retries' => 2,
    'http' => ['connect_timeout' => 10, 'timeout' => 60],
]);

$out = [
    'generated_at_utc' => gmdate('Y-m-d\TH:i:s.v\Z'),
    'bucket' => $bucket,
    'endpoint_host' => $host,
    'credential_key_id_prefix' => substr($env['R2_ACCESS_KEY_ID'], 0, 4) . '…', // sólo prefijo, no secreto completo
    'operations' => ['HeadBucket', 'ListObjectsV2'],
    'writes_or_downloads_performed' => false,
];

// 1) Sonda de acceso mínima: ListObjectsV2 MaxKeys=1.
//    HeadBucket puede dar 403 con tokens "Object Read" aunque List funcione;
//    la operación realmente requerida por el inventario es List.
try {
    $probe = $client->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1]);
    $out['access_probe'] = [
        'ok' => true,
        'key_count_page' => $probe['KeyCount'] ?? 0,
        'is_truncated' => $probe['IsTruncated'] ?? null,
    ];
    try {
        $client->headBucket(['Bucket' => $bucket]);
        $out['head_bucket'] = ['ok' => true];
    } catch (AwsException $e) {
        $out['head_bucket'] = [
            'ok' => false,
            'status' => $e->getStatusCode(),
            'code' => $e->getAwsErrorCode(),
            'note' => 'HeadBucket no disponible con este token; ListObjectsV2 sí — suficiente para inventario',
        ];
    }
} catch (AwsException $e) {
    $out['access_probe'] = [
        'ok' => false,
        'status' => $e->getStatusCode(),
        'code' => $e->getAwsErrorCode(),
    ];
    file_put_contents($outJson, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "ACCESS_FAIL status={$e->getStatusCode()} code={$e->getAwsErrorCode()}\n";
    exit(3);
}

// 2) Inventario completo por ListObjectsV2 (sin descargas) -------------------------
$started = microtime(true);
$count = 0;
$totalBytes = 0;
$byFirstSegment = [];
$byExtension = [];
$minLastModified = null;
$maxLastModified = null;
$sampleKeys = [];
$pages = 0;
$continuation = null;

try {
    do {
        $params = ['Bucket' => $bucket, 'MaxKeys' => 1000];
        if ($continuation !== null) {
            $params['ContinuationToken'] = $continuation;
        }
        $res = $client->listObjectsV2($params);
        $pages++;
        foreach (($res['Contents'] ?? []) as $obj) {
            $count++;
            $size = (int)($obj['Size'] ?? 0);
            $totalBytes += $size;
            $key = (string)$obj['Key'];
            $seg1 = explode('/', $key, 2)[0];
            $byFirstSegment[$seg1] = ($byFirstSegment[$seg1] ?? 0) + 1;
            $dot = strrpos($key, '.');
            $ext = $dot === false ? '(sin extensión)' : strtolower(substr($key, $dot));
            $byExtension[$ext] = ($byExtension[$ext] ?? 0) + 1;
            $lm = $obj['LastModified'] ?? null;
            if ($lm instanceof DateTimeInterface) {
                $lm = $lm->format('c');
            }
            if (is_string($lm)) {
                if ($minLastModified === null || $lm < $minLastModified) {
                    $minLastModified = $lm;
                }
                if ($maxLastModified === null || $lm > $maxLastModified) {
                    $maxLastModified = $lm;
                }
            }
            if (count($sampleKeys) < 20) {
                $sampleKeys[] = ['key' => $key, 'size' => $size, 'last_modified' => $lm];
            }
        }
        $continuation = $res['NextContinuationToken'] ?? null;
        $isTruncated = (bool)($res['IsTruncated'] ?? false);
    } while ($isTruncated && $continuation !== null);
} catch (AwsException $e) {
    $out['list_error'] = [
        'status' => $e->getStatusCode(),
        'code' => $e->getAwsErrorCode(),
        'message_class' => get_class($e),
        'objects_seen_before_error' => $count,
    ];
    file_put_contents($outJson, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "LIST_FAIL after {$count} objects status={$e->getStatusCode()} code={$e->getAwsErrorCode()}\n";
    exit(4);
}

arsort($byFirstSegment);
arsort($byExtension);
$out['inventory'] = [
    'object_count' => $count,
    'total_bytes' => $totalBytes,
    'total_mb_decimal' => round($totalBytes / 1e6, 2),
    'pages' => $pages,
    'by_first_segment' => $byFirstSegment,
    'by_extension' => $byExtension,
    'last_modified_min' => $minLastModified,
    'last_modified_max' => $maxLastModified,
    'sample_first20' => $sampleKeys,
];
$out['elapsed_ms'] = (int)round((microtime(true) - $started) * 1000);
file_put_contents($outJson, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "OK objects={$count} bytes={$totalBytes} pages={$pages} en {$out['elapsed_ms']} ms\n";
