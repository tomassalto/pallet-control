<?php

declare(strict_types=1);

// Aceptación FUNCIONAL de una restauración técnica (RESTORE_TECHNICO_OK).
// Bootstrap de Laravel EN MEMORIA contra la base restaurada y el destino
// de objetos autorizado; verifica modelos, Storage y coherencia de paths.
// Sin integraciones productivas: cola sync, cache array, ninguna llamada a
// Telegram/OCR/servicios externos; no escribe .env ni caché de config.
//
// Uso: php functional-acceptance.php <workDir> <backendPath>
//      <targetDbEnvFile> <targetsRegistryFile> [--target <id>]
//   targetDbEnvFile:    env con RESTORE_DATABASE_URL
//   targetsRegistryFile: mismo registro de destinos autorizados usado en
//                       restore-rehearsal.php (el --target debe coincidir
//                       con el registrado en path-map.json)
//
// Resultado: escribe functional-acceptance-report.json con
//   FUNCTIONAL_ACCREDITED | FAIL. Sólo FUNCTIONAL_ACCREDITED acredita la
//   recuperación funcional (junto a RESTORE_TECHNICO_OK).

use App\Models\Order;
use App\Models\OrderTicketPhoto;
use App\Models\PalletBasePhoto;
use App\Models\PalletPhoto;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

[$script, $workDir, $backendPath, $dbEnvFile, $targetsFile] =
    $argv + [null, null, null, null, null];
$args = array_slice($argv, 5);
$wantedTarget = null;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--target' && isset($args[$i + 1])) {
        $wantedTarget = $args[$i + 1];
        $i++;
    }
}
if (!$workDir || !$backendPath || !$dbEnvFile || !$targetsFile) {
    fwrite(STDERR, "Uso: functional-acceptance.php <workDir> <backendPath> <targetDbEnvFile> <targetsRegistryFile> [--target <id>]\n");
    exit(2);
}
require $backendPath . '/vendor/autoload.php';
require __DIR__ . '/backup-common.php';

$report = ['started_at' => utc_now(), 'checks' => []];
$secrets = [];
$fail = static function (string $msg, array $extraSecrets = []) use ($workDir, &$report, &$secrets): never {
    $allSecrets = array_merge($secrets, $extraSecrets);
    $report['finished_at'] = utc_now();
    $report['result'] = 'FAIL';
    $report['error'] = sanitize_text($msg, $allSecrets);
    // Nunca sobrescribir un functional-acceptance-report.json existente:
    // la evidencia de un intento previo se preserva intacta y el rechazo
    // se registra en un archivo separado.
    $reportPath = $workDir . '/functional-acceptance-report.json';
    if (!is_file($reportPath)) {
        @write_json($reportPath, $report);
    } else {
        @write_json(
            $workDir . '/functional-acceptance-report-failed-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(3)) . '.json',
            $report
        );
    }
    fwrite(STDERR, "ERROR: " . sanitize_text($msg, $allSecrets) . "\n");
    exit(1);
};

try {
    // ---- Entradas del run -------------------------------------------------------
    foreach (['pg-backup-manifest.json', 'path-map.json', 'object-manifest-plaintext-copy.json', 'restore-report.json'] as $f) {
        if (!is_file($workDir . '/' . $f)) {
            $fail('Falta ' . $f . ' en workDir');
        }
    }
    if (is_file($workDir . '/functional-acceptance-report.json')) {
        $fail('functional-acceptance-report.json ya existe; no se sobrescribe evidencia');
    }
    $pgManifest = read_json($workDir . '/pg-backup-manifest.json');
    $pathMap = read_json($workDir . '/path-map.json');
    $objManifest = read_json($workDir . '/object-manifest-plaintext-copy.json');
    $restoreReport = read_json($workDir . '/restore-report.json');
    $runId = (string)($pgManifest['run_id'] ?? '');
    if (($restoreReport['result'] ?? '') !== 'RESTORE_TECHNICO_OK') {
        $fail('restore-report.json no acredita RESTORE_TECHNICO_OK; la aceptación funcional exige restauración técnica previa');
    }
    if (($pathMap['recovery_id'] ?? '') !== $runId) {
        $fail('path-map.json no corresponde al run_id del manifiesto');
    }
    $prefix = (string)($pathMap['restore_prefix'] ?? '');
    if ($prefix === '') {
        $fail('path-map.json sin restore_prefix');
    }

    // El destino debe ser el mismo autorizado usado en la restauración.
    $targetsRegistry = load_restore_targets_registry($targetsFile);
    $targetId = $wantedTarget ?? (string)($pathMap['target'] ?? '');
    $targetSpec = select_restore_target($targetsRegistry, $targetId !== '' ? $targetId : null);
    if (($pathMap['target'] ?? null) !== null && $pathMap['target'] !== $targetSpec['id']) {
        $fail("El destino '{$targetSpec['id']}' no coincide con el usado en la restauración ('{$pathMap['target']}')");
    }

    // Mapa restored_key -> entrada de objeto (sha256/size) para verificación.
    $expectedByRestoredKey = [];
    foreach (($objManifest['objects'] ?? []) as $entry) {
        $rk = $prefix . basename((string)$entry['archive_path']);
        $expectedByRestoredKey[$rk] = $entry;
    }

    // ---- Bootstrap Laravel en memoria ------------------------------------------
    $dbEnv = parse_dotenv_secure($dbEnvFile);
    $targetUrl = $dbEnv['RESTORE_DATABASE_URL'] ?? '';
    if ($targetUrl === '') {
        $fail('Falta RESTORE_DATABASE_URL en ' . basename($dbEnvFile));
    }
    $target = parse_database_url($targetUrl);
    $secrets[] = $target['password'];
    // El destino DB debe estar autorizado nominalmente (host/puerto/base/rol),
    // igual que en restore-rehearsal.php.
    $dbAuth = select_restore_db_target($targetsRegistry, $target);
    $report['checks']['db_target_authorization'] = [
        'id' => $dbAuth['id'],
        'database' => $dbAuth['database'],
        'role' => $dbAuth['role'],
    ];

    // Config del disco de restauración según el destino autorizado.
    $diskConfig = ['throw' => true];
    if ($targetSpec['type'] === 'local') {
        $root = resolve_absolute_path((string)$targetSpec['root']);
        $diskConfig += [
            'driver' => 'local',
            'root' => $root,
            'url' => '/dr-restore/',
            'visibility' => 'private',
        ];
    } else {
        $r2Env = parse_dotenv_secure($targetSpec['env_file']);
        foreach (['R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENDPOINT'] as $req) {
            if (empty($r2Env[$req])) {
                $fail("Falta {$req} en el env R2 del destino autorizado");
            }
        }
        $secrets = array_merge($secrets, [$r2Env['R2_ACCESS_KEY_ID'], $r2Env['R2_SECRET_ACCESS_KEY']]);
        $diskConfig += [
            'driver' => 's3',
            'key' => $r2Env['R2_ACCESS_KEY_ID'],
            'secret' => $r2Env['R2_SECRET_ACCESS_KEY'],
            'region' => 'auto',
            'bucket' => $targetSpec['bucket'],
            'endpoint' => $r2Env['R2_ENDPOINT'],
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => true,
        ];
    }

    $app = require $backendPath . '/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();

    $sslmode = $target['query']['sslmode'] ?? 'prefer';
    config([
        'database.default' => 'pgsql',
        'database.connections.pgsql' => [
            'driver' => 'pgsql',
            'url' => null,
            'host' => $target['host'],
            'port' => $target['port'],
            'database' => $target['database'],
            'username' => $target['user'],
            'password' => $target['password'],
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => $sslmode,
        ],
        'filesystems.default' => 'dr',
        'filesystems.disks.dr' => $diskConfig,
        'queue.default' => 'sync',
        'cache.default' => 'array',
        'session.driver' => 'array',
        'mail.default' => 'log',
    ]);
    DB::purge('pgsql');
    Storage::forgetDisk('dr');

    $report['checks']['laravel_boot'] = ['ok' => true, 'target_db' => $target['database'], 'disk' => $targetSpec['type']];

    // ---- 1) Identidad DB vía Laravel --------------------------------------------
    $ident = DB::selectOne('SELECT current_database() AS db, current_user AS usr, current_setting(\'server_version\') AS pg');
    $report['checks']['db_identity'] = ['db' => $ident->db ?? null, 'usr' => $ident->usr ?? null, 'pg' => $ident->pg ?? null];
    if (($ident->db ?? null) !== $target['database']) {
        $fail('La base conectada por Laravel no coincide con RESTORE_DATABASE_URL');
    }

    // ---- 2) Conteos esperados vs. modelos ----------------------------------------
    $expectedCounts = $pgManifest['verification_snapshot']['table_counts'] ?? [];
    if (!is_array($expectedCounts) || $expectedCounts === []) {
        $fail('Manifiesto sin verification_snapshot.table_counts');
    }
    $countMismatches = [];
    foreach ($expectedCounts as $table => $expected) {
        try {
            $actual = (int)DB::table($table)->count();
        } catch (Throwable $e) {
            $fail("No se pudo contar {$table} vía Laravel: " . $e->getMessage());
        }
        if ($actual !== (int)$expected) {
            $countMismatches[$table] = ['expected' => (int)$expected, 'actual' => $actual];
        }
    }
    $report['checks']['table_counts'] = ['compared' => count($expectedCounts), 'mismatches' => $countMismatches];
    if ($countMismatches !== []) {
        $fail('Conteos restaurados difieren del snapshot: ' . json_encode($countMismatches));
    }

    // Modelos Eloquent sobre las tablas de fotos y pedidos.
    $modelChecks = [];
    $photoModels = [
        'pallet_photos' => PalletPhoto::class,
        'pallet_base_photos' => PalletBasePhoto::class,
        'order_ticket_photos' => OrderTicketPhoto::class,
    ];
    foreach ($photoModels as $table => $modelClass) {
        $actual = $modelClass::count();
        $expected = (int)($expectedCounts[$table] ?? -1);
        $modelChecks[$table] = ['model' => $modelClass, 'count' => $actual, 'expected' => $expected, 'ok' => $actual === $expected];
        if ($actual !== $expected) {
            $fail("Modelo {$modelClass} count={$actual} != esperado {$expected}");
        }
    }
    if (isset($expectedCounts['orders'])) {
        $orderCount = Order::count();
        $modelChecks['orders'] = ['model' => Order::class, 'count' => $orderCount, 'expected' => (int)$expectedCounts['orders'], 'ok' => $orderCount === (int)$expectedCounts['orders']];
        if ($orderCount !== (int)$expectedCounts['orders']) {
            $fail("Order::count()={$orderCount} != esperado {$expectedCounts['orders']}");
        }
    }
    // URL generada por el modelo (appends url) usando el disco dr.
    $samplePhoto = PalletPhoto::query()->latest('id')->first()
        ?? PalletBasePhoto::query()->latest('id')->first()
        ?? OrderTicketPhoto::query()->latest('id')->first();
    $modelUrl = null;
    if ($samplePhoto !== null) {
        $modelUrl = (string)$samplePhoto->url;
        if ($modelUrl === '') {
            $fail('El modelo no generó URL para la foto restaurada');
        }
    }
    $report['checks']['eloquent_models'] = $modelChecks + ['sample_model_url_present' => $modelUrl !== null];

    // ---- 3) Paths remapeados: consistencia DB ↔ Storage ↔ manifiesto ------------
    $entries = $pathMap['entries'] ?? [];
    $objectChecks = [];
    $tableToModel = [
        'pallet_photos' => PalletPhoto::class,
        'pallet_base_photos' => PalletBasePhoto::class,
        'order_ticket_photos' => OrderTicketPhoto::class,
    ];
    foreach ($entries as $e) {
        $restoredKey = (string)$e['restored_key'];
        $expectedObj = $expectedByRestoredKey[$restoredKey] ?? null;
        if (!$expectedObj) {
            $fail('Sin objeto esperado en manifiesto para ' . $restoredKey);
        }
        // La fila restaurada apunta a la clave remapeada.
        $modelClass = $tableToModel[$e['table']] ?? null;
        if ($modelClass === null) {
            $fail('Tabla de foto desconocida en path-map: ' . $e['table']);
        }
        $rowPath = $modelClass::query()->whereKey((int)$e['row_id'])->value('path');
        if ($rowPath !== $restoredKey) {
            $fail("{$e['table']}#{$e['row_id']} path={$rowPath} != {$restoredKey}");
        }
        // Storage: existe, tamaño y sha256 del contenido.
        if (!Storage::disk('dr')->exists($restoredKey)) {
            $fail('Storage no encuentra el objeto restaurado: ' . $restoredKey);
        }
        $size = Storage::disk('dr')->size($restoredKey);
        $contents = Storage::disk('dr')->get($restoredKey);
        $sha = hash('sha256', $contents);
        unset($contents);
        if ($size !== (int)$expectedObj['size_bytes'] || $sha !== (string)$expectedObj['sha256']) {
            $fail("Objeto leído por Storage no coincide con el manifiesto: {$restoredKey}");
        }
        $objectChecks[] = ['restored_key' => $restoredKey, 'sha256' => $sha, 'bytes' => $size, 'ok' => true];
    }
    $report['checks']['objects_via_storage'] = ['verified' => count($objectChecks), 'entries' => $objectChecks];

    // Ninguna fila de las 3 tablas puede quedar fuera del prefijo ni vacía.
    $outsidePrefix = [];
    foreach (array_keys($photoModels) as $table) {
        $n = (int)DB::table($table)
            ->whereNotNull('path')
            ->where('path', '!=', '')
            ->where('path', 'not like', $prefix . '%')
            ->count();
        $empty = (int)DB::table($table)
            ->where(function ($q) {
                $q->whereNull('path')->orWhere('path', '');
            })->count();
        if ($n > 0 || $empty > 0) {
            $outsidePrefix[$table] = ['outside_prefix' => $n, 'empty' => $empty];
        }
    }
    $report['checks']['paths_within_prefix'] = ['prefix' => $prefix, 'violations' => $outsidePrefix];
    if ($outsidePrefix !== []) {
        $fail('Hay paths de fotos fuera del prefijo de restauración o vacíos: ' . json_encode($outsidePrefix));
    }

    // ---- 4) Cola e integraciones: sin actividad nueva -----------------------------
    $queue = [];
    foreach (['jobs', 'failed_jobs', 'pending_file_deletions'] as $t) {
        try {
            $queue[$t] = (int)DB::table($t)->count();
        } catch (Throwable) {
            $queue[$t] = 'ausente';
        }
    }
    $report['checks']['queue_counts'] = $queue;

    $report['result'] = 'FUNCTIONAL_ACCREDITED';
    $report['finished_at'] = utc_now();
    $report['scope'] = 'verificacion funcional Laravel/modelos/Storage sobre base y objetos restaurados; sin integraciones productivas (cola sync, cache array, disco dr efimero en memoria)';
    write_json($workDir . '/functional-acceptance-report.json', $report);

    echo "FUNCTIONAL_ACCREDITED run_id={$runId} objects=" . count($objectChecks) . " tables=" . count($expectedCounts) . "\n";
    echo "reporte: {$workDir}/functional-acceptance-report.json\n";
} catch (Throwable $e) {
    $fail($e->getMessage(), []);
}
