<?php

namespace Tests\Feature\Ocr;

use App\Models\OrderTicketPhoto;
use App\Services\TicketOcrService;

/**
 * Doble de TicketOcrService para las pruebas del modelo OCR:
 * extractEans devuelve un resultado prefijado (sin proveedor real) y
 * processPhoto cuenta invocaciones y el attempt_id recibido. El resto
 * de la maquinaria (guardas, locks, transiciones) es la real.
 */
class FakeTicketOcrService extends TicketOcrService
{
    public int $processCalls = 0;

    public ?string $lastAttemptId = null;

    /** @var array<string, mixed>|null */
    public ?array $extractResult = [
        'engine' => 'fake',
        'img_w' => 100,
        'img_h' => 100,
        'eans' => [],
    ];

    public bool $throwOnProcess = false;

    public function processPhoto(OrderTicketPhoto $photo, ?string $attemptId = null, ?callable $logCallback = null): bool
    {
        $this->processCalls++;
        $this->lastAttemptId = $attemptId;

        if ($this->throwOnProcess) {
            throw new \RuntimeException('falla simulada del proceso OCR');
        }

        return parent::processPhoto($photo, $attemptId, $logCallback);
    }

    public function extractEans(string $imagePath, ?callable $log = null): ?array
    {
        return $this->extractResult;
    }
}
