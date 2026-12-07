<?php

declare(strict_types=1);

// Mock S3 local SOLO para validación ficticia del paquete de respaldo.
// Sirve ListObjectsV2, HeadObject y GetObject desde un manifiesto JSON +
// archivos locales. No implementa escritura, ni autenticación real, ni TLS.
// Uso: MOCK_R2_MANIFEST=<ruta.json> php -S 127.0.0.1:8799 mock-r2-s3.php

$manifestPath = getenv('MOCK_R2_MANIFEST') ?: __DIR__ . '/mock-r2-objects.json';
$manifestDir = dirname($manifestPath);
$manifest = json_decode((string)file_get_contents($manifestPath), true);
if (!is_array($manifest) || !isset($manifest['bucket'], $manifest['objects']) || !is_array($manifest['objects'])) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo "mock manifest invalid\n";
    return;
}

$bucket = (string)$manifest['bucket'];
$objects = [];
foreach ($manifest['objects'] as $o) {
    if (!is_array($o) || empty($o['key']) || empty($o['file'])) {
        continue;
    }
    $o['abs_file'] = $manifestDir . '/' . str_replace('\\', '/', (string)$o['file']);
    if (!is_file($o['abs_file'])) {
        continue;
    }
    $objects[(string)$o['key']] = $o;
}
$keys = array_keys($objects);
sort($keys, SORT_STRING);
$failHead = array_fill_keys($manifest['fail']['head_keys'] ?? [], true);
$failGet = array_fill_keys($manifest['fail']['get_keys'] ?? [], true);

function xml_escape(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function s3_error(int $status, string $code, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<Error><Code>' . xml_escape($code) . '</Code><Message>' . xml_escape($message) . '</Message></Error>';
}

function rfc1123(string $iso): string
{
    $ts = strtotime($iso);
    return $ts === false ? gmdate('D, d M Y H:i:s \G\M\T') : gmdate('D, d M Y H:i:s \G\M\T', $ts);
}

$uriPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$base = '/' . $bucket;
$key = null;
if ($uriPath === $base || $uriPath === $base . '/') {
    $key = '';
} elseif (str_starts_with($uriPath, $base . '/')) {
    $key = rawurldecode(substr($uriPath, strlen($base) + 1));
} else {
    s3_error(404, 'NoSuchBucket', 'bucket no encontrado en mock');
    return;
}

// --- ListObjectsV2 -------------------------------------------------------------
if ($key === '') {
    $listType = (string)($_GET['list-type'] ?? '');
    if ($method !== 'GET' || $listType !== '2') {
        s3_error(400, 'InvalidRequest', 'sólo ListObjectsV2 está implementado para el bucket');
        return;
    }
    $prefix = (string)($_GET['prefix'] ?? '');
    $maxKeys = (int)($_GET['max-keys'] ?? 1000);
    if ($maxKeys <= 0) {
        $maxKeys = 1000;
    }
    $filtered = [];
    foreach ($keys as $k) {
        if ($prefix === '' || str_starts_with($k, $prefix)) {
            $filtered[] = $k;
        }
    }
    $token = (string)($_GET['continuation-token'] ?? '');
    $start = $token === '' ? 0 : (int)$token;
    if ($start < 0 || $start > count($filtered)) {
        s3_error(400, 'InvalidArgument', 'continuation-token inválido');
        return;
    }
    $page = array_slice($filtered, $start, $maxKeys);
    $nextIndex = $start + count($page);
    $hasMore = $nextIndex < count($filtered);

    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
    echo '<Name>' . xml_escape($bucket) . '</Name>';
    echo '<Prefix>' . xml_escape($prefix) . '</Prefix>';
    echo '<KeyCount>' . count($page) . '</KeyCount>';
    echo '<MaxKeys>' . $maxKeys . '</MaxKeys>';
    echo '<IsTruncated>' . ($hasMore ? 'true' : 'false') . '</IsTruncated>';
    if ($hasMore) {
        echo '<NextContinuationToken>' . $nextIndex . '</NextContinuationToken>';
    }
    foreach ($page as $k) {
        $o = $objects[$k];
        $etag = '"' . md5_file($o['abs_file']) . '"';
        echo '<Contents>';
        echo '<Key>' . xml_escape($k) . '</Key>';
        echo '<LastModified>' . xml_escape((string)($o['last_modified'] ?? gmdate('c'))) . '</LastModified>';
        echo '<ETag>' . xml_escape($etag) . '</ETag>';
        echo '<Size>' . (int)filesize($o['abs_file']) . '</Size>';
        echo '<StorageClass>STANDARD</StorageClass>';
        echo '</Contents>';
    }
    echo '</ListBucketResult>';
    return;
}

// --- HeadObject / GetObject ------------------------------------------------------
if (!isset($objects[$key])) {
    s3_error(404, 'NoSuchKey', 'clave no encontrada en mock');
    return;
}
$o = $objects[$key];
$abs = $o['abs_file'];
$size = (int)filesize($abs);

if ($method === 'HEAD') {
    if (isset($failHead[$key])) {
        s3_error(500, 'InternalError', 'fallo mock de HeadObject');
        return;
    }
    header('Content-Type: ' . (string)($o['content_type'] ?? 'application/octet-stream'));
    header('Content-Length: ' . $size);
    header('ETag: "' . md5_file($abs) . '"');
    header('Last-Modified: ' . rfc1123((string)($o['last_modified'] ?? gmdate('c'))));
    header('x-amz-storage-class: STANDARD');
    if (!empty($o['cache_control'])) {
        header('Cache-Control: ' . (string)$o['cache_control']);
    }
    foreach ((array)($o['metadata'] ?? []) as $mk => $mv) {
        header('x-amz-meta-' . strtolower((string)$mk) . ': ' . (string)$mv);
    }
    http_response_code(200);
    return;
}

if ($method === 'GET') {
    if (isset($failGet[$key])) {
        s3_error(500, 'InternalError', 'fallo mock de GetObject');
        return;
    }
    header('Content-Type: ' . (string)($o['content_type'] ?? 'application/octet-stream'));
    header('Content-Length: ' . $size);
    header('ETag: "' . md5_file($abs) . '"');
    header('Last-Modified: ' . rfc1123((string)($o['last_modified'] ?? gmdate('c'))));
    if (!empty($o['cache_control'])) {
        header('Cache-Control: ' . (string)$o['cache_control']);
    }
    foreach ((array)($o['metadata'] ?? []) as $mk => $mv) {
        header('x-amz-meta-' . strtolower((string)$mk) . ': ' . (string)$mv);
    }
    readfile($abs);
    return;
}

s3_error(405, 'MethodNotAllowed', 'método no soportado por el mock');
