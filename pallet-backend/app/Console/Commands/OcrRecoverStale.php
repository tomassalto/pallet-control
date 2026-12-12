<?php

namespace App\Console\Commands;

use App\Services\OcrRecoveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Barrido durable de recuperación OCR (H-054/H-055): ejecuta una
 * pasada de OcrRecoveryService cada --interval segundos mientras el
 * servicio esté corriendo (supervisord). Umbral inicial 360 s y
 * máximo 3 recuperaciones por intención manual; ambos ajustables.
 *
 * Runner único: en PostgreSQL toma un advisory lock de sesión por
 * pasada — dos instancias sobre la misma cola nunca barren a la vez.
 * La exclusión real por candidato son además los locks de fila y el
 * UPDATE condicional del servicio.
 *
 * Control de activación cerrado por defecto (ocr.recovery_enabled):
 * con el control cerrado el comando no crea ni recupera intenciones;
 * los jobs ya encolados siguen su curso con normalidad.
 */
class OcrRecoverStale extends Command
{
    private const ADVISORY_LOCK_NAME = 'pallet-control-ocr-recover';

    protected $signature = 'ocr:recover-stale
                            {--limit=100 : Máximo de candidatos por pasada}
                            {--stale=360 : Segundos de antigüedad para considerar un intento abandonado}
                            {--max-recoveries=3 : Máximo de recuperaciones automáticas por intención manual}
                            {--watch : Ejecuta el barrido en loop continuo}
                            {--interval=60 : Segundos entre pasadas en modo watch}';

    protected $description = 'Recupera intentos OCR encolados/ejecutando abandonados (H-054/H-055).';

    public function handle(OcrRecoveryService $service): int
    {
        $enabled = $service->isEnabled();
        $this->logOperationalSignal('inicio', $enabled);

        if (! $enabled) {
            $this->warn('OCR recovery deshabilitado (ocr.recovery_enabled=false): sin nuevas intenciones ni recuperaciones del modelo nuevo.');
        }

        do {
            if ($enabled) {
                if (! $this->acquireRunnerLock()) {
                    $this->info('Otra instancia está ejecutando el barrido OCR; se omite esta pasada.');
                } else {
                    try {
                        $stats = $service->recoverStale(
                            (int) $this->option('limit'),
                            (int) $this->option('stale'),
                            (int) $this->option('max-recoveries'),
                        );

                        if (array_sum($stats) > 0) {
                            $this->info(sprintf(
                                'ocr:recover-stale scanned=%d redispatched=%d exhausted=%d skipped=%d failed=%d',
                                $stats['scanned'],
                                $stats['redispatched'],
                                $stats['exhausted'],
                                $stats['skipped'],
                                $stats['failed'],
                            ));
                            Log::info('ocr:recover-stale pasada', $stats);
                        }
                    } finally {
                        $this->releaseRunnerLock();
                    }
                }
            }

            if (! $this->option('watch')) {
                break;
            }

            sleep(max(1, (int) $this->option('interval')));
        } while (true);

        return self::SUCCESS;
    }

    /**
     * Advisory lock de sesión de PostgreSQL: exclusión compartida entre
     * instancias que usan la misma cola (misma base). En otros drivers
     * la exclusión real son los locks de fila del servicio.
     */
    private function acquireRunnerLock(): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return true;
        }

        $row = DB::selectOne(
            'SELECT pg_try_advisory_lock(hashtext(?)) AS locked',
            [self::ADVISORY_LOCK_NAME],
        );

        return (bool) ($row->locked ?? false);
    }

    private function releaseRunnerLock(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::select('SELECT pg_advisory_unlock(hashtext(?))', [self::ADVISORY_LOCK_NAME]);
    }

    /**
     * Señal operativa saneada para correlacionar instancia, SHA y
     * activación (D9): sólo escalares, nunca entorno completo,
     * secretos ni payloads. La identidad de instancia es
     * RENDER_INSTANCE_ID en Render; fuera de Render se reporta el
     * host con prefijo 'local:' para distinguir el fallback — un
     * fallback local no acredita la topología de D9.
     */
    private function logOperationalSignal(string $phase, bool $enabled): void
    {
        $renderInstanceId = $this->envValue('RENDER_INSTANCE_ID');

        Log::info('ocr:recover-stale', [
            'phase' => $phase,
            'render_instance_id' => $renderInstanceId,
            'instance' => $renderInstanceId ?? 'local:' . (gethostname() ?: 'desconocido'),
            'git_sha' => $this->gitSha(),
            'recovery_enabled' => $enabled,
        ]);
    }

    private function gitSha(): string
    {
        $sha = $this->envValue('RENDER_GIT_COMMIT')
            ?? $this->envValue('APP_GIT_SHA')
            ?? $this->envValue('GIT_COMMIT');

        return $sha !== null ? substr($sha, 0, 12) : 'desconocido';
    }

    private function envValue(string $key): ?string
    {
        $value = getenv($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
