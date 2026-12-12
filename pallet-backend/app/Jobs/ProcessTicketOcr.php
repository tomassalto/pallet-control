<?php

namespace App\Jobs;

use App\Models\OrderTicketPhoto;
use App\Services\TicketOcrService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessTicketOcr implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /** @var array<int, int> */
    public array $backoff = [30];

    public int $timeout = 110;

    /**
     * @param int $photoId Foto de ticket a procesar.
     * @param string|null $attemptId UUID de generación del intento
     *                               (modelo nuevo). null = payload legado encolado por código
     *                               viejo: la escritura sólo procede si la fila sigue virgen.
     */
    public function __construct(
        public int $photoId,
        public ?string $attemptId = null,
    ) {}

    /**
     * Compatibilidad con payloads encolados por código viejo: su
     * serialización no incluye attemptId y unserialize() deja la
     * propiedad tipada sin inicializar (accederla lanzaría Error).
     * Se normaliza a null para que handle()/failed() la lean como
     * payload legado y la guarda de fila virgen decida.
     */
    public function __wakeup(): void
    {
        $this->attemptId ??= null;
    }

    /**
     * Despacho post-commit con degradación visible: si la cola falla,
     * el estado queda 'encolado' con updated_at fresco y el barrido
     * durable lo recupera al vencer el umbral. Nunca propaga la
     * excepción al flujo del request.
     */
    public static function dispatchSafely(int $photoId, ?string $attemptId): void
    {
        try {
            static::dispatch($photoId, $attemptId);
        } catch (Throwable $e) {
            Log::warning('OCR: dispatch del job falló; el barrido recuperará el intento', [
                'photo_id' => $photoId,
                'error' => $e::class,
            ]);
        }
    }

    public function handle(TicketOcrService $service): void
    {
        $photo = OrderTicketPhoto::find($this->photoId);
        if (! $photo) {
            Log::warning("ProcessTicketOcr: foto {$this->photoId} no encontrada.");

            return;
        }

        // Payload legado (sin UUID de generación): sólo procede si la
        // fila sigue virgen para el modelo nuevo. Si ya fue reclamada,
        // este job está superado: no gasta proveedor ni escribe.
        if ($this->attemptId === null) {
            if (! $this->legacyRowIsVirgin($photo)) {
                Log::info("ProcessTicketOcr legado omitido: la foto {$this->photoId} ya fue reclamada por el modelo nuevo.");

                return;
            }

            $service->processPhoto($photo, null);

            return;
        }

        // Claim atómico encolado→ejecutando: sólo un worker ejecuta el
        // intento vigente; duplicados y entregas tardías son no-op.
        if (! $service->claimAttempt($this->photoId, $this->attemptId)) {
            Log::info("ProcessTicketOcr: claim rechazado para foto {$this->photoId} (intento superado o ya procesado).");

            return;
        }

        try {
            $service->processPhoto($photo->fresh(), $this->attemptId);
        } catch (Throwable $e) {
            // Excepción no controlada con intentos restantes: devolver
            // el intento a 'encolado' conservando el UUID para que la
            // cola reintente. Si el intento ya no es vigente no tiene
            // sentido reintentar: se registra y el job termina.
            if ($service->releaseAttemptToQueued($this->photoId, $this->attemptId)) {
                throw $e;
            }

            Log::info("ProcessTicketOcr: intento {$this->attemptId} ya no es vigente tras el error; no se reintenta.", [
                'photo_id' => $this->photoId,
                'error' => $e::class,
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('ProcessTicketOcr agotó sus intentos de cola', [
            'photo_id' => $this->photoId,
            'attempt_id' => $this->attemptId,
            'error' => $e::class,
        ]);

        // Transición terminal 'fallido' condicionada: no pisa
        // generaciones posteriores ni resultados terminales (D-031).
        // Para payloads legados sólo escribe si la fila sigue virgen.
        app(TicketOcrService::class)->markAttemptExhausted($this->photoId, $this->attemptId);
    }

    /**
     * La fila es elegible para un payload legado sólo si el modelo
     * nuevo nunca la reclamó: sin estado persistido y sin resultado
     * terminal. Se evalúa sobre atributos crudos.
     */
    private function legacyRowIsVirgin(OrderTicketPhoto $photo): bool
    {
        return $photo->getRawOriginal('ocr_status') === null
            && $photo->getRawOriginal('ocr_processed_at') === null;
    }
}
