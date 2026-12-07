<?php

declare(strict_types=1);

// Extrae las referencias de archivos de la base de producción (sólo lectura)
// y genera el manifiesto que alimenta el respaldo de objetos R2.
// Cubre las TRES tablas con columna `path`: pallet_photos,
// pallet_base_photos, order_ticket_photos.
// Uso: php db-path-manifest.php <envFile> <outJson>

[$script, $envFile, $outJson] = $argv + [null, null, null];
if (!$envFile || !$outJson) {
    fwrite(STDERR, "Uso: db-path-manifest.php <envFile> <outJson>\n");
    exit(2);
}
require __DIR__ . '/backup-common.php';

$env = parse_dotenv_secure($envFile);
$db = parse_database_url($env['PRODUCTION_DATABASE_URL'] ?? '');

$pdo = pdo_connect_readonly(pdo_pgsql_dsn($db), $db['user'], $db['password']);
$secrets = [$db['password']];

$tables = [
    'pallet_photos' => 'SELECT id, pallet_id, path FROM pallet_photos ORDER BY id',
    'pallet_base_photos' => 'SELECT id, base_id, path FROM pallet_base_photos ORDER BY id',
    'order_ticket_photos' => 'SELECT id, ticket_id, path FROM order_ticket_photos ORDER BY id',
];

$references = [];
$problems = [];
foreach ($tables as $table => $sql) {
    $exists = (int)$pdo->query(
        "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename=" . $pdo->quote($table)
    )->fetchColumn();
    if (!$exists) {
        $problems[] = "tabla {$table} ausente";
        continue;
    }
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $path = trim((string)($row['path'] ?? ''));
        if ($path === '') {
            $problems[] = "{$table}#{$row['id']}: path vacío";
            continue;
        }
        $references[] = [
            'table' => $table,
            'row_id' => (int)$row['id'],
            'path' => $path,
        ];
    }
}

// Duplicados exactos de path entre filas (mismo objeto referenciado 2+ veces).
$seen = [];
$dupes = [];
foreach ($references as $ref) {
    if (isset($seen[$ref['path']])) {
        $dupes[] = $ref['path'];
    }
    $seen[$ref['path']] = true;
}
if ($dupes !== []) {
    $problems[] = 'paths duplicados entre filas: ' . count($dupes);
}

$out = [
    'manifest_version' => 1,
    'created_at' => utc_now(),
    'source' => 'PRODUCTION_DATABASE_URL read-only session',
    'tables_scanned' => array_keys($tables),
    'reference_count' => count($references),
    'references' => $references,
    'problems' => $problems,
];
write_json($outJson, $out);
$pdo->exec('ROLLBACK');
echo "OK referencias=" . count($references) . " problemas=" . count($problems) . " -> " . basename($outJson) . "\n";
exit($problems === [] ? 0 : 1);
