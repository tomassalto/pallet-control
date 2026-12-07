<?php

declare(strict_types=1);

// Respaldo RECUPERABLE de la configuración del servicio (variables de
// entorno exportadas desde Render dashboard u otra fuente autorizada).
// A diferencia de un inventario de NOMBRES, este sobre conserva los
// VALORES necesarios para reconstruir el servicio — incluido APP_KEY,
// sin el cual no se recuperan datos cifotrados/sesiones/cookies.
//
// El archivo de export contiene secretos: se cifra en sobre AES-256-GCM
// con clave en custodia separada y el manifiesto sólo registra NOMBRES
// de claves, hash y tamaño — nunca valores.
//
// Uso: php config-backup-encrypt.php <envExportFile> <runId> <workDir> <keyDir>
//   envExportFile: export KEY=VALUE (una por línea; comillas simples/
//                  dobles y 'export ' tolerados). Ej.: volcado manual del
//                  dashboard de Render Environment.
//   runId:         mismo runId del respaldo (enlaza la configuración al run)
//   workDir/keyDir: misma convención que pg-backup-encrypt.php
//
// Salidas: config-backup.encrypted.json + config-backup-key-<runId>.bin
//          + config-backup-manifest.json (sólo nombres/hash/tamaño).
// El operador debe eliminar el archivo de export en claro tras ejecutar.

[$script, $envExportFile, $runId, $workDir, $keyDir] = $argv + [null, null, null, null, null];
if (!$envExportFile || !$runId || !$workDir || !$keyDir) {
    fwrite(STDERR, "Uso: config-backup-encrypt.php <envExportFile> <runId> <workDir> <keyDir>\n");
    exit(2);
}
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,120}$/', $runId)) {
    fwrite(STDERR, "ERROR: runId con formato inválido\n");
    exit(2);
}
require __DIR__ . '/backup-common.php';

$secrets = [];
$failure = null;

try {
    $keyIsolation = assert_key_dir_isolated($keyDir, $workDir);
    assert_outputs_fresh([
        $workDir . '/config-backup.encrypted.json',
        $workDir . '/config-backup-manifest.json',
        $keyDir . '/config-backup-key-' . $runId . '.bin',
    ]);
    ensure_dir($workDir);
    ensure_dir($keyDir);
    acl_restrict_or_fail($keyDir, true, true);
    log_event($workDir, 'config_backup_layout_verified', $keyIsolation);

    if (!is_file($envExportFile)) {
        throw new RuntimeException('Archivo de export no encontrado: ' . $envExportFile);
    }
    $raw = file_get_contents($envExportFile);
    if ($raw === false || trim($raw) === '') {
        throw new RuntimeException('El export de configuración está vacío o no se pudo leer');
    }

    // Validar que parsea como dotenv y capturar nombres (nunca valores).
    $parsed = parse_dotenv_secure($envExportFile);
    $names = env_key_names($envExportFile);
    if ($names === [] || $parsed === []) {
        throw new RuntimeException('El export no contiene pares KEY=VALUE válidos');
    }
    // Secretos del archivo para sanitizar mensajes (sólo valores >=8 chars).
    foreach ($parsed as $v) {
        if (is_string($v) && strlen($v) >= 8) {
            $secrets[] = $v;
        }
    }

    $plainSha = hash('sha256', $raw);
    $backup = encrypt_bytes_to_envelope(
        $raw,
        $workDir . '/config-backup.encrypted.json',
        $keyDir . '/config-backup-key-' . $runId . '.bin',
        'pallet-control-prod-config-backup-v1|' . $runId,
        $plainSha
    );
    unset($raw, $parsed);

    $manifest = [
        'run_id' => $runId,
        'created_at' => utc_now(),
        'source' => 'env export provided by operator (Render dashboard o equivalente autorizado)',
        'plaintext_sha256' => $plainSha,
        'plaintext_bytes' => $backup['plaintext_bytes'],
        'envelope' => 'config-backup.encrypted.json',
        'envelope_sha256' => $backup['sha256'],
        'key_file' => basename($backup['key_path']),
        'key_acl' => $backup['key_acl'],
        // Sólo NOMBRES: el inventario de nombres nunca sustituye al valor.
        // APP_KEY y demás secretos viajan dentro del sobre cifrado.
        'key_names' => $names,
        'key_count' => count($names),
        'custody_note' => 'valores recuperables sólo descifrando el sobre con su clave en custodia separada; incluye APP_KEY y credenciales necesarias para reconstruir el servicio',
        'key_dir_isolation' => $keyIsolation,
    ];
    write_json($workDir . '/config-backup-manifest.json', $manifest);
    log_event($workDir, 'config_backup_finished', ['run_id' => $runId, 'keys' => count($names)]);

    echo "OK run_id={$runId} config_keys=" . count($names) . " envelope=config-backup.encrypted.json\n";
    echo "clave en: {$keyDir} — los VALORES (incluido APP_KEY) sólo se recuperan descifrando el sobre\n";
    echo "recordatorio: eliminar el archivo de export en claro del equipo del operador\n";
} catch (Throwable $e) {
    $failure = $e;
}
if ($failure !== null) {
    fail_lab($workDir, $failure->getMessage(), $secrets);
}
