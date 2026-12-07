<?php

declare(strict_types=1);

// Inventario de sólo lectura sobre la base de producción (Neon neondb).
// Alcance autorizado: identidad, catálogo, referencias de archivos, tamaño y
// conexiones. Sesión READ ONLY + TLS + timeouts. Nunca imprime secretos.
//
// Uso: php db-readonly-inventory.php <envFile> <outJson>
//   envFile: archivo con PRODUCTION_DATABASE_URL=postgres(ql)://...

if ($argc !== 3) {
    fwrite(STDERR, "Uso: db-readonly-inventory.php <envFile> <outJson>\n");
    exit(2);
}

[$script, $envFile, $outJson] = $argv;

function fail_out(string $msg): never
{
    fwrite(STDERR, "ERROR: {$msg}\n");
    exit(1);
}

// --- Leer sólo PRODUCTION_DATABASE_URL del env ---------------------------------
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

$url = $env['PRODUCTION_DATABASE_URL'] ?? '';
if ($url === '') {
    fail_out('PRODUCTION_DATABASE_URL ausente o vacía en ' . $envFile);
}

$parts = parse_url($url);
if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
    fail_out('PRODUCTION_DATABASE_URL no tiene formato postgres(ql):// parseable');
}
$scheme = strtolower($parts['scheme'] ?? '');
if (!in_array($scheme, ['postgres', 'postgresql'], true)) {
    fail_out('esquema de URL no soportado: ' . $scheme);
}

$host = $parts['host'];
$port = (int)($parts['port'] ?? 5432);
$db   = ltrim((string)$parts['path'], '/');
$user = (string)($parts['user'] ?? '');
$pass = (string)($parts['pass'] ?? '');
if ($db === '' || $user === '') {
    fail_out('URL sin base o usuario');
}

// Parámetros de query -> DSN (sslmode, etc.). Nunca incluir password en DSN.
$queryParams = [];
if (!empty($parts['query'])) {
    parse_str($parts['query'], $queryParams);
}
$dsn = 'pgsql:host=' . $host . ';port=' . $port . ';dbname=' . $db;
foreach ($queryParams as $k => $v) {
    if (in_array(strtolower((string)$k), ['password', 'pass'], true)) {
        continue;
    }
    $dsn .= ';' . $k . '=' . $v;
}
if (!isset($queryParams['sslmode'])) {
    $dsn .= ';sslmode=require';
}

$started = microtime(true);
try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 15,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fail_out('conexión falló: ' . $e->getMessage());
}

// Timeouts + sesión read-only antes de cualquier consulta.
foreach ([
    "SET statement_timeout = '60s'",
    "SET lock_timeout = '5s'",
    "SET default_transaction_read_only = on",
    'START TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY',
] as $stmt) {
    try {
        $pdo->exec($stmt);
    } catch (Throwable $e) {
        fail_out('no se pudo fijar sesión read-only (' . $stmt . '): ' . $e->getMessage());
    }
}

$out = [
    'generated_at_utc' => gmdate('Y-m-d\TH:i:s.v\Z'),
    'env_file' => basename($envFile),
    'connection_host' => $host, // hostname de conexión (no imprime credenciales)
    'connection_port' => $port,
    'dsn_sslmode_param' => $queryParams['sslmode'] ?? 'require(default)',
];

$q = static function (string $sql, array $params = []) use ($pdo): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};
$scalar = static function (string $sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};

// 1) Identidad y TLS ----------------------------------------------------------------
try {
    $out['identity'] = $q(
        "SELECT current_database() AS database, current_user AS usr,
                version() AS version, current_setting('server_version') AS server_version_setting,
                host(inet_server_addr()) AS proxy_host, inet_server_addr()::text AS inet_server_addr,
                inet_server_port() AS port, pg_is_in_recovery() AS in_recovery, now() AS db_now"
    )[0] ?? null;
} catch (Throwable $e) {
    fail_out('consulta identidad falló: ' . $e->getMessage());
}
try {
    $out['tls'] = $q(
        'SELECT ssl, version AS tls_version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid()'
    )[0] ?? ['ssl' => null, 'note' => 'sin fila en pg_stat_ssl'];
} catch (Throwable $e) {
    $out['tls'] = ['error' => $e->getMessage()];
}

// 2) Catálogo ------------------------------------------------------------------------
try {
    $out['catalog'] = [
        'migrations_count' => (int)$scalar('SELECT count(*) FROM migrations'),
        'migrations_by_batch' => $q('SELECT batch, count(*) AS n FROM migrations GROUP BY batch ORDER BY batch'),
        'public_tables_count' => (int)$scalar("SELECT count(*) FROM pg_tables WHERE schemaname='public'"),
        'pending_file_deletions_exists' => (int)$scalar(
            "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename='pending_file_deletions'"
        ),
    ];
} catch (Throwable $e) {
    fail_out('consulta catálogo falló: ' . $e->getMessage());
}

// 3) Referencias de archivos (sólo agregados, sin volcar rutas completas) ----------------
$fileTables = ['pallet_photos', 'pallet_base_photos', 'order_ticket_photos'];
$out['file_references'] = [];
foreach ($fileTables as $table) {
    $exists = (int)$scalar(
        "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename=" . $pdo->quote($table)
    );
    if (!$exists) {
        $out['file_references'][$table] = ['exists' => false];
        continue;
    }
    $stats = $q(
        "SELECT count(*) AS rows,
                count(*) FILTER (WHERE path IS NULL OR btrim(path) = '') AS empty_paths,
                count(DISTINCT split_part(path, '/', 1)) AS distinct_first_segment
           FROM " . $table
    )[0];
    $prefixes = $q(
        "SELECT split_part(path, '/', 1) AS seg1,
                CASE WHEN split_part(path, '/', 2) ~ '^[0-9]+$' THEN split_part(path, '/', 2) ELSE '<no-num>' END AS seg2,
                count(*) AS rows
           FROM " . $table . "
          GROUP BY 1, 2 ORDER BY 3 DESC LIMIT 50"
    );
    $out['file_references'][$table] = [
        'exists' => true,
        'rows' => (int)$stats['rows'],
        'empty_paths' => (int)$stats['empty_paths'],
        'distinct_first_segment' => (int)$stats['distinct_first_segment'],
        'prefix_histogram_top50' => $prefixes,
    ];
}

// 4) Cola ------------------------------------------------------------------------------
$out['queue'] = [];
foreach (['jobs', 'failed_jobs'] as $t) {
    $exists = (int)$scalar(
        "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename=" . $pdo->quote($t)
    );
    if ($exists) {
        $out['queue'][$t] = (int)$scalar("SELECT count(*) FROM {$t}");
    } else {
        $out['queue'][$t] = 'tabla ausente';
    }
}

// 5) Tamaño ----------------------------------------------------------------------------
try {
    $out['size'] = [
        'database_size' => $q('SELECT pg_size_pretty(pg_database_size(current_database())) AS pretty, pg_database_size(current_database()) AS bytes')[0],
        'top_tables' => $q(
            "SELECT relname AS table, n_live_tup AS approx_rows,
                    pg_size_pretty(pg_total_relation_size(relid)) AS total_size_pretty,
                    pg_total_relation_size(relid) AS total_bytes
               FROM pg_stat_user_tables
              ORDER BY pg_total_relation_size(relid) DESC LIMIT 12"
        ),
    ];
} catch (Throwable $e) {
    $out['size'] = ['error' => $e->getMessage()];
}

// 6) Conexiones/escritores actuales -----------------------------------------------------
try {
    $out['connections'] = [
        'total_to_db' => (int)$scalar(
            'SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()'
        ),
        'by_app_state' => $q(
            "SELECT coalesce(nullif(application_name,''),'(sin nombre)') AS application_name,
                    coalesce(state,'(sin estado)') AS state, count(*) AS n
               FROM pg_stat_activity
              WHERE datname = current_database() AND pid <> pg_backend_pid()
              GROUP BY 1, 2 ORDER BY 3 DESC"
        ),
        'non_idle_count' => (int)$scalar(
            "SELECT count(*) FROM pg_stat_activity
              WHERE datname = current_database() AND pid <> pg_backend_pid()
                AND state IS DISTINCT FROM 'idle'"
        ),
    ];
} catch (Throwable $e) {
    $out['connections'] = ['error' => $e->getMessage()];
}

// 7) Prueba de read-only -----------------------------------------------------------------
$out['read_only_proof'] = [
    'transaction_read_only' => $pdo->query('SHOW transaction_read_only')->fetchColumn(),
    'default_transaction_read_only' => $pdo->query('SHOW default_transaction_read_only')->fetchColumn(),
];
$pdo->exec('ROLLBACK');
$out['elapsed_ms'] = (int)round((microtime(true) - $started) * 1000);

file_put_contents($outJson, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "OK " . basename($outJson) . " en {$out['elapsed_ms']} ms\n";
echo "db={$out['identity']['database']} user={$out['identity']['usr']} pg={$out['identity']['server_version_setting']} tls_ssl=" . var_export($out['tls']['ssl'] ?? null, true) . "\n";
echo "migrations={$out['catalog']['migrations_count']} photos: pallet=" . ($out['file_references']['pallet_photos']['rows'] ?? '-') . " base=" . ($out['file_references']['pallet_base_photos']['rows'] ?? '-') . " ticket=" . ($out['file_references']['order_ticket_photos']['rows'] ?? '-') . " jobs=" . json_encode($out['queue']) . "\n";
