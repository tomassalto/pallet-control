<?php

namespace Tests\Feature\Ocr;

use App\Jobs\ProcessTicketOcr;
use App\Models\Order;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Services\FinalizationService;
use App\Services\TicketOcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Job ProcessTicketOcr del modelo nuevo (H-054/H-055): claim atómico,
 * generacion por UUID, payloads legados con guarda de fila virgen,
 * release/failed() condicionados y proveedor simulado (sin OCR real).
 */
class ProcessTicketOcrJobTest extends TestCase
{
    use RefreshDatabase;

    private FakeTicketOcrService $fake;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.default' => 'public']);
        Storage::fake('public');
        config(['ocr.recovery_enabled' => true]);

        $this->fake = new FakeTicketOcrService(app(FinalizationService::class));
        $this->app->instance(TicketOcrService::class, $this->fake);
    }

    /** @return array{0: Order, 1: OrderTicket, 2: OrderTicketPhoto} */
    private function orderConTicketPhoto(array $photoAttrs = [], array $orderAttrs = []): array
    {
        $order = Order::factory()->create($orderAttrs);
        $ticket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-1']);
        $photo = OrderTicketPhoto::create(array_merge([
            'ticket_id' => $ticket->id,
            'path' => "orders/{$order->id}/tickets/{$ticket->id}/foto.webp",
            'original_name' => 'foto.webp',
        ], $photoAttrs));

        return [$order, $ticket, $photo];
    }

    private function conImagen(OrderTicketPhoto $photo): void
    {
        Storage::disk('public')->put($photo->path, 'imagen-ficticia');
    }

    private function intento(string $attemptId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', string $status = 'encolado'): array
    {
        return [
            'ocr_status' => $status,
            'ocr_attempt_id' => $attemptId,
            'ocr_recovery_count' => 0,
        ];
    }

    public function test_job_nuevo_reclama_ejecuta_y_completa_aun_con_cero_eans(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento(status: 'encolado'));
        $this->conImagen($photo);
        $this->fake->extractResult = ['engine' => 'fake', 'img_w' => 10, 'img_h' => 10, 'eans' => []];

        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        $this->assertSame(1, $this->fake->processCalls);
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $this->fake->lastAttemptId);

        $fresh = $photo->fresh();
        $this->assertSame('completado', $fresh->getRawOriginal('ocr_status'));
        $this->assertNotNull($fresh->ocr_processed_at);
        $this->assertNotNull($fresh->ocr_data);
        $this->assertSame([], $fresh->ocr_data['eans']);
        $this->assertNull($fresh->ocr_error);
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $fresh->ocr_attempt_id);
    }

    public function test_job_nuevo_proveedor_fallido_deja_fallido_reintentable(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento());
        $this->conImagen($photo);
        $this->fake->extractResult = null;

        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        $fresh = $photo->fresh();
        $this->assertSame('fallido', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('provider_unavailable', $fresh->ocr_error);
        $this->assertNull($fresh->ocr_processed_at);
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $fresh->ocr_attempt_id);
    }

    public function test_job_nuevo_proveedor_no_configurado_deja_codigo_saneado(): void
    {
        config(['ocr.provider' => 'azure', 'ocr.azure.endpoint' => '', 'ocr.azure.key' => '']);
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento());
        $this->conImagen($photo);
        $this->fake->extractResult = null;

        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        $fresh = $photo->fresh();
        $this->assertSame('fallido', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('provider_not_configured', $fresh->ocr_error);
    }

    public function test_job_nuevo_imagen_ausente_deja_fallido_image_missing(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento());
        // Sin Storage::put: el archivo no existe en el disco fake.
        $this->fake->extractResult = ['engine' => 'fake', 'eans' => []];

        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        $fresh = $photo->fresh();
        $this->assertSame('fallido', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('image_missing', $fresh->ocr_error);
        $this->assertNull($fresh->ocr_processed_at);
    }

    public function test_job_attempt_superado_es_noop_sin_gastar_proveedor(): void
    {
        // La fila fue regenerada por el barrido con el intento B.
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'));
        $this->conImagen($photo);

        // Llega tarde el job del intento A.
        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        $this->assertSame(0, $this->fake->processCalls);
        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $fresh->ocr_attempt_id);
    }

    public function test_job_dos_entregas_del_mismo_intento_procesan_una_sola_vez(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento());
        $this->conImagen($photo);

        $job = new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $job->handle($this->fake);
        $job->handle($this->fake);

        $this->assertSame(1, $this->fake->processCalls);
        $this->assertSame('completado', $photo->fresh()->getRawOriginal('ocr_status'));
    }

    public function test_job_legado_en_fila_virgen_conserva_semantica_previa(): void
    {
        // Payload sin UUID (código viejo) sobre fila virgen: escribe los
        // campos históricos y processed_at también ante fallo del
        // proveedor — igual que el worker anterior.
        [$order, $ticket, $photo] = $this->orderConTicketPhoto();
        $this->conImagen($photo);
        $this->fake->extractResult = null;

        (new ProcessTicketOcr($photo->id))->handle($this->fake);

        $this->assertSame(1, $this->fake->processCalls);
        $this->assertNull($this->fake->lastAttemptId);

        $fresh = $photo->fresh();
        $this->assertNull($fresh->getRawOriginal('ocr_status'));
        $this->assertNotNull($fresh->ocr_processed_at);
        $this->assertSame('completado', $fresh->ocr_status); // efectivo
    }

    public function test_job_legado_no_opera_sobre_fila_ya_reclamada(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento());
        $this->conImagen($photo);

        (new ProcessTicketOcr($photo->id))->handle($this->fake);

        $this->assertSame(0, $this->fake->processCalls);
        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertNull($fresh->ocr_processed_at);
    }

    public function test_job_excepcion_devuelve_el_intento_a_encolado_con_mismo_uuid(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento());
        $this->conImagen($photo);
        $this->fake->throwOnProcess = true;

        try {
            (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);
            $this->fail('El job debió propagar la excepción para que la cola reintente.');
        } catch (RuntimeException) {
            // Esperado: la cola lo reintenta.
        }

        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $fresh->ocr_attempt_id);

        // La entrega de reintento completa con el mismo UUID.
        $this->fake->throwOnProcess = false;
        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        $this->assertSame('completado', $photo->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame(2, $this->fake->processCalls);
    }

    public function test_failed_marca_fallido_solo_si_el_intento_sigue_vigente(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento(status: 'ejecutando'));

        // Intento superado: no pisa la generación nueva.
        (new ProcessTicketOcr($photo->id, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'))->failed(new RuntimeException('x'));
        $this->assertSame('ejecutando', $photo->fresh()->getRawOriginal('ocr_status'));

        // Intento vigente: transición terminal 'fallido' saneada.
        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->failed(new RuntimeException('x'));
        $fresh = $photo->fresh();
        $this->assertSame('fallido', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('job_exhausted', $fresh->ocr_error);
        $this->assertNull($fresh->ocr_processed_at);
    }

    public function test_failed_legado_solo_escribe_sobre_fila_virgen(): void
    {
        [$orderA, $ticketA, $photoA] = $this->orderConTicketPhoto();
        (new ProcessTicketOcr($photoA->id))->failed(new RuntimeException('x'));
        $this->assertSame('fallido', $photoA->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame('job_exhausted', $photoA->fresh()->ocr_error);

        // Fila ya reclamada por el modelo nuevo: el legado no escribe.
        [$orderB, $ticketB, $photoB] = $this->orderConTicketPhoto($this->intento());
        (new ProcessTicketOcr($photoB->id))->failed(new RuntimeException('x'));
        $this->assertSame('encolado', $photoB->fresh()->getRawOriginal('ocr_status'));
    }

    public function test_escrituras_tardias_y_logs_incrementales_no_pisan_terminales_ni_otra_generacion(): void
    {
        // Resultado terminal: ninguna escritura (ni logs) lo pisa.
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'completado',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_processed_at' => now(),
            'ocr_log' => 'log previo',
        ]);

        $resultado = $this->fake->writePhotoGuarded(
            $photo,
            'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            fn (OrderTicketPhoto $locked) => $locked->update(['ocr_log' => 'pisado']),
        );
        $this->assertSame(TicketOcrService::WRITE_GUARD_FAILED, $resultado);
        $this->assertSame('log previo', $photo->fresh()->ocr_log);

        // Otra generación vigente: el intento viejo tampoco escribe.
        [$order2, $ticket2, $photo2] = $this->orderConTicketPhoto($this->intento('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'ejecutando'));
        $resultado = $this->fake->writePhotoGuarded(
            $photo2,
            'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            fn (OrderTicketPhoto $locked) => $locked->update(['ocr_log' => 'pisado']),
        );
        $this->assertSame(TicketOcrService::WRITE_GUARD_FAILED, $resultado);
        $this->assertNull($photo2->fresh()->ocr_log);

        // El intento vigente sí escribe.
        $resultado = $this->fake->writePhotoGuarded(
            $photo2,
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            fn (OrderTicketPhoto $locked) => $locked->update(['ocr_log' => 'ok']),
        );
        $this->assertSame(TicketOcrService::WRITE_WRITTEN, $resultado);
        $this->assertSame('ok', $photo2->fresh()->ocr_log);
    }

    public function test_payload_legado_serializado_sin_attemptid_recorre_handle_y_failed(): void
    {
        // Payload tal como lo encoló el código viejo: sólo photoId, sin
        // attemptId. unserialize() no ejecuta el constructor y la
        // propiedad tipada quedaría sin inicializar sin la normalización.
        $clase = ProcessTicketOcr::class;
        $payloadDe = fn (int $photoId): string => 'O:' . strlen($clase) . ':"' . $clase . '":1:{s:7:"photoId";i:' . $photoId . ';}';

        // Fila virgen + handle(): procesa con semántica legada.
        [$order, $ticket, $photo] = $this->orderConTicketPhoto();
        $this->conImagen($photo);
        $this->fake->extractResult = ['engine' => 'fake', 'eans' => []];

        $job = unserialize($payloadDe($photo->id));
        $this->assertNull($job->attemptId);
        $job->handle($this->fake);

        $this->assertSame(1, $this->fake->processCalls);
        $this->assertNull($this->fake->lastAttemptId);
        $this->assertNotNull($photo->fresh()->ocr_processed_at);

        // Fila reclamada por el modelo nuevo + handle(): no-op total.
        [$order2, $ticket2, $photo2] = $this->orderConTicketPhoto($this->intento());
        $this->conImagen($photo2);
        $callsAntes = $this->fake->processCalls;

        $job2 = unserialize($payloadDe($photo2->id));
        $this->assertNull($job2->attemptId);
        $job2->handle($this->fake);

        $this->assertSame($callsAntes, $this->fake->processCalls);
        $fresh2 = $photo2->fresh();
        $this->assertSame('encolado', $fresh2->getRawOriginal('ocr_status'));
        $this->assertNull($fresh2->ocr_processed_at);

        // failed() sobre fila virgen escribe 'fallido' legado; sobre
        // fila reclamada no escribe nada.
        [$order3, $ticket3, $photo3] = $this->orderConTicketPhoto();
        $job3 = unserialize($payloadDe($photo3->id));
        $job3->failed(new RuntimeException('x'));
        $fresh3 = $photo3->fresh();
        $this->assertSame('fallido', $fresh3->getRawOriginal('ocr_status'));
        $this->assertSame('job_exhausted', $fresh3->ocr_error);

        $job4 = unserialize($payloadDe($photo2->id));
        $job4->failed(new RuntimeException('x'));
        $this->assertSame('encolado', $photo2->fresh()->getRawOriginal('ocr_status'));
        $this->assertNull($photo2->fresh()->ocr_error);
    }

    public function test_transiciones_del_job_no_escriben_sobre_pedido_done(): void
    {
        // D-031: sobre un pedido finalizado ninguna transición del job
        // (claim, release, failed — modelo nuevo y legado) escribe ni
        // un campo ni un timestamp de la foto.
        [$order, $ticket, $photo] = $this->orderConTicketPhoto(
            $this->intento(status: 'ejecutando'),
            ['status' => 'done'],
        );
        $this->conImagen($photo);
        $antes = $photo->fresh()->getAttributes();

        $this->assertFalse($this->fake->claimAttempt($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'));
        $this->assertFalse($this->fake->releaseAttemptToQueued($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'));
        $this->fake->markAttemptExhausted($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->failed(new RuntimeException('x'));
        (new ProcessTicketOcr($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->handle($this->fake);

        // El claim fue rechazado por el pedido done: processPhoto
        // nunca se invoca ni se gasta proveedor.
        $this->assertSame(0, $this->fake->processCalls);
        $this->assertSame($antes, $photo->fresh()->getAttributes());

        // Legado sobre done: la fila virgen tampoco se toca. handle()
        // sí entra a processPhoto (guarda legada), pero la autoridad
        // del pedido lo aborta antes del proveedor y de toda escritura.
        [$order2, $ticket2, $photo2] = $this->orderConTicketPhoto([], ['status' => 'done']);
        $this->conImagen($photo2);
        $antes2 = $photo2->fresh()->getAttributes();

        $this->fake->markAttemptExhausted($photo2->id, null);
        (new ProcessTicketOcr($photo2->id))->failed(new RuntimeException('x'));
        (new ProcessTicketOcr($photo2->id))->handle($this->fake);

        $this->assertSame(1, $this->fake->processCalls);
        $this->assertSame($antes2, $photo2->fresh()->getAttributes());
        $this->assertNull($photo2->fresh()->getRawOriginal('ocr_status'));
        $this->assertNull($photo2->fresh()->ocr_processed_at);
    }

    public function test_release_no_pisa_generacion_posterior_ni_terminal(): void
    {
        [$order, $ticket, $photo] = $this->orderConTicketPhoto($this->intento('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'ejecutando'));

        // El intento A ya no existe: release es no-op.
        $this->assertFalse($this->fake->releaseAttemptToQueued($photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'));
        $this->assertSame('ejecutando', $photo->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $photo->fresh()->ocr_attempt_id);

        // El intento vigente sí vuelve a encolado conservando UUID.
        $this->assertTrue($this->fake->releaseAttemptToQueued($photo->id, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'));
        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $fresh->ocr_attempt_id);
    }
}
