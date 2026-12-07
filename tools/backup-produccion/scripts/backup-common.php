<?php

declare(strict_types=1);

// Utilidades compartidas para el respaldo productivo Pallet Control.
// Adaptadas del ensayo conjunto autorizado pallet-dr-lab
// (20261203T015349Z-fe9ccbf7/scripts/joint_common.php) — mismo formato de
// sobre AES-256-GCM, mismas funciones de custodia de claves y sanitización.
// Este archivo NO contiene secretos.
//
// Endurecimientos aplicados (2026-12-04, corrección del paquete de
// preparación): rutas resueltas antes de escribir, keyDir verificado fuera
// de workDir/repo, escrituras completas y exclusivas, ACL obligatoria para
// claves e intermedios en claro, validación estricta del sobre GCM
// (formato/algoritmo/base64/clave 32B/IV 12B/tag 16B), fingerprints
// deterministas de filas y comparación canónica de esquema.

use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;

const ENVELOPE_FORMAT = 'pallet-prod-backup-encryption-v1';
const ENVELOPE_ALGORITHM = 'AES-256-GCM';

function utc_now(): string
{
    return gmdate('Y-m-d\TH:i:s.v\Z');
}

function format_utc_datetime(mixed $value): ?string
{
    if ($value instanceof DateTimeInterface) {
        return $value->format('c');
    }
    return is_string($value) && $value !== '' ? $value : null;
}

function ensure_dir(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
        throw new RuntimeException('No se pudo crear directorio: ' . $path);
    }
}

// Directorio para intermedios EN CLARO: se crea con ACL restringida al
// usuario actual. Si la custodia no puede verificarse, se aborta.
function ensure_private_dir(string $path): void
{
    ensure_dir($path);
    acl_restrict_or_fail($path, true, true);
}

// Escritura completa y verificada: falla si el archivo ya existe
// (exclusiveCreate) o si no se escriben exactamente strlen($contents) bytes.
function write_file_all(string $path, string $contents, bool $exclusiveCreate = false): void
{
    $mode = $exclusiveCreate ? 'x' : 'wb';
    $fh = @fopen($path, $mode);
    if ($fh === false) {
        throw new RuntimeException(
            ($exclusiveCreate ? 'El archivo ya existe o no se pudo crear (sin sobrescritura): ' : 'No se pudo abrir para escribir: ')
            . $path
        );
    }
    $written = 0;
    $len = strlen($contents);
    while ($written < $len) {
        $n = fwrite($fh, substr($contents, $written));
        if ($n === false || $n === 0) {
            fclose($fh);
            throw new RuntimeException('Escritura incompleta en: ' . $path);
        }
        $written += $n;
    }
    if (!fflush($fh)) {
        fclose($fh);
        throw new RuntimeException('fflush falló en: ' . $path);
    }
    fclose($fh);
    clearstatcache(true, $path);
    $size = filesize($path);
    if ($size !== $len) {
        throw new RuntimeException('Verificación de escritura falló (tamaño) en: ' . $path);
    }
}

function write_json(string $path, array $data, bool $exclusiveCreate = false): void
{
    write_file_all(
        $path,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        $exclusiveCreate
    );
}

function read_json(string $path): array
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('No se pudo leer JSON: ' . $path);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('JSON inválido: ' . $path);
    }
    return $data;
}

function log_event(string $evidenceDir, string $event, array $data = []): void
{
    ensure_dir($evidenceDir . '/logs');
    $row = ['ts' => utc_now(), 'event' => $event] + $data;
    file_put_contents(
        $evidenceDir . '/logs/events.jsonl',
        json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function sanitize_text(string $text, array $secrets = []): string
{
    foreach ($secrets as $value) {
        if (is_string($value) && strlen($value) >= 8) {
            $text = str_replace($value, '<redacted>', $text);
        }
    }
    $text = preg_replace('/(X-Amz-Credential=)[^\/\s&]+/i', '$1<redacted>', $text) ?? $text;
    $text = preg_replace('/(Authorization:\s*AWS4-HMAC-SHA256\s+Credential=)[^\/\s,]+/i', '$1<redacted>', $text) ?? $text;
    return $text;
}

function fail_lab(string $evidenceDir, string $message, array $secrets = [], array $extra = []): never
{
    $safe = sanitize_text($message, $secrets);
    log_event($evidenceDir, 'error', ['message' => $safe] + $extra);
    fwrite(STDERR, "ERROR: " . $safe . "\n");
    exit(1);
}

function parse_dotenv_secure(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('Archivo de entorno no encontrado');
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('No se pudo leer archivo de entorno');
    }
    $out = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = substr($line, 7);
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }
        $out[$key] = $value;
    }
    return $out;
}

function env_key_names(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $names = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=/', $line, $m)) {
            $names[] = $m[1];
        }
    }
    sort($names);
    return $names;
}

// --- Rutas resueltas y custodia de directorios ---------------------------------

// Resuelve a ruta absoluta normalizada aunque el path no exista aún:
// realpath() del ancestro existente más cercano + resto literal.
function resolve_absolute_path(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $isAbsolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1
        || str_starts_with($path, '//');
    if (!$isAbsolute) {
        $path = getcwd() . '/' . $path;
    }
    $parts = [];
    $tail = [];
    $probe = $path;
    while ($probe !== '' && $probe !== '/' && $probe !== '.' && !preg_match('/^[A-Za-z]:\/?$/', $probe)) {
        if (is_dir($probe)) {
            break;
        }
        array_unshift($tail, basename($probe));
        $parent = dirname($probe);
        if ($parent === $probe) {
            break;
        }
        $probe = $parent;
    }
    $base = is_dir($probe) ? (realpath($probe) ?: $probe) : $probe;
    if ($base === false) {
        $base = $probe;
    }
    $resolved = rtrim(str_replace('\\', '/', (string)$base), '/');
    // $tail quedó en orden raíz→hoja (cada array_unshift reubica el
    // segmento actual al frente, así el último es el más cercano al
    // existente).
    foreach ($tail as $seg) {
        $resolved .= '/' . $seg;
    }
    // Normalizar segmentos '.' y '..' para que las comparaciones de
    // contención no sean eludibles con rutas relativas.
    $isUnc = str_starts_with($resolved, '//');
    $drive = '';
    if (preg_match('/^[A-Za-z]:/', $resolved) === 1) {
        $drive = substr($resolved, 0, 2);
        $resolved = substr($resolved, 2);
    } elseif ($isUnc) {
        $drive = '//';
        $resolved = substr($resolved, 2);
    }
    $out = [];
    foreach (explode('/', $resolved) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($out);
            continue;
        }
        $out[] = $seg;
    }
    $normalized = $drive . '/' . implode('/', $out);
    return $normalized === '/' ? '/' : rtrim($normalized, '/');
}

function path_is_within(string $child, string $parent): bool
{
    $c = resolve_absolute_path($child);
    $p = rtrim(resolve_absolute_path($parent), '/');
    if (PHP_OS_FAMILY === 'Windows') {
        $c = strtolower($c);
        $p = strtolower($p);
    }
    return $c === $p || str_starts_with($c, $p . '/');
}

// Devuelve el toplevel del worktree git que contiene $path, o null.
// Se usa para impedir que keyDir/material sensible quede dentro de
// cualquier checkout versionado (riesgo de commit accidental).
function git_toplevel_for(string $path): ?string
{
    $probe = resolve_absolute_path($path);
    // El path puede no existir; git -C necesita un directorio existente.
    while (!is_dir($probe) && $probe !== '' && $probe !== '/' && !preg_match('/^[A-Za-z]:\/?$/', $probe)) {
        $parent = dirname($probe);
        if ($parent === $probe) {
            return null;
        }
        $probe = $parent;
    }
    if (!is_dir($probe)) {
        return null;
    }
    $result = run_command(['git', '-C', $probe, 'rev-parse', '--show-toplevel'], null, 15);
    if ($result['exit'] !== 0) {
        return null;
    }
    $top = trim($result['stdout']);
    return $top !== '' ? str_replace('\\', '/', $top) : null;
}

// Verifica la custodia del directorio de claves:
//  - keyDir resuelto fuera de workDir (en ambos sentidos);
//  - keyDir fuera de los roots prohibidos explícitos (p.ej. raíz del repo);
//  - keyDir fuera de cualquier worktree git detectado (salvo git no
//    disponible, caso en que se registra la limitación).
// Devuelve evidencia de los chequeos para el manifiesto.
function assert_key_dir_isolated(string $keyDir, string $workDir, array $forbiddenRoots = []): array
{
    $keyResolved = resolve_absolute_path($keyDir);
    $workResolved = resolve_absolute_path($workDir);
    $checks = ['key_dir_resolved' => $keyResolved, 'work_dir_resolved' => $workResolved];

    if (path_is_within($keyDir, $workDir) || path_is_within($workDir, $keyDir)) {
        throw new RuntimeException('keyDir y workDir deben ser disjuntos: ' . $keyResolved . ' vs ' . $workResolved);
    }
    $checks['disjoint_from_workdir'] = true;

    foreach ($forbiddenRoots as $root) {
        if (path_is_within($keyDir, $root)) {
            throw new RuntimeException('keyDir está dentro de una raíz prohibida (' . resolve_absolute_path($root) . '): ' . $keyResolved);
        }
    }
    $checks['outside_forbidden_roots'] = array_map('resolve_absolute_path', $forbiddenRoots);

    $top = git_toplevel_for($keyDir);
    if ($top !== null) {
        throw new RuntimeException('keyDir está dentro de un worktree git (' . $top . '): ' . $keyResolved . ' — las claves no deben quedar en un checkout versionado');
    }
    $gitProbe = run_command(['git', '--version'], null, 10);
    $checks['git_worktree_check'] = $gitProbe['exit'] === 0
        ? 'pass (ningún worktree contiene keyDir)'
        : 'skipped: git no disponible; sólo se verificaron raíces explícitas';

    return $checks;
}

// Falla si alguno de los paths ya existe: los runs, claves y respaldos no
// se sobrescriben; cada ejecución usa un runId nuevo.
function assert_outputs_fresh(array $paths): void
{
    foreach ($paths as $p) {
        if (file_exists($p)) {
            throw new RuntimeException('Salida ya existente (no se sobrescribe): ' . $p);
        }
    }
}

// --- ACL / permisos ------------------------------------------------------------

function acl_restrict_path(string $path, bool $write, bool $isDir = false): array
{
    if (PHP_OS_FAMILY !== 'Windows') {
        $mode = $isDir ? ($write ? 0700 : 0500) : ($write ? 0600 : 0400);
        $ok = @chmod($path, $mode);
        return ['attempted' => true, 'mechanism' => 'chmod', 'exit' => $ok ? 0 : 1, 'mode' => sprintf('%04o', $mode)];
    }
    $whoami = trim((string)shell_exec('whoami 2>NUL'));
    if ($whoami === '') {
        return ['attempted' => false, 'mechanism' => 'icacls', 'exit' => null, 'warning' => 'whoami no disponible'];
    }
    // Escritura: (R,W,DE) — DE es necesario para borrar los intermedios en
    // claro dentro de directorios privados (unlink/rmdir fallan sin él en
    // Windows). Lectura: (R). En directorios se propaga a hijos (OI)(CI).
    $grant = $isDir
        ? ($write ? '(OI)(CI)(R,W,DE)' : '(OI)(CI)(R)')
        : ($write ? '(R,W,DE)' : '(R)');
    $cmd = 'icacls ' . escapeshellarg($path) . ' /inheritance:r /grant:r ' . escapeshellarg($whoami . ':' . $grant) . ' 2>&1';
    exec($cmd, $out, $code);
    return ['attempted' => true, 'mechanism' => 'icacls-current-user', 'exit' => $code, 'grant' => $grant];
}

function acl_restrict_file_best_effort(string $path, bool $write = false): array
{
    return acl_restrict_path($path, $write, false);
}

// Custodia obligatoria: si no se puede restringir, se aborta la operación.
function acl_restrict_or_fail(string $path, bool $write, bool $isDir = false): array
{
    $acl = acl_restrict_path($path, $write, $isDir);
    if (($acl['attempted'] ?? false) !== true || ($acl['exit'] ?? 1) !== 0) {
        throw new RuntimeException('No se pudo verificar la custodia restringida de ' . $path . ': ' . json_encode($acl));
    }
    return $acl;
}

// --- Borrado de intermedios -----------------------------------------------------

function delete_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function delete_own_temp_file(string $path): void
{
    if (is_file($path)) {
        unlink($path);
    }
}

// --- Comandos externos -----------------------------------------------------------

function run_command(array $command, ?string $cwd = null, int $timeoutSeconds = 600, array $extraEnv = []): array
{
    $parts = array_map(static fn($part) => escapeshellarg((string)$part), $command);
    $cmdline = implode(' ', $parts);
    $started = microtime(true);
    $envVars = getenv();
    if (!is_array($envVars)) {
        $envVars = [];
    }
    foreach ($extraEnv as $k => $v) {
        $envVars[$k] = (string)$v;
    }
    $process = proc_open($cmdline, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $cwd, $envVars);
    if (!is_resource($process)) {
        throw new RuntimeException('No se pudo iniciar comando: ' . $cmdline);
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + $timeoutSeconds;
    $status = ['running' => true, 'exitcode' => -1];
    while ($status['running']) {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if ($status['running'] && microtime(true) > $deadline) {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            throw new RuntimeException('Timeout ejecutando comando: ' . $cmdline);
        }
        if ($status['running']) {
            usleep(50000);
        }
    }
    for ($i = 0; $i < 4; $i++) {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        usleep(10000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closeExit = proc_close($process);
    $exit = isset($status['exitcode']) && is_int($status['exitcode']) && $status['exitcode'] !== -1
        ? $status['exitcode']
        : $closeExit;
    return [
        'command' => $cmdline,
        'exit' => $exit,
        'stdout' => trim((string)$stdout),
        'stderr' => trim((string)$stderr),
        'duration_ms' => (int)round((microtime(true) - $started) * 1000),
    ];
}

function require_command_success(array $result, string $label, array $secrets = []): array
{
    $copy = $result;
    $copy['stdout'] = sanitize_text($copy['stdout'], $secrets);
    $copy['stderr'] = sanitize_text($copy['stderr'], $secrets);
    if ($result['exit'] !== 0) {
        throw new RuntimeException($label . ' falló con exit ' . $result['exit'] . ': ' . $copy['stderr'] . ' ' . $copy['stdout']);
    }
    return $copy;
}

function sha256_file(string $path): string
{
    $hash = hash_file('sha256', $path);
    if (!is_string($hash)) {
        throw new RuntimeException('No se pudo calcular SHA256: ' . $path);
    }
    return $hash;
}

// --- PostgreSQL ---------------------------------------------------------------------

function parse_database_url(string $url): array
{
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host']) || empty($p['path'])) {
        throw new RuntimeException('URL de base de datos no parseable');
    }
    $scheme = strtolower($p['scheme'] ?? '');
    if (!in_array($scheme, ['postgres', 'postgresql'], true)) {
        throw new RuntimeException('esquema de URL no soportado: ' . $scheme);
    }
    $query = [];
    if (!empty($p['query'])) {
        parse_str($p['query'], $query);
    }
    return [
        'host' => $p['host'],
        'port' => (int)($p['port'] ?? 5432),
        'database' => ltrim((string)$p['path'], '/'),
        'user' => isset($p['user']) ? urldecode((string)$p['user']) : '',
        'password' => isset($p['pass']) ? urldecode((string)$p['pass']) : '',
        'query' => $query,
    ];
}

function pg_conninfo(array $db, bool $includeSsl = true): string
{
    $parts = [
        'host=' . $db['host'],
        'port=' . $db['port'],
        'dbname=' . $db['database'],
        'user=' . $db['user'],
        'connect_timeout=15',
    ];
    $query = $db['query'] ?? [];
    if ($includeSsl && !isset($query['sslmode'])) {
        $parts[] = 'sslmode=require';
    }
    foreach ($query as $k => $v) {
        if (in_array(strtolower((string)$k), ['sslmode', 'password', 'pass'], true)) {
            continue;
        }
        $parts[] = $k . '=' . $v;
    }
    if (isset($query['sslmode'])) {
        $parts[] = 'sslmode=' . $query['sslmode'];
    }
    return implode(' ', $parts);
}

function pdo_pgsql_dsn(array $db): string
{
    $dsn = 'pgsql:host=' . $db['host'] . ';port=' . $db['port'] . ';dbname=' . $db['database'];
    foreach (($db['query'] ?? []) as $k => $v) {
        if (in_array(strtolower((string)$k), ['password', 'pass'], true)) {
            continue;
        }
        $dsn .= ';' . $k . '=' . $v;
    }
    if (!isset($db['query']['sslmode'])) {
        $dsn .= ';sslmode=require';
    }
    return $dsn;
}

function pdo_connect_readonly(string $dsn, string $user, string $password): PDO
{
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 15,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET statement_timeout = '120s'");
    $pdo->exec("SET lock_timeout = '10s'");
    $pdo->exec('SET default_transaction_read_only = on');
    $pdo->exec('START TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
    return $pdo;
}

// --- Representación determinista de filas -----------------------------------------

function canonicalize(mixed $value): mixed
{
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = canonicalize($v);
        }
        if (!array_is_list($out)) {
            ksort($out);
        }
        return $out;
    }
    return $value;
}

function canonical_json(mixed $value): string
{
    $json = json_encode(canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        throw new RuntimeException('No se pudo canonizar a JSON');
    }
    return $json;
}

function quote_ident(string $ident): string
{
    return '"' . str_replace('"', '""', $ident) . '"';
}

// Fingerprint determinista por tabla: conteo + SHA256 del JSON canónico de
// todas las filas (orden canónico, sin depender del orden físico). Sólo se
// conserva el hash — nunca el contenido en claro — por lo que sirve como
// evidencia saneada dentro del workDir. Debe capturarse dentro de una
// transacción READ ONLY (pdo_connect_readonly) para que sea una instantánea.
function capture_table_fingerprints(PDO $pdo): array
{
    $tables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename")
        ->fetchAll(PDO::FETCH_COLUMN);
    $fingerprints = [];
    foreach ($tables as $table) {
        $stmt = $pdo->query('SELECT row_to_json(t) AS row FROM ' . quote_ident((string)$table) . ' t');
        // Cada fila se canoniza una vez; se ordenan las representaciones y
        // el hash es el de "[" . implode(',', sorted) . "]", idéntico a
        // hash(canonical_json($rows_ordenadas)).
        $rowJsons = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $decoded = json_decode((string)$json, true);
            if (!is_array($decoded)) {
                throw new RuntimeException('row_to_json inválido en tabla ' . $table);
            }
            $rowJsons[] = canonical_json($decoded);
        }
        sort($rowJsons, SORT_STRING);
        $fingerprints[(string)$table] = [
            'row_count' => count($rowJsons),
            'rows_sha256' => hash('sha256', '[' . implode(',', $rowJsons) . ']'),
        ];
    }
    return $fingerprints;
}

// Valida que una captura de fingerprints esté completa: cada tabla pública
// presente, row_count entero >= 0 y sha256 de 64 hex. Devuelve lista de
// problemas (vacía = completa).
function validate_fingerprints(array $fingerprints, int $expectedTableCount): array
{
    $problems = [];
    if ($fingerprints === []) {
        return ['captura de fingerprints vacía'];
    }
    if (count($fingerprints) !== $expectedTableCount) {
        $problems[] = 'tablas capturadas=' . count($fingerprints) . ' vs esperadas=' . $expectedTableCount;
    }
    foreach ($fingerprints as $table => $fp) {
        if (!is_array($fp) || !isset($fp['row_count'], $fp['rows_sha256'])) {
            $problems[] = "{$table}: estructura de fingerprint incompleta";
            continue;
        }
        if (!is_int($fp['row_count']) || $fp['row_count'] < 0) {
            $problems[] = "{$table}: row_count inválido";
        }
        if (!is_string($fp['rows_sha256']) || !preg_match('/^[0-9a-f]{64}$/', $fp['rows_sha256'])) {
            $problems[] = "{$table}: rows_sha256 inválido";
        }
    }
    return $problems;
}

// --- Diff de líneas para evidencia de esquema --------------------------------------

// Diff simple LCS por líneas, con tope de entradas. Devuelve entradas
// ['type' => 'same|added|removed', 'line' => ...].
function line_diff(array $a, array $b, int $cap = 400): array
{
    $n = count($a);
    $m = count($b);
    // LCS sobre líneas; los volcados de esquema son pequeños (~300 líneas).
    $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $dp[$i][$j] = $a[$i] === $b[$j]
                ? $dp[$i + 1][$j + 1] + 1
                : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
        }
    }
    $out = [];
    $i = 0;
    $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) {
            $out[] = ['type' => 'same', 'line' => $a[$i]];
            $i++;
            $j++;
        } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
            $out[] = ['type' => 'removed', 'line' => $a[$i]];
            $i++;
        } else {
            $out[] = ['type' => 'added', 'line' => $b[$j]];
            $j++;
        }
        if (count($out) >= $cap) {
            break;
        }
    }
    while ($i < $n && count($out) < $cap) {
        $out[] = ['type' => 'removed', 'line' => $a[$i]];
        $i++;
    }
    while ($j < $m && count($out) < $cap) {
        $out[] = ['type' => 'added', 'line' => $b[$j]];
        $j++;
    }
    return $out;
}

function raw_schema_differences(string $sourceSql, string $restoredSql, int $cap = 400): array
{
    $norm = static fn(string $s): array => array_values(array_filter(
        explode("\n", str_replace("\r\n", "\n", $s)),
        static fn($l) => trim($l) !== ''
    ));
    $diff = line_diff($norm($sourceSql), $norm($restoredSql), $cap);
    $changes = array_values(array_filter($diff, static fn($e) => $e['type'] !== 'same'));
    return [
        'identical' => $changes === [],
        'changed_lines' => count($changes),
        'capped' => count($diff) >= $cap,
        'diff' => $changes,
    ];
}

// --- Cifrado AES-256-GCM (formato del ensayo autorizado) ------------------------------

// Base64 estricto con longitud exacta: rechaza caracteres inválidos,
// padding incorrecto y cualquier codificación no canónica.
function b64_decode_exact(string $b64, int $expectedBytes, string $field): string
{
    if ($b64 === '' || !preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $b64)) {
        throw new RuntimeException("Campo {$field}: base64 inválido");
    }
    if (strlen($b64) % 4 !== 0) {
        throw new RuntimeException("Campo {$field}: base64 con longitud no múltiplo de 4");
    }
    $raw = base64_decode($b64, true);
    if ($raw === false || base64_encode($raw) !== $b64) {
        throw new RuntimeException("Campo {$field}: base64 no canónico");
    }
    if (strlen($raw) !== $expectedBytes) {
        throw new RuntimeException("Campo {$field}: longitud inesperada (" . strlen($raw) . " bytes, se esperaban {$expectedBytes})");
    }
    return $raw;
}

function sha256_hex_format(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
}

// Cifra bytes en el sobre del formato del ensayo. Nunca sobrescribe:
// outputPath y keyPath deben no existir. La clave de 32 bytes se escribe de
// forma exclusiva y con ACL obligatoria; si la custodia falla se aborta.
function encrypt_bytes_to_envelope(string $plain, string $outputPath, string $keyPath, string $aad, ?string $plaintextSha256 = null): array
{
    assert_outputs_fresh([$outputPath, $keyPath]);
    $key = random_bytes(32);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if ($cipher === false) {
        throw new RuntimeException('Falló openssl_encrypt aes-256-gcm');
    }
    write_file_all($keyPath, $key, true);
    unset($key);
    $acl = acl_restrict_or_fail($keyPath, true);
    $sha = $plaintextSha256 ?? hash('sha256', $plain);
    if (!sha256_hex_format($sha)) {
        throw new RuntimeException('plaintext_sha256 del manifiesto no es sha256 hex');
    }
    $envelope = [
        'format' => ENVELOPE_FORMAT,
        'algorithm' => ENVELOPE_ALGORITHM,
        'key_custody' => 'raw 32-byte key stored outside evidence directory; value never recorded in evidence',
        'iv_base64' => base64_encode($iv),
        'tag_base64' => base64_encode($tag),
        'aad_sha256' => hash('sha256', $aad),
        'plaintext_sha256' => $sha,
        'ciphertext_base64' => base64_encode($cipher),
    ];
    unset($iv, $tag);
    write_json($outputPath, $envelope);
    unset($cipher);
    return [
        'path' => $outputPath,
        'sha256' => sha256_file($outputPath),
        'key_path' => $keyPath,
        'key_acl' => $acl,
        'plaintext_sha256' => $sha,
        'plaintext_bytes' => strlen($plain),
    ];
}

// Descifra un sobre validando TODO antes de tocar openssl_decrypt:
// formato, algoritmo, AAD, base64 canónico de iv(12B)/tag(16B)/ciphertext,
// clave de exactamente 32 bytes y formato de los hashes.
function decrypt_envelope_to_bytes(string $envelopePath, string $keyPath, string $aad): string
{
    $envelope = read_json($envelopePath);
    if (($envelope['format'] ?? '') !== ENVELOPE_FORMAT) {
        throw new RuntimeException('Formato de sobre no reconocido: ' . basename($envelopePath));
    }
    if (($envelope['algorithm'] ?? '') !== ENVELOPE_ALGORITHM) {
        throw new RuntimeException('Algoritmo de sobre no reconocido (se exige ' . ENVELOPE_ALGORITHM . '): ' . basename($envelopePath));
    }
    if (($envelope['aad_sha256'] ?? '') !== hash('sha256', $aad)) {
        throw new RuntimeException('AAD del sobre cifrado no corresponde al identificador de recuperación esperado');
    }
    if (!sha256_hex_format($envelope['plaintext_sha256'] ?? null)) {
        throw new RuntimeException('plaintext_sha256 del sobre no tiene formato sha256');
    }
    foreach (['iv_base64', 'tag_base64', 'ciphertext_base64'] as $f) {
        if (!is_string($envelope[$f] ?? null)) {
            throw new RuntimeException("Sobre sin campo {$f}: " . basename($envelopePath));
        }
    }
    $iv = b64_decode_exact($envelope['iv_base64'], 12, 'iv_base64');
    $tag = b64_decode_exact($envelope['tag_base64'], 16, 'tag_base64');
    $cipher = base64_decode($envelope['ciphertext_base64'], true);
    if ($cipher === false || $cipher === '' || base64_encode($cipher) !== $envelope['ciphertext_base64']) {
        throw new RuntimeException('ciphertext_base64 inválido o no canónico');
    }
    $key = file_get_contents($keyPath);
    if ($key === false) {
        throw new RuntimeException('No se pudo leer la clave de backup: ' . basename($keyPath));
    }
    if (strlen($key) !== 32) {
        throw new RuntimeException('La clave de backup no tiene exactamente 32 bytes');
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    unset($key, $cipher, $iv, $tag);
    if ($plain === false) {
        throw new RuntimeException('La copia cifrada no descifró (GCM: tag inválido, IV/ciphertext alterado o clave incorrecta)');
    }
    if (!hash_equals($envelope['plaintext_sha256'], hash('sha256', $plain))) {
        throw new RuntimeException('La copia cifrada descifró pero no coincide con el hash registrado');
    }
    return $plain;
}

// --- Claves de objeto R2 ---------------------------------------------------------
// Las claves se conservan íntegras en el respaldo del bucket completo, pero para
// escribirlas en almacenamiento local deben ser rutas de archivo seguras:
// sin traversal, sin separadores Windows, sin segmentos vacíos ni placeholders
// de directorio. Si una clave real no cumple esto, el respaldo falla en vez de
// omitirla silenciosamente.
function validate_bucket_object_key(string $key): void
{
    if ($key === '' || str_contains($key, "\0") || str_contains($key, "\r") || str_contains($key, "\n") || str_contains($key, '\\')) {
        throw new RuntimeException('Clave de objeto no válida para respaldo/restauración local');
    }
    if (str_starts_with($key, '/') || str_ends_with($key, '/')) {
        throw new RuntimeException('Clave de objeto debe ser una ruta de archivo (sin "/" inicial/final)');
    }
    foreach (explode('/', $key) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            throw new RuntimeException('Clave de objeto con segmento vacío o traversal: ' . $key);
        }
    }
}

function bucket_archive_path(string $key): string
{
    validate_bucket_object_key($key);
    return 'objects/' . $key;
}

function bucket_preserved_relative_path(string $runId, string $key): string
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
        throw new RuntimeException('runId con formato inválido para ruta de preservación');
    }
    validate_bucket_object_key($key);
    return 'bucket-full/' . $runId . '/' . $key;
}

// --- R2 / S3 (sólo operaciones necesarias por fase) ---------------------------------

function make_s3_client(array $env): S3Client
{
    return new S3Client([
        'version' => 'latest',
        'region' => 'auto',
        'endpoint' => $env['R2_ENDPOINT'],
        'use_path_style_endpoint' => true,
        'credentials' => new Credentials($env['R2_ACCESS_KEY_ID'], $env['R2_SECRET_ACCESS_KEY']),
        'retries' => 3,
        'http' => [
            'connect_timeout' => 10,
            'timeout' => 120,
        ],
    ]);
}

function object_exists(S3Client $client, string $bucket, string $key): bool
{
    try {
        $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
        return true;
    } catch (AwsException $e) {
        $code = $e->getAwsErrorCode() ?: '';
        if ($e->getStatusCode() === 404 || in_array($code, ['NoSuchKey', 'NotFound', '404'], true)) {
            return false;
        }
        throw $e;
    }
}

function metadata_lower(array $metadata): array
{
    $out = [];
    foreach ($metadata as $k => $v) {
        $out[strtolower((string)$k)] = (string)$v;
    }
    ksort($out);
    return $out;
}

function head_object_array(S3Client $client, string $bucket, string $key): array
{
    $head = $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
    return [
        'content_length' => (int)($head['ContentLength'] ?? 0),
        'content_type' => (string)($head['ContentType'] ?? ''),
        'cache_control' => (string)($head['CacheControl'] ?? ''),
        'metadata' => metadata_lower((array)($head['Metadata'] ?? [])),
        'etag_present' => isset($head['ETag']),
    ];
}

function download_s3_object(S3Client $client, string $bucket, string $key, string $dest): void
{
    $result = $client->getObject(['Bucket' => $bucket, 'Key' => $key]);
    write_file_all($dest, (string)$result['Body']);
}

function upload_s3_object(S3Client $client, string $bucket, string $key, string $path, array $metadata, string $contentType = 'image/webp', string $cacheControl = 'no-cache'): void
{
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        throw new RuntimeException('No se pudo abrir para subir: ' . $path);
    }
    try {
        $client->putObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'Body' => $fh,
            'ContentType' => $contentType,
            'CacheControl' => $cacheControl,
            'Metadata' => $metadata,
        ]);
    } finally {
        fclose($fh);
    }
}

function compare_expected_metadata(string $expectedContentType, string $expectedCacheControl, array $expectedUserMeta, array $actualHead): array
{
    $differences = [];
    if (($actualHead['content_type'] ?? '') !== $expectedContentType) {
        $differences[] = 'content_type';
    }
    if (($actualHead['cache_control'] ?? '') !== $expectedCacheControl) {
        $differences[] = 'cache_control';
    }
    $actualMeta = metadata_lower((array)($actualHead['metadata'] ?? []));
    $expectedMeta = metadata_lower($expectedUserMeta);
    foreach ($expectedMeta as $k => $v) {
        if (!array_key_exists($k, $actualMeta) || $actualMeta[$k] !== $v) {
            $differences[] = 'metadata.' . $k;
        }
    }
    foreach ($actualMeta as $k => $v) {
        if (!array_key_exists($k, $expectedMeta)) {
            $differences[] = 'metadata-unexpected.' . $k;
        }
    }
    return $differences;
}

// --- Registro de destinos de restauración autorizados -------------------------------

// Carga y valida el registro JSON de destinos autorizados. Estructura:
// {
//   "registry_version": 1,
//   "authorized_by": "<quién autoriza>",
//   "authorized_at_utc": "<ISO>",
//   "targets": [
//     {"id":"local-private-01","type":"local","root":"<dir>",
//      "authorized":true,"isolation_basis":"<justificación>"},
//     {"id":"r2-aislado-01","type":"s3","bucket":"<bucket>",
//      "endpoint_host":"<host exacto>","env_file":"<ruta env>",
//      "authorized":true,"isolation_basis":"<justificación>"}
//   ]
// }
// Devuelve ['authorized_by','authorized_at_utc','targets'=>[sólo autorizados]].
function load_restore_targets_registry(string $registryPath): array
{
    if (!is_file($registryPath)) {
        throw new RuntimeException('Registro de destinos de restauración no encontrado: ' . $registryPath);
    }
    $reg = read_json($registryPath);
    if (($reg['registry_version'] ?? 0) !== 1 || !is_array($reg['targets'] ?? null)) {
        throw new RuntimeException('Registro de destinos inválido (registry_version/targets)');
    }
    foreach (['authorized_by', 'authorized_at_utc'] as $f) {
        if (!is_string($reg[$f] ?? null) || trim($reg[$f]) === '') {
            throw new RuntimeException("Registro de destinos sin {$f}: la autorización debe ser explícita");
        }
    }
    $ts = strtotime((string)$reg['authorized_at_utc']);
    if ($ts === false || $ts > time() + 300) {
        throw new RuntimeException('authorized_at_utc del registro no es una fecha válida');
    }
    $authorized = [];
    foreach ($reg['targets'] as $t) {
        if (!is_array($t)) {
            continue;
        }
        if (($t['authorized'] ?? false) !== true) {
            continue;
        }
        foreach (['id', 'type', 'isolation_basis'] as $f) {
            if (!is_string($t[$f] ?? null) || trim($t[$f]) === '') {
                throw new RuntimeException("Destino autorizado sin campo {$f}: " . json_encode($t));
            }
        }
        if (!in_array($t['type'], ['local', 's3'], true)) {
            throw new RuntimeException('Tipo de destino no soportado: ' . $t['type']);
        }
        $authorized[] = $t;
    }
    // Destinos DB autorizados: autorización explícita de host/puerto/base/rol.
    // No basta con excluir producción: cada destino DB de restauración debe
    // estar nominalmente autorizado con su base de aislamiento.
    $databaseTargets = [];
    foreach (($reg['database_targets'] ?? []) as $t) {
        if (!is_array($t)) {
            continue;
        }
        if (($t['authorized'] ?? false) !== true) {
            continue;
        }
        foreach (['id', 'host', 'database', 'role', 'isolation_basis'] as $f) {
            if (!is_string($t[$f] ?? null) || trim($t[$f]) === '') {
                throw new RuntimeException("Destino DB autorizado sin campo {$f}: " . json_encode($t));
            }
        }
        if (isset($t['port']) && !is_numeric($t['port'])) {
            throw new RuntimeException('Puerto de destino DB no numérico en: ' . json_encode($t));
        }
        $databaseTargets[] = $t;
    }
    return [
        'authorized_by' => $reg['authorized_by'],
        'authorized_at_utc' => $reg['authorized_at_utc'],
        'targets' => $authorized,
        'database_targets' => $databaseTargets,
    ];
}

// Selecciona el destino autorizado: --target <id> explícito o el único
// disponible. Nunca hay valores por defecto implícitos.
function select_restore_target(array $registry, ?string $wantedId): array
{
    $authorized = $registry['targets'] ?? [];
    if ($wantedId !== null && $wantedId !== '') {
        foreach ($authorized as $t) {
            if (($t['id'] ?? '') === $wantedId) {
                return $t;
            }
        }
        throw new RuntimeException('Destino ' . $wantedId . ' no está en el registro de autorizados');
    }
    if (count($authorized) === 1) {
        return $authorized[0];
    }
    if ($authorized === []) {
        throw new RuntimeException('El registro no tiene ningún destino autorizado');
    }
    throw new RuntimeException('Múltiples destinos autorizados; indique --target <id> ('
        . implode(', ', array_map(static fn($t) => $t['id'], $authorized)) . ')');
}

// Selecciona la autorización DB que corresponde EXACTAMENTE a
// host/puerto/base/rol de RESTORE_DATABASE_URL. Sin coincidencia nominal
// no hay restauración: la autorización DB es explícita, no una lista de
// exclusiones. Se ejecuta ANTES de conectar o escribir nada.
function select_restore_db_target(array $registry, array $db): array
{
    $authorized = $registry['database_targets'] ?? [];
    if ($authorized === []) {
        throw new RuntimeException('El registro de destinos no autoriza ningún destino DB (database_targets vacío o ausente)');
    }
    $host = strtolower((string)($db['host'] ?? ''));
    $port = (int)($db['port'] ?? 5432);
    $name = (string)($db['database'] ?? '');
    $role = (string)($db['user'] ?? '');
    foreach ($authorized as $t) {
        if (strcasecmp((string)$t['host'], $host) === 0
            && (int)($t['port'] ?? 5432) === $port
            && (string)$t['database'] === $name
            && (string)$t['role'] === $role) {
            return $t;
        }
    }
    throw new RuntimeException(
        "RESTORE_DATABASE_URL (host={$host} puerto={$port} base={$name} rol={$role}) no coincide con "
        . 'ningún destino DB autorizado del registro; se exige autorización explícita de host/puerto/base/rol'
    );
}
