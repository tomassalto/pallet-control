<?php

declare(strict_types=1);

// Ejecuta UNA consulta SQL de sólo lectura contra PRODUCTION_DATABASE_URL
// usando psql.exe con sslmode=require y PGPASSWORD por entorno (nunca en
// línea de comandos ni en disco). Uso:
//   php psql-readonly.php <envFile> <psqlExe> <sqlFile|-> 
// Lee el SQL de stdin si sqlFile es '-'. Imprime stdout de psql.

[$script, $envFile, $psqlExe, $sqlArg] = $argv + [null, null, null, null, null];
if (!$envFile || !$psqlExe || !$sqlArg) {
    fwrite(STDERR, "Uso: psql-readonly.php <envFile> <psqlExe> <sqlFile|->\n");
    exit(2);
}

$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim(trim($v), " \t\"'");
}
$url = $env['PRODUCTION_DATABASE_URL'] ?? '';
if ($url === '') {
    fwrite(STDERR, "ERROR: PRODUCTION_DATABASE_URL ausente\n");
    exit(1);
}
$p = parse_url($url);
if (!is_array($p) || empty($p['host']) || empty($p['path'])) {
    fwrite(STDERR, "ERROR: URL no parseable\n");
    exit(1);
}
$pass = isset($p['pass']) ? urldecode((string)$p['pass']) : '';
$user = isset($p['user']) ? urldecode((string)$p['user']) : '';
$db   = ltrim((string)$p['path'], '/');
$port = (int)($p['port'] ?? 5432);

$sql = $sqlArg === '-' ? stream_get_contents(STDIN) : file_get_contents($sqlArg);
if (!is_string($sql) || trim($sql) === '') {
    fwrite(STDERR, "ERROR: SQL vacío\n");
    exit(1);
}

$conninfo = sprintf(
    'host=%s port=%d dbname=%s user=%s sslmode=require connect_timeout=15',
    $p['host'], $port, $db, $user
);

putenv('PGPASSWORD=' . $pass);
unset($pass, $url, $env);

$cmd = escapeshellarg($psqlExe) . ' ' . escapeshellarg($conninfo)
     . ' -X -v ON_ERROR_STOP=1 -v VERBOSITY=terse'
     . ' --set=READ_ONLY_GUARD=on';
// Forzar sesión read-only desde el inicio.
$wrapped = "SET default_transaction_read_only=on; SET statement_timeout='60s'; SET lock_timeout='5s'; START TRANSACTION READ ONLY;\n" . $sql . "\nROLLBACK;\n";
$tmp = tempnam(sys_get_temp_dir(), 'pgtmp');
file_put_contents($tmp, $wrapped);
$cmd .= ' -f ' . escapeshellarg($tmp);
exec($cmd . ' 2>&1', $outLines, $exit);
@unlink($tmp);
echo implode("\n", $outLines), "\n";
exit($exit);
