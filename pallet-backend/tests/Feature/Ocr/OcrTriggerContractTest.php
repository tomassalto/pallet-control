<?php

namespace Tests\Feature\Ocr;

use App\Jobs\ProcessTicketOcr;
use App\Models\Order;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Contrato HTTP de trigger-ocr / ocr-status del modelo nuevo
 * (H-054/H-055): cinco estados efectivos, 200 idempotente en curso,
 * 409 terminal/autoridad, 503 con activación cerrada, 404/429 intactos.
 */
class OcrTriggerContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.default' => 'public']);
        Storage::fake('public');
        config(['ocr.recovery_enabled' => true]);
    }

    /** @return array{0: Order, 1: OrderTicket, 2: OrderTicketPhoto} */
    private function orderConTicketPhoto(array $photoAttrs = [], string $orderStatus = 'open'): array
    {
        $order = Order::factory()->create(['status' => $orderStatus]);
        $ticket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-1']);
        $photo = OrderTicketPhoto::create(array_merge([
            'ticket_id' => $ticket->id,
            'path' => "orders/{$order->id}/tickets/{$ticket->id}/foto.webp",
            'original_name' => 'foto.webp',
        ], $photoAttrs));

        return [$order, $ticket, $photo];
    }

    private function url(Order $order, OrderTicket $ticket, OrderTicketPhoto $photo, string $action): string
    {
        return "/api/v1/orders/{$order->id}/tickets/{$ticket->id}/photos/{$photo->id}/{$action}";
    }

    private function user(): User
    {
        return User::factory()->withRole()->create();
    }

    public function test_trigger_desde_pendiente_crea_intento_encolado_y_despacha_un_solo_job(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto();

        $this->actingAs($this->user())
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertOk()
            ->assertJsonPath('message', 'OCR iniciado')
            ->assertJsonPath('ocr_status', 'encolado')
            ->assertJsonPath('already_queued', false);

        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertNotNull($fresh->ocr_attempt_id);
        $this->assertSame(0, $fresh->ocr_recovery_count);
        $this->assertNull($fresh->ocr_error);
        $this->assertStringContainsString('Escaneo encolado', (string) $fresh->ocr_log);

        Queue::assertPushed(ProcessTicketOcr::class, 1);
        Queue::assertPushed(
            ProcessTicketOcr::class,
            fn (ProcessTicketOcr $job) => $job->photoId === $photo->id
                && $job->attemptId === $fresh->ocr_attempt_id,
        );
    }

    public function test_trigger_repetido_sobre_encolado_es_idempotente_sin_nuevo_job(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto();
        $user = $this->user();

        $this->actingAs($user)
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertOk()
            ->assertJsonPath('already_queued', false);

        $attemptId = $photo->fresh()->ocr_attempt_id;

        $this->actingAs($user)
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertOk()
            ->assertJsonPath('message', 'OCR ya en curso')
            ->assertJsonPath('ocr_status', 'encolado')
            ->assertJsonPath('already_queued', true);

        $fresh = $photo->fresh();
        $this->assertSame($attemptId, $fresh->ocr_attempt_id);
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));

        Queue::assertPushed(ProcessTicketOcr::class, 1);
    }

    public function test_trigger_sobre_ejecutando_devuelve_estado_real_sin_trabajo_nuevo(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => '11111111-1111-4111-8111-111111111111',
            'ocr_recovery_count' => 1,
        ]);

        $this->actingAs($this->user())
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertOk()
            ->assertJsonPath('ocr_status', 'ejecutando')
            ->assertJsonPath('already_queued', true);

        $fresh = $photo->fresh();
        $this->assertSame('ejecutando', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('11111111-1111-4111-8111-111111111111', $fresh->ocr_attempt_id);
        $this->assertSame(1, $fresh->ocr_recovery_count);

        Queue::assertNothingPushed();
    }

    public function test_trigger_foto_completada_devuelve_409_incluso_en_fila_legada_ambigua(): void
    {
        Queue::fake();
        $user = $this->user();

        // Completado del modelo nuevo.
        [$orderA, $ticketA, $photoA] = $this->orderConTicketPhoto([
            'ocr_status' => 'completado',
            'ocr_attempt_id' => '22222222-2222-4222-8222-222222222222',
            'ocr_processed_at' => now(),
            'ocr_data' => ['eans' => []],
        ]);

        // Legado ambiguo: processed_at informado con ocr_data NULL y sin
        // estado nuevo — el estado efectivo lo lee como completado.
        [$orderB, $ticketB, $photoB] = $this->orderConTicketPhoto([
            'ocr_processed_at' => now(),
            'ocr_data' => null,
        ]);

        $this->actingAs($user)
            ->postJson($this->url($orderA, $ticketA, $photoA, 'trigger-ocr'))
            ->assertConflict()
            ->assertJsonPath('message', 'Esta foto ya fue escaneada anteriormente.')
            ->assertJsonPath('ocr_status', 'completado');

        $this->actingAs($user)
            ->postJson($this->url($orderB, $ticketB, $photoB, 'trigger-ocr'))
            ->assertConflict()
            ->assertJsonPath('ocr_status', 'completado');

        Queue::assertNothingPushed();
    }

    public function test_trigger_fallido_crea_nuevo_intento_y_reinicia_presupuesto(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'fallido',
            'ocr_attempt_id' => '33333333-3333-4333-8333-333333333333',
            'ocr_error' => 'provider_unavailable',
            'ocr_recovery_count' => 3,
        ]);

        $this->actingAs($this->user())
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertOk()
            ->assertJsonPath('ocr_status', 'encolado');

        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertNotSame('33333333-3333-4333-8333-333333333333', $fresh->ocr_attempt_id);
        $this->assertSame(0, $fresh->ocr_recovery_count);
        $this->assertNull($fresh->ocr_error);

        Queue::assertPushed(ProcessTicketOcr::class, 1);
    }

    public function test_trigger_pedido_done_devuelve_409_aun_con_activacion_abierta(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([], 'done');

        $this->actingAs($this->user())
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertConflict()
            ->assertJsonPath('message', 'El pedido está finalizado. Reabrilo antes de modificarlo.');

        $this->assertNull($photo->fresh()->getRawOriginal('ocr_status'));
        Queue::assertNothingPushed();
    }

    public function test_trigger_devuelve_503_cuando_el_control_de_activacion_esta_cerrado(): void
    {
        config(['ocr.recovery_enabled' => false]);
        Queue::fake();
        $user = $this->user();

        // Nueva intención desde pendiente: bloqueada, estado intacto.
        [$orderA, $ticketA, $photoA] = $this->orderConTicketPhoto();
        $this->actingAs($user)
            ->postJson($this->url($orderA, $ticketA, $photoA, 'trigger-ocr'))
            ->assertStatus(503)
            ->assertJsonPath('message', 'El escaneo OCR no está habilitado en este entorno.')
            ->assertJsonPath('ocr_status', 'pendiente');

        $freshA = $photoA->fresh();
        $this->assertNull($freshA->getRawOriginal('ocr_status'));
        $this->assertNull($freshA->ocr_attempt_id);

        // Desde fallido: también bloqueado.
        [$orderB, $ticketB, $photoB] = $this->orderConTicketPhoto([
            'ocr_status' => 'fallido',
            'ocr_attempt_id' => '44444444-4444-4444-8444-444444444444',
            'ocr_error' => 'provider_unavailable',
        ]);
        $this->actingAs($user)
            ->postJson($this->url($orderB, $ticketB, $photoB, 'trigger-ocr'))
            ->assertStatus(503)
            ->assertJsonPath('ocr_status', 'fallido');

        // En curso: respuesta idempotente real, sin trabajo nuevo.
        [$orderC, $ticketC, $photoC] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => '55555555-5555-4555-8555-555555555555',
        ]);
        $this->actingAs($user)
            ->postJson($this->url($orderC, $ticketC, $photoC, 'trigger-ocr'))
            ->assertOk()
            ->assertJsonPath('already_queued', true)
            ->assertJsonPath('ocr_status', 'encolado');

        // Completado: conflicto preservado, no un 503.
        [$orderD, $ticketD, $photoD] = $this->orderConTicketPhoto([
            'ocr_processed_at' => now(),
        ]);
        $this->actingAs($user)
            ->postJson($this->url($orderD, $ticketD, $photoD, 'trigger-ocr'))
            ->assertConflict();

        Queue::assertNothingPushed();
    }

    public function test_trigger_respeta_404_de_pertenencia_y_429_de_throttle(): void
    {
        Queue::fake();
        config(['ocr.recovery_enabled' => true]);
        [$order, $ticket, $photo] = $this->orderConTicketPhoto();
        $user = $this->user();

        // Foto de otro ticket/pedido: 404 antes que cualquier lógica OCR.
        $otherTicket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-2']);
        $this->actingAs($user)
            ->postJson("/api/v1/orders/{$order->id}/tickets/{$otherTicket->id}/photos/{$photo->id}/trigger-ocr")
            ->assertNotFound();

        // Throttle 10/min por ruta+usuario: el 404 anterior ya consumió
        // uno, así que caben 9 respuestas más antes del 429.
        for ($i = 0; $i < 9; $i++) {
            // Estado idempotente para no acumular jobs: forzamos 'encolado'.
            $photo->update([
                'ocr_status' => 'encolado',
                'ocr_attempt_id' => '66666666-6666-4666-8666-666666666666',
            ]);
            $this->actingAs($user)
                ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
                ->assertOk();
        }

        $this->actingAs($user)
            ->postJson($this->url($order, $ticket, $photo, 'trigger-ocr'))
            ->assertStatus(429);
    }

    public function test_ocr_status_expone_estado_efectivo_y_campos_nuevos(): void
    {
        $user = $this->user();

        // Virgen: efectivo 'pendiente', sin intento ni error.
        [$orderA, $ticketA, $photoA] = $this->orderConTicketPhoto();
        $this->actingAs($user)
            ->getJson($this->url($orderA, $ticketA, $photoA, 'ocr-status'))
            ->assertOk()
            ->assertJsonPath('ocr_status', 'pendiente')
            ->assertJsonPath('ocr_attempt_id', null)
            ->assertJsonPath('ocr_error', null)
            ->assertJsonPath('ocr_eans_count', 0);

        // Legado con processed_at: efectivo 'completado' aunque no haya
        // estado nuevo persistido.
        [$orderB, $ticketB, $photoB] = $this->orderConTicketPhoto([
            'ocr_processed_at' => now(),
        ]);
        $this->actingAs($user)
            ->getJson($this->url($orderB, $ticketB, $photoB, 'ocr-status'))
            ->assertOk()
            ->assertJsonPath('ocr_status', 'completado');

        // Intento nuevo: estado, UUID y error saneado expuestos.
        [$orderC, $ticketC, $photoC] = $this->orderConTicketPhoto([
            'ocr_status' => 'fallido',
            'ocr_attempt_id' => '77777777-7777-4777-8777-777777777777',
            'ocr_error' => 'provider_unavailable',
        ]);
        $this->actingAs($user)
            ->getJson($this->url($orderC, $ticketC, $photoC, 'ocr-status'))
            ->assertOk()
            ->assertJsonPath('ocr_status', 'fallido')
            ->assertJsonPath('ocr_attempt_id', '77777777-7777-4777-8777-777777777777')
            ->assertJsonPath('ocr_error', 'provider_unavailable');
    }
}
