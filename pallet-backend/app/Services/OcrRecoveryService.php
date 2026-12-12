<?php

namespace App\Services;

use App\Helpers\ActivityLogger;
use App\Jobs\ProcessTicketOcr;
use App\Models\OrderTicketPhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Barrido durable de recuperación OCR (H-054/H-055).
 *
 * Recupera intentos que quedaron en 'encolado' o 'ejecutando' más allá
 * del umbral de antigüedad (dispatch perdido, worker caído, timeout de
 * cola). Trabaja sobre el estado durable de la foto, nunca sobre la
 * cola: un intento 'encolado' conserva su UUID de generación y uno
 * 'ejecutando' recibe uno nuevo — en ambos casos el contador durable
 * de recuperaciones avanza y nunca se reinicia por rotación.
 *
 * Exclusión: cada candidato se procesa en su propia transacción con
 * lock del pedido FOR SHARE y de la foto FOR UPDATE, y la transición
 * es un UPDATE condicional re-verificado bajo lock. Dos instancias
 * concurrentas sobre la misma cola se serializan por fila; el comando
 * añade además un advisory lock de PostgreSQL como runner único.
 *
 * El control de activación (ocr.recovery_enabled) está cerrado por
 * defecto: sin él este servicio no crea ni recupera nada.
 */
class OcrRecoveryService
{
    public function __construct(
        private readonly FinalizationService $finalizationService,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('ocr.recovery_enabled', false);
    }

    /**
     * Una pasada del barrido.
     *
     * @return array{scanned:int, redispatched:int, exhausted:int, skipped:int, failed:int}
     */
    public function recoverStale(int $limit = 100, int $staleSeconds = 360, int $maxRecoveries = 3): array
    {
        $stats = ['scanned' => 0, 'redispatched' => 0, 'exhausted' => 0, 'skipped' => 0, 'failed' => 0];

        if (! $this->isEnabled()) {
            return $stats;
        }

        $cutoff = now()->subSeconds($staleSeconds);

        // Candidatos: intentos activos sin resultado terminal, sobre
        // pedidos no finalizados (D-031: el barrido excluye 'done'; la
        // autoridad se revalida bajo lock por candidato). La selección
        // es un snapshot: cada candidato se re-verifica completo con la
        // fila bloqueada dentro de su transacción.
        $candidates = DB::table('order_ticket_photos')
            ->join('order_tickets', 'order_tickets.id', '=', 'order_ticket_photos.ticket_id')
            ->join('orders', 'orders.id', '=', 'order_tickets.order_id')
            ->whereIn('order_ticket_photos.ocr_status', [
                OrderTicketPhoto::OCR_QUEUED,
                OrderTicketPhoto::OCR_RUNNING,
            ])
            ->whereNull('order_ticket_photos.ocr_processed_at')
            ->where('order_ticket_photos.updated_at', '<', $cutoff)
            ->where(function ($query) {
                $query->where('orders.status', '!=', 'done')
                    ->orWhereNull('orders.status');
            })
            ->orderBy('order_ticket_photos.updated_at')
            ->limit($limit)
            ->get(['order_ticket_photos.id', 'orders.id as sweep_order_id'])
            ->all();

        /** @var array<int, array{0:int, 1:string}> $dispatches */
        $dispatches = [];

        foreach ($candidates as $candidate) {
            $stats['scanned']++;
            $photoId = (int) $candidate->id;

            try {
                $outcome = DB::transaction(function () use ($candidate, $photoId, $cutoff, $maxRecoveries, &$dispatches): string {
                    $orderId = (int) $candidate->sweep_order_id;

                    // Autoridad del pedido: relectura bajo FOR SHARE;
                    // si está done o no existe, no se toca la foto.
                    $lockedOrder = $this->finalizationService->lockOrderForWrite($orderId);
                    if (is_array($lockedOrder)) {
                        return 'skipped';
                    }

                    $locked = OrderTicketPhoto::query()->lockForUpdate()->find($photoId);
                    if (! $locked) {
                        return 'skipped';
                    }

                    // Re-verificación completa con la fila bloqueada:
                    // estado vigente, sin terminal, antigüedad real y
                    // pertenencia al pedido bloqueado.
                    $rawStatus = $locked->getRawOriginal('ocr_status');
                    if (! in_array($rawStatus, [OrderTicketPhoto::OCR_QUEUED, OrderTicketPhoto::OCR_RUNNING], true)
                        || $locked->getRawOriginal('ocr_processed_at') !== null
                        || $locked->updated_at === null
                        || ! $locked->updated_at->lt($cutoff)) {
                        return 'skipped';
                    }

                    if ((int) $locked->ticket?->order_id !== $orderId) {
                        return 'skipped';
                    }

                    if ((int) $locked->ocr_recovery_count >= $maxRecoveries) {
                        // Agotamiento durable y visible: 'fallido' con
                        // código saneado; una nueva intención manual lo
                        // reinicia.
                        $locked->update([
                            'ocr_status' => OrderTicketPhoto::OCR_FAILED,
                            'ocr_error' => 'recovery_exhausted',
                        ]);

                        ActivityLogger::log(
                            action: 'order_ticket_ocr_recovery_exhausted',
                            entityType: 'order_ticket_photo',
                            entityId: $locked->id,
                            description: "OCR: recuperaciones automáticas agotadas para foto del pedido (intento {$locked->ocr_attempt_id})",
                            newValues: [
                                'photo_id' => $locked->id,
                                'ocr_attempt_id' => $locked->ocr_attempt_id,
                                'ocr_recovery_count' => $locked->ocr_recovery_count,
                            ],
                            orderId: $orderId,
                        );

                        Log::warning('ocr-recover: recuperaciones agotadas', [
                            'photo_id' => $locked->id,
                            'recovery_count' => $locked->ocr_recovery_count,
                        ]);

                        return 'exhausted';
                    }

                    // 'ejecutando' stale recibe UUID nuevo (el worker
                    // viejo ya no puede escribir: su guarda exige el
                    // intento anterior); 'encolado' conserva el suyo.
                    // La rotación NO reinicia el presupuesto.
                    $newAttempt = ($rawStatus === OrderTicketPhoto::OCR_RUNNING || $locked->ocr_attempt_id === null)
                        ? (string) Str::uuid()
                        : (string) $locked->ocr_attempt_id;

                    // UPDATE condicional: re-verifica estado, ausencia de
                    // terminal, presupuesto y antigüedad en la misma
                    // sentencia atómica.
                    $affected = OrderTicketPhoto::query()
                        ->whereKey($locked->id)
                        ->where('ocr_status', $rawStatus)
                        ->whereNull('ocr_processed_at')
                        ->where('ocr_recovery_count', '<', $maxRecoveries)
                        ->where('updated_at', '<', $cutoff)
                        ->update($rawStatus === OrderTicketPhoto::OCR_RUNNING
                            ? [
                                'ocr_status' => OrderTicketPhoto::OCR_QUEUED,
                                'ocr_attempt_id' => $newAttempt,
                                'ocr_recovery_count' => DB::raw('ocr_recovery_count + 1'),
                            ]
                            : ['ocr_recovery_count' => DB::raw('ocr_recovery_count + 1')]);

                    if ($affected !== 1) {
                        return 'skipped';
                    }

                    ActivityLogger::log(
                        action: 'order_ticket_ocr_recovered',
                        entityType: 'order_ticket_photo',
                        entityId: $locked->id,
                        description: "OCR: reintento automático de foto del pedido (intento {$newAttempt})",
                        newValues: [
                            'photo_id' => $locked->id,
                            'ocr_attempt_id' => $newAttempt,
                            'from_status' => $rawStatus,
                        ],
                        orderId: $orderId,
                    );

                    $dispatches[] = [$locked->id, $newAttempt];

                    return 'redispatched';
                });

                $stats[match ($outcome) {
                    'redispatched' => 'redispatched',
                    'exhausted' => 'exhausted',
                    default => 'skipped',
                }]++;
            } catch (Throwable $e) {
                $stats['failed']++;
                Log::warning('ocr-recover: candidato falló', [
                    'photo_id' => $photoId,
                    'error' => $e::class,
                ]);
            }
        }

        // Dispatch post-commit de cada intento redisparado: si la cola
        // falla, el estado queda 'encolado' con updated_at fresco y el
        // próximo barrido lo retoma al vencer el umbral.
        foreach ($dispatches as [$photoId, $attemptId]) {
            ProcessTicketOcr::dispatchSafely($photoId, $attemptId);
        }

        return $stats;
    }
}
