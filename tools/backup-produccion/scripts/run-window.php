<?php

declare(strict_types=1);

// Orquestador de la ventana de respaldo productivo Pallet Control.
// Ejecuta las fases EN ORDEN y se DETIENE ante el primer fallo
// (stop-on-first-failure): no continúa "por si acaso".
//
// Uso: php run-window.php <windowConfig.json>
//
// windowConfig.json (todos los paths absolutos; los env NUNCA van en el
// repo ni en este archivo — sólo rutas a archivos .env locales):
// {
//   "php_ini":           ".../php-dr.ini",
//   "scripts_dir":       ".../scripts",
//   "work_root":         ".../pallet-prod-backup-prep/runs",
//   "key_root":          ".../pallet-prod-backup-runs-keys",
//   "db_env_file":       ".../pallet-dr-lab.env",
//   "r2_env_file":       ".../pallet-prod-r2.env",
//   "pg_bin_dir":        ".../pgsql17/pgsql/bin",
//   "backend_path":      ".../pallet-backend",
//   "bucket":            "pallet-control",
//   "freeze_attestation":".../freeze-attestation.json",
//   "env_export_file":   ".../render-env-export.txt  (opcional; null = sin config-backup)",
//   "skip_object_backup": false,
//   "skip_bucket_backup": false,
//   "mode":              "production" | "validation"   // default "production"
//   "run_id":            null   // null = generar UTC+hex
// }
//
// mode=production (default): exige respaldo de objetos referenciados, respaldo
//   del bucket completo, respaldo recuperable de configuración
//   (env_export_file) y ventana de escritores congelada. Cualquier omisión se
//   rechaza ANTES de iniciar la ventana. Sólo un run completo emite
//   WINDOW_OK. Si falta o falla el respaldo completo del bucket, la ventana
//   aborta y no se declara WINDOW_OK.
// mode=validation: permite omisiones para validar el procedimiento; el
//   resultado distingue explícitamente WINDOW_OK_VALIDACION (todas las
//   fases corridas) de WINDOW_PARTIAL (fase(s) omitida(s)) — ninguno
//   acredita una ventana productiva completa.
//
// Secuencia:
//   1. writers-check --assert (pre)   — exige atestación de congelamiento
//   2. db-path-manifest               — referencias de archivos (read-only)
//   3. pg-backup-encrypt              — dump+schema → sobres + fingerprints
//   4. r2-object-backup               — objetos referenciados → sobre
//   5. r2-bucket-backup               — bucket completo → sobre independiente
//   6. writers-check --assert (post)  — re-verifica que siguió congelado
//   7. config-backup-encrypt          — sólo si env_export_file provisto
//
// Salida: <workDir>/window-run-report.json + logs/events.jsonl.
// Cualquier paso con exit != 0 aborta la ventana y lo registra.

[$script, $configPath] = $argv + [null, null];
if (!$configPath || !is_file($configPath)) {
    fwrite(STDERR, "Uso: run-window.php <windowConfig.json>\n");
    exit(2);
}
require __DIR__ . '/backup-common.php';

$config = read_json($configPath);
foreach (['php_ini', 'scripts_dir', 'work_root', 'key_root', 'db_env_file', 'r2_env_file',
          'pg_bin_dir', 'backend_path', 'bucket', 'freeze_attestation'] as $req) {
    if (empty($config[$req])) {
        fwrite(STDERR, "ERROR: windowConfig sin '{$req}'\n");
        exit(2);
    }
}
$envExportFile = $config['env_export_file'] ?? null;
$skipObjects = (bool)($config['skip_object_backup'] ?? false);
$skipBucket = (bool)($config['skip_bucket_backup'] ?? false);
$mode = $config['mode'] ?? 'production';
if (!in_array($mode, ['production', 'validation'], true)) {
    fwrite(STDERR, "ERROR: mode debe ser 'production' o 'validation'\n");
    exit(2);
}

// ---- Validación previa de entradas (fail-fast antes de crear el run) ---------
$requiredInputs = [
    'php_ini' => $config['php_ini'],
    'scripts_dir/backup-common.php' => $config['scripts_dir'] . '/backup-common.php',
    'scripts_dir/writers-check.php' => $config['scripts_dir'] . '/writers-check.php',
    'scripts_dir/db-path-manifest.php' => $config['scripts_dir'] . '/db-path-manifest.php',
    'scripts_dir/pg-backup-encrypt.php' => $config['scripts_dir'] . '/pg-backup-encrypt.php',
    'db_env_file' => $config['db_env_file'],
    'r2_env_file' => $config['r2_env_file'],
    'freeze_attestation' => $config['freeze_attestation'],
    'pg_dump' => rtrim($config['pg_bin_dir'], '/\\') . '/pg_dump.exe',
    'backend vendor' => rtrim($config['backend_path'], '/\\') . '/vendor/autoload.php',
];
if (!$skipObjects) {
    $requiredInputs['scripts_dir/r2-object-backup.php'] = $config['scripts_dir'] . '/r2-object-backup.php';
}
if (!$skipBucket) {
    $requiredInputs['scripts_dir/r2-bucket-backup.php'] = $config['scripts_dir'] . '/r2-bucket-backup.php';
}
$missing = [];
foreach ($requiredInputs as $label => $path) {
    if (!file_exists($path)) {
        $missing[] = "{$label}: {$path}";
    }
}
if ($missing !== []) {
    fwrite(STDERR, "ERROR: entradas faltantes, no se inicia la ventana:\n - " . implode("\n - ", $missing) . "\n");
    exit(1);
}
if ($envExportFile !== null && !is_file($envExportFile)) {
    fwrite(STDERR, "ERROR: env_export_file no encontrado: {$envExportFile}\n");
    exit(1);
}
if ($envExportFile !== null && !is_file($config['scripts_dir'] . '/config-backup-encrypt.php')) {
    fwrite(STDERR, "ERROR: falta scripts/config-backup-encrypt.php\n");
    exit(1);
}

// Fases omitidas: el modo production las rechaza; validation las declara.
$omittedPhases = [];
if ($skipObjects) {
    $omittedPhases[] = 'r2_object_backup';
}
if ($skipBucket) {
    $omittedPhases[] = 'r2_bucket_backup';
}
if ($envExportFile === null) {
    $omittedPhases[] = 'config_backup_encrypt';
}
if ($mode === 'production' && $omittedPhases !== []) {
    fwrite(STDERR, "ERROR: modo 'production' no admite omisiones; falta(n): " . implode(', ', $omittedPhases)
        . " — use skip_object_backup=false y env_export_file, o mode='validation' para una prueba parcial\n");
    exit(1);
}
if ($skipObjects) {
    fwrite(STDERR, "AVISO: skip_object_backup activo — el run NO será restaurable completo (sólo DB)\n");
}
if ($skipBucket) {
    fwrite(STDERR, "AVISO: skip_bucket_backup activo — el run NO incluye el respaldo completo del bucket\n");
}

// ---- Secretos para sanitizar salidas de los hijos ------------------------------
$secrets = [];
foreach ([$config['db_env_file'], $config['r2_env_file']] as $ef) {
    if (!is_file($ef)) {
        continue;
    }
    foreach (parse_dotenv_secure($ef) as $v) {
        if (is_string($v) && strlen($v) >= 8) {
            $secrets[] = $v;
        }
    }
}
if ($envExportFile !== null && is_file($envExportFile)) {
    foreach (parse_dotenv_secure($envExportFile) as $v) {
        if (is_string($v) && strlen($v) >= 8) {
            $secrets[] = $v;
        }
    }
}

// ---- runId y directorios -------------------------------------------------------
$runId = $config['run_id'] ?? null;
if (!is_string($runId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
    $runId = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
}
$workDir = rtrim($config['work_root'], '/\\') . '/' . $runId;
$keyDir = rtrim($config['key_root'], '/\\') . '/' . $runId;
if (file_exists($workDir) || file_exists($keyDir)) {
    fwrite(STDERR, "ERROR: runId '{$runId}' ya existe (workDir o keyDir); los runs no se reutilizan\n");
    exit(1);
}
ensure_dir($workDir);
ensure_dir($keyDir);

$report = [
    'run_id' => $runId,
    'started_at' => utc_now(),
    'config_file' => basename($configPath),
    'mode' => $mode,
    'complete' => $omittedPhases === [],
    'omitted_phases' => $omittedPhases,
    'steps' => [],
    'result' => 'IN_PROGRESS',
];
$commandLog = [];

$runStep = static function (string $name, array $command) use (&$report, &$commandLog, &$secrets, $workDir): bool {
    $t = microtime(true);
    $result = run_command($command, null, 1800, []);
    $result['stdout'] = sanitize_text($result['stdout'], $secrets);
    $result['stderr'] = sanitize_text($result['stderr'], $secrets);
    $result['label'] = $name;
    $result['duration_ms'] = (int)round((microtime(true) - $t) * 1000);
    $commandLog[] = $result;
    $report['steps'][] = [
        'name' => $name,
        'exit' => $result['exit'],
        'duration_ms' => $result['duration_ms'],
        'stdout_tail' => substr($result['stdout'], -800),
        'stderr_tail' => substr($result['stderr'], -800),
    ];
    log_event($workDir, 'step_finished', ['name' => $name, 'exit' => $result['exit'], 'duration_ms' => $result['duration_ms']]);
    write_json($workDir . '/window-run-report.json', $report + ['commands' => $commandLog]);
    return $result['exit'] === 0;
};

$php = [PHP_BINARY, '-n', '-c', $config['php_ini']];
$scr = $config['scripts_dir'];
$pgbin = rtrim($config['pg_bin_dir'], '/\\');
$backend = rtrim($config['backend_path'], '/\\');

// Secuencia con detención ante el primer fallo.
$steps = [
    ['writers_check_pre', array_merge($php, [$scr . '/writers-check.php', $config['db_env_file'], '--assert', '--freeze-attestation', $config['freeze_attestation'], '--resample-seconds', '10'])],
    ['db_path_manifest', array_merge($php, [$scr . '/db-path-manifest.php', $config['db_env_file'], $workDir . '/db-path-manifest.json'])],
    ['pg_backup_encrypt', array_merge($php, [$scr . '/pg-backup-encrypt.php', $config['db_env_file'], $pgbin, $runId, $workDir, $keyDir])],
];
if (!$skipObjects) {
    $steps[] = ['r2_object_backup', array_merge($php, [
        $scr . '/r2-object-backup.php', $config['r2_env_file'], $workDir . '/db-path-manifest.json',
        $backend, $config['bucket'], $runId, $workDir, $keyDir,
    ])];
}
if (!$skipBucket) {
    $steps[] = ['r2_bucket_backup', array_merge($php, [
        $scr . '/r2-bucket-backup.php', $config['r2_env_file'], $workDir . '/db-path-manifest.json',
        $backend, $config['bucket'], $runId, $workDir, $keyDir,
    ])];
}
$steps[] = ['writers_check_post', array_merge($php, [$scr . '/writers-check.php', $config['db_env_file'], '--assert', '--freeze-attestation', $config['freeze_attestation'], '--resample-seconds', '10'])];
if ($envExportFile !== null) {
    $steps[] = ['config_backup_encrypt', array_merge($php, [$scr . '/config-backup-encrypt.php', $envExportFile, $runId, $workDir, $keyDir])];
}

foreach ($steps as [$name, $command]) {
    log_event($workDir, 'step_started', ['name' => $name]);
    if (!$runStep($name, $command)) {
        $report['result'] = 'WINDOW_ABORTED';
        $report['failed_step'] = $name;
        $report['finished_at'] = utc_now();
        write_json($workDir . '/window-run-report.json', $report + ['commands' => $commandLog]);
        log_event($workDir, 'window_aborted', ['failed_step' => $name]);
        fwrite(STDERR, "WINDOW_ABORTED en paso '{$name}' — ejecutar stop-on-first-failure; revisar window-run-report.json\n");
        exit(1);
    }
}

// Resultado final: WINDOW_OK sólo acredita una ventana productiva
// completa. En mode=validation el resultado distingue explícitamente la
// validación completa de la parcial; ninguna de las dos es una ventana
// productiva.
$report['finished_at'] = utc_now();
if ($mode === 'production') {
    $report['result'] = 'WINDOW_OK';
    $finalMsg = "WINDOW_OK run_id={$runId} steps=" . count($steps) . " — ventana productiva completa\n";
} elseif ($omittedPhases === []) {
    $report['result'] = 'WINDOW_OK_VALIDACION';
    $finalMsg = "WINDOW_OK_VALIDACION run_id={$runId} steps=" . count($steps)
        . " — validación completa del procedimiento; NO es ventana productiva\n";
} else {
    $report['result'] = 'WINDOW_PARTIAL';
    $finalMsg = "WINDOW_PARTIAL run_id={$runId} — VALIDACIÓN PARCIAL, NO acredita ventana productiva completa; "
        . 'fases omitidas: ' . implode(', ', $omittedPhases) . "\n";
}
write_json($workDir . '/window-run-report.json', $report + ['commands' => $commandLog]);
log_event($workDir, 'window_finished', ['run_id' => $runId, 'result' => $report['result']]);
fwrite(STDOUT, $finalMsg);
echo "workDir={$workDir}\nkeyDir={$keyDir}\n";
echo "próximo: copiar sobres a custodia externa + claves a custodia separada (ver LEEME.md Fase 3)\n";
