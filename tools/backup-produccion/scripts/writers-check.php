<?php

declare(strict_types=1);

// Verificación de escritores congelados sobre la base de producción.
// Sólo lectura. Uso:
//   php writers-check.php <envFile> [--freeze-attestation <file.json>] [--resample-seconds N]
//   php writers-check.php <envFile> --assert [--freeze-attestation <file.json>]
//
// Principio (corrección 2026-12-04): CERO CONEXIONES OBSERVADAS NO PRUEBA
// CONGELAMIENTO. Un snapshot SQL (REPEATABLE READ) no impide reconexiones
// y failed_jobs no es por sí solo un escritor activo. Por eso la salida
// separa tres planos:
//   1. connection_observations: lo observado en pg_stat_activity;
//   2. queue_state: estado de jobs/failed_jobs (informativo);
//   3. freeze_evidence: atestación operativa de suspensión/aislamiento
//      aportada por el operador (dashboard Render, etc.).
// Sin atestación válida el veredicto es NO_VERIFICADO — nunca frozen=true.
//
// Atestación (JSON, la crea el operador durante la ventana tras suspender
// el servicio en Render):
// {
//   "attestation_version": 1,
//   "service": "pallet-control",
//   "platform": "render",
//   "action": "suspend",
//   "attested_by": "<operador>",
//   "attested_at_utc": "<ISO-8601>",
//   "writers_confirmed_stopped": true,
//   "observed_state": "<qué se observó en la consola, sin secretos>"
// }
//
// Veredictos:
//   ESCRITORES_ACTIVOS       -> hay conexiones cliente ajenas observadas
//   COLA_CON_PENDIENTES      -> jobs>0 (failed_jobs NO bloquea por sí solo)
//   CONGELAMIENTO_ATTESTED   -> 0 conexiones + jobs=0 + atestación válida
//   EVIDENCIA_CONTRADICTORIA -> atestación válida pero hay conexiones
//   NO_VERIFICADO            -> sin evidencia de suspensión/aislamiento
// --assert: exit 0 sólo con CONGELAMIENTO_ATTESTED; exit 1 en otro caso.

[$script, $envFile] = $argv + [null, null];
$args = array_slice($argv, 2);
$assert = in_array('--assert', $args, true);
$attestationPath = null;
$resampleSeconds = 5;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--freeze-attestation' && isset($args[$i + 1])) {
        $attestationPath = $args[$i + 1];
        $i++;
    } elseif ($args[$i] === '--resample-seconds' && isset($args[$i + 1])) {
        $resampleSeconds = (int)$args[$i + 1];
        $i++;
    }
}
if (!$envFile) {
    fwrite(STDERR, "Uso: writers-check.php <envFile> [--freeze-attestation <file>] [--resample-seconds N] [--assert]\n");
    exit(2);
}
if ($resampleSeconds < 0 || $resampleSeconds > 300) {
    fwrite(STDERR, "ERROR: --resample-seconds fuera de rango (0-300)\n");
    exit(2);
}
require __DIR__ . '/backup-common.php';

$env = parse_dotenv_secure($envFile);
$db = parse_database_url($env['PRODUCTION_DATABASE_URL'] ?? '');
$secrets = [$db['password']];

$out = [
    'checked_at_utc' => utc_now(),
    'mode' => $assert ? 'assert' : 'report',
    'principle' => 'cero conexiones observadas no prueba congelamiento; se exige atestación operativa de suspensión/aislamiento',
];

try {
    $pdo = pdo_connect_readonly(pdo_pgsql_dsn($db), $db['user'], $db['password']);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: conexión falló: " . sanitize_text($e->getMessage(), $secrets) . "\n");
    exit(1);
}

$q = static function (string $sql) use ($pdo) {
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
};

$out['identity'] = $q(
    "SELECT current_database() AS db, current_user AS usr, current_setting('server_version') AS pg"
)[0] ?? null;

// Una muestra de observaciones: conexiones cliente ajenas + estado de colas.
$sample = static function () use ($q, $pdo): array {
    $conns = $q(
        "SELECT coalesce(nullif(application_name,''),'(sin nombre)') AS application_name,
                coalesce(state,'(sin estado)') AS state, count(*) AS n
           FROM pg_stat_activity
          WHERE datname = current_database()
            AND pid <> pg_backend_pid()
            AND backend_type = 'client backend'
          GROUP BY 1, 2 ORDER BY 3 DESC"
    );
    $queue = [];
    foreach (['jobs', 'failed_jobs'] as $t) {
        $exists = (int)$pdo->query(
            "SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename=" . $pdo->quote($t)
        )->fetchColumn();
        $queue[$t] = $exists ? (int)$pdo->query("SELECT count(*) FROM {$t}")->fetchColumn() : 'ausente';
    }
    return [
        'at_utc' => utc_now(),
        'client_connections' => $conns,
        'client_connections_total' => array_sum(array_map(
            static fn($r) => (int)$r['n'],
            $conns
        )),
        'queue' => $queue,
    ];
};

$samples = [$sample()];
if ($resampleSeconds > 0) {
    sleep($resampleSeconds);
    $samples[] = $sample();
}
$out['samples'] = $samples;
$out['connection_observations'] = [
    'samples_taken' => count($samples),
    'resample_seconds' => $resampleSeconds,
    'client_connections_total_max' => max(array_map(
        static fn($s) => $s['client_connections_total'],
        $samples
    )),
    'note' => 'Observación puntual de pg_stat_activity; no demuestra congelamiento por sí sola (los snapshots READ ONLY no impiden reconexiones).',
];
// Detalle de la muestra con más conexiones (o la única).
$worst = $samples[0];
foreach ($samples as $s) {
    if ($s['client_connections_total'] > $worst['client_connections_total']) {
        $worst = $s;
    }
}
$out['client_connections'] = $worst['client_connections'];
$out['client_connections_total'] = $worst['client_connections_total'];

$lastQueue = end($samples)['queue'];
$out['queue_state'] = [
    'jobs' => $lastQueue['jobs'] ?? 'ausente',
    'failed_jobs' => $lastQueue['failed_jobs'] ?? 'ausente',
    'note' => 'jobs pendientes pueden ejecutarse al reanudar el servicio; failed_jobs son filas inertes y NO representan por sí solas un escritor activo. No se borran jobs ni failed_jobs para satisfacer esta comprobación.',
];

// --- Evidencia operativa de escritores detenidos -------------------------------
$freezeEvidence = ['status' => 'AUSENTE', 'attestation' => null, 'problems' => []];
if ($attestationPath !== null) {
    try {
        if (!is_file($attestationPath)) {
            throw new RuntimeException('Archivo de atestación no encontrado');
        }
        $att = read_json($attestationPath);
        foreach (['service', 'platform', 'action', 'attested_by', 'observed_state'] as $f) {
            if (!is_string($att[$f] ?? null) || trim($att[$f]) === '') {
                throw new RuntimeException("Atestación sin campo {$f}");
            }
        }
        if (($att['writers_confirmed_stopped'] ?? null) !== true) {
            throw new RuntimeException('Atestación sin writers_confirmed_stopped=true');
        }
        $ts = strtotime((string)($att['attested_at_utc'] ?? ''));
        if ($ts === false) {
            throw new RuntimeException('attested_at_utc no parseable');
        }
        $age = time() - $ts;
        if ($age < -300 || $age > 86400) {
            throw new RuntimeException('attested_at_utc fuera de ventana válida (-5min a +24h)');
        }
        $freezeEvidence['attestation'] = [
            'service' => $att['service'],
            'platform' => $att['platform'],
            'action' => $att['action'],
            'attested_by' => $att['attested_by'],
            'attested_at_utc' => $att['attested_at_utc'],
            'writers_confirmed_stopped' => true,
            'observed_state' => $att['observed_state'],
            'age_seconds' => $age,
        ];
        $freezeEvidence['status'] = 'VALIDA';
    } catch (Throwable $e) {
        $freezeEvidence['status'] = 'INVALIDA';
        $freezeEvidence['problems'][] = sanitize_text($e->getMessage(), $secrets);
    }
}
$out['freeze_evidence'] = $freezeEvidence;

// --- Veredicto ------------------------------------------------------------------
$connectionsTotal = $out['client_connections_total'];
$jobs = $lastQueue['jobs'] ?? null;
$attested = $freezeEvidence['status'] === 'VALIDA';

if ($connectionsTotal > 0) {
    $verdict = $attested ? 'EVIDENCIA_CONTRADICTORIA' : 'ESCRITORES_ACTIVOS';
} elseif (is_int($jobs) && $jobs > 0) {
    $verdict = 'COLA_CON_PENDIENTES';
} else {
    // jobs=0 o tabla ausente; failed_jobs nunca bloquea por sí solo.
    $verdict = $attested ? 'CONGELAMIENTO_ATTESTED' : 'NO_VERIFICADO';
}
if (!$attested && $verdict === 'NO_VERIFICADO') {
    $out['freeze_evidence']['problems'][] = $attestationPath === null
        ? 'sin --freeze-attestation: falta evidencia operativa de suspensión/aislamiento'
        : 'atestación ausente o inválida: ' . implode('; ', $freezeEvidence['problems']);
}
$out['freeze_verdict'] = $verdict;

$pdo->exec('ROLLBACK');

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
if ($assert && $verdict !== 'CONGELAMIENTO_ATTESTED') {
    fwrite(STDERR, "NOT_FROZEN: freeze_verdict={$verdict} — no continuar con el backup\n");
    exit(1);
}
exit(0);
