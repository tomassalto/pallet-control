<?php

namespace Tests\Feature\Ocr;

use App\Jobs\ProcessTicketOcr;
use App\Models\Order;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Models\User;
use App\Services\OcrRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Barrido durable de recuperación OCR (H-054/H-055): umbral de
 * antigüedad, conservación/rotación de UUID, presupuesto durable,
 * autoridad del pedido (done/reapertura), activación cerrada y
 * señales saneadas. Proveedor simulado y cola fake: sin OCR real.
 */
class OcrRecoverySweepTest extends TestCase
{
    use RefreshDatabase;

    private const STALE_SECONDS = 360;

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

    /** Backdate determinista de updated_at (DB::table no auto-toca). */
    private function envejecer(OrderTicketPhoto $photo, int $seconds = 400): void
    {
        DB::table('order_ticket_photos')
            ->where('id', $photo->id)
            ->update(['updated_at' => now()->subSeconds($seconds)]);
    }

    private function sweep(int $stale = self::STALE_SECONDS, int $max = 3): array
    {
        return app(OcrRecoveryService::class)->recoverStale(100, $stale, $max);
    }

    public function test_barrido_recupera_encolado_conservando_uuid_y_avanzando_presupuesto(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_recovery_count' => 1,
        ]);
        $this->envejecer($photo);

        $stats = $this->sweep();

        $this->assertSame(1, $stats['redispatched']);
        $this->assertSame(0, $stats['exhausted']);

        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $fresh->ocr_attempt_id);
        $this->assertSame(2, $fresh->ocr_recovery_count);
        $this->assertTrue($fresh->updated_at->gt(now()->subMinute()));

        Queue::assertPushed(
            ProcessTicketOcr::class,
            fn (ProcessTicketOcr $job) => $job->photoId === $photo->id
                && $job->attemptId === 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        );
    }

    public function test_barrido_recupera_ejecutando_con_uuid_nuevo_sin_reiniciar_presupuesto(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_recovery_count' => 2,
        ]);
        $this->envejecer($photo);

        $stats = $this->sweep();

        $this->assertSame(1, $stats['redispatched']);

        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertNotSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $fresh->ocr_attempt_id);
        $this->assertSame(3, $fresh->ocr_recovery_count);

        Queue::assertPushed(
            ProcessTicketOcr::class,
            fn (ProcessTicketOcr $job) => $job->photoId === $photo->id
                && $job->attemptId === $fresh->ocr_attempt_id
                && $job->attemptId !== 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        );
    }

    public function test_barrido_no_toca_frescos_terminales_legados_ni_pedidos_done(): void
    {
        Queue::fake();

        // Fresco: dentro del umbral, no es candidato.
        [$o1, $t1, $fresh] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'f1f1f1f1-f1f1-4f1f-8f1f-f1f1f1f1f1f1',
        ]);

        // Terminal completado, aunque esté viejo.
        [$o2, $t2, $done] = $this->orderConTicketPhoto([
            'ocr_status' => 'completado',
            'ocr_attempt_id' => 'f2f2f2f2-f2f2-4f2f-8f2f-f2f2f2f2f2f2',
            'ocr_processed_at' => now()->subHour(),
        ]);
        $this->envejecer($done, 7200);

        // Legado virgen sin estado nuevo: no es candidato del barrido.
        [$o3, $t3, $legacy] = $this->orderConTicketPhoto();
        $this->envejecer($legacy, 7200);

        // Fallido: ya es terminal recuperable sólo por trigger manual.
        [$o4, $t4, $failed] = $this->orderConTicketPhoto([
            'ocr_status' => 'fallido',
            'ocr_attempt_id' => 'f4f4f4f4-f4f4-4f4f-8f4f-f4f4f4f4f4f4',
        ]);
        $this->envejecer($failed, 7200);

        // Pedido done: excluido del barrido (D-031).
        [$o5, $t5, $doneOrder] = $this->orderConTicketPhoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => 'f5f5f5f5-f5f5-4f5f-8f5f-f5f5f5f5f5f5',
        ], 'done');
        $this->envejecer($doneOrder, 7200);

        // Stale real: único candidato.
        [$o6, $t6, $stale] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'f6f6f6f6-f6f6-4f6f-8f6f-f6f6f6f6f6f6',
        ]);
        $this->envejecer($stale);

        $stats = $this->sweep();

        $this->assertSame(1, $stats['scanned']);
        $this->assertSame(1, $stats['redispatched']);

        $this->assertSame('encolado', $fresh->fresh()->getRawOriginal('ocr_status'));
        $this->assertNull($done->fresh()->ocr_error);
        $this->assertSame('completado', $done->fresh()->getRawOriginal('ocr_status'));
        $this->assertNull($legacy->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame('fallido', $failed->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame('ejecutando', $doneOrder->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame('f6f6f6f6-f6f6-4f6f-8f6f-f6f6f6f6f6f6', $stale->fresh()->ocr_attempt_id);

        Queue::assertPushed(ProcessTicketOcr::class, 1);
    }

    public function test_barrido_agota_presupuesto_a_fallido_con_error_saneado(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_recovery_count' => 3,
        ]);
        $this->envejecer($photo);

        $stats = $this->sweep();

        $this->assertSame(1, $stats['exhausted']);
        $this->assertSame(0, $stats['redispatched']);

        $fresh = $photo->fresh();
        $this->assertSame('fallido', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('recovery_exhausted', $fresh->ocr_error);
        $this->assertSame(3, $fresh->ocr_recovery_count);
        $this->assertNull($fresh->ocr_processed_at);

        // Agotamiento visible en actividad y sin dispatch.
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'order_ticket_ocr_recovery_exhausted',
            'entity_id' => $photo->id,
        ]);
        Queue::assertNothingPushed();
    }

    public function test_rotacion_de_uuid_no_reinicia_el_presupuesto(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_recovery_count' => 2,
        ]);
        $this->envejecer($photo);

        // Primera recuperación: rota UUID, count 2→3.
        $this->sweep();
        $afterFirst = $photo->fresh();
        $this->assertSame(3, $afterFirst->ocr_recovery_count);
        $this->assertSame('encolado', $afterFirst->getRawOriginal('ocr_status'));
        $this->assertNotSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $afterFirst->ocr_attempt_id);

        // Vuelve a quedar stale con el nuevo UUID: el presupuesto NO se
        // reinició — la segunda pasada agota.
        $this->envejecer($photo);
        $stats = $this->sweep();

        $this->assertSame(1, $stats['exhausted']);
        $fresh = $photo->fresh();
        $this->assertSame('fallido', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('recovery_exhausted', $fresh->ocr_error);
        $this->assertSame(3, $fresh->ocr_recovery_count);
    }

    public function test_nueva_intencion_manual_aceptada_reinicia_el_presupuesto(): void
    {
        Queue::fake();
        $user = User::factory()->withRole()->create();

        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'fallido',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_error' => 'recovery_exhausted',
            'ocr_recovery_count' => 3,
        ]);

        // Trigger manual aceptado: presupuesto a cero y nuevo intento.
        $this->actingAs($user)
            ->postJson("/api/v1/orders/{$order->id}/tickets/{$ticket->id}/photos/{$photo->id}/trigger-ocr")
            ->assertOk();

        $fresh = $photo->fresh();
        $this->assertSame(0, $fresh->ocr_recovery_count);
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));

        // El barrido vuelve a tener presupuesto completo.
        $this->envejecer($photo);
        $stats = $this->sweep();

        $this->assertSame(1, $stats['redispatched']);
        $this->assertSame(1, $photo->fresh()->ocr_recovery_count);
    }

    public function test_barrido_tras_reapertura_recupera_lo_que_estaba_excluido(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_recovery_count' => 0,
        ], 'done');
        $this->envejecer($photo);

        // Con el pedido done el barrido no toca la foto.
        $stats = $this->sweep();
        $this->assertSame(0, $stats['scanned']);
        $this->assertSame('ejecutando', $photo->fresh()->getRawOriginal('ocr_status'));

        // Reapertura auditada (simulada): el barrido reconcilia.
        $order->update(['status' => 'open']);
        $stats = $this->sweep();

        $this->assertSame(1, $stats['redispatched']);
        $this->assertSame('encolado', $photo->fresh()->getRawOriginal('ocr_status'));
        $this->assertSame(1, $photo->fresh()->ocr_recovery_count);
    }

    public function test_barrido_con_activacion_cerrada_no_crea_ni_recupera_nada(): void
    {
        config(['ocr.recovery_enabled' => false]);
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        ]);
        $this->envejecer($photo, 7200);

        $stats = $this->sweep();

        $this->assertSame(0, $stats['scanned']);
        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame(0, $fresh->ocr_recovery_count);
        Queue::assertNothingPushed();
    }

    public function test_comando_barrido_ejecuta_pasada_y_respeta_control_cerrado(): void
    {
        Queue::fake();
        [$order, $ticket, $photo] = $this->orderConTicketPhoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        ]);
        $this->envejecer($photo);

        $this->artisan('ocr:recover-stale')->assertSuccessful();
        $this->assertSame(1, $photo->fresh()->ocr_recovery_count);

        // Control cerrado: la pasada no hace nada.
        config(['ocr.recovery_enabled' => false]);
        $this->envejecer($photo);
        $this->artisan('ocr:recover-stale')->assertSuccessful();
        $this->assertSame(1, $photo->fresh()->ocr_recovery_count);
        $this->assertSame('encolado', $photo->fresh()->getRawOriginal('ocr_status'));
    }

    public function test_senal_operativa_d9_reporta_instancia_sha_y_flag_saneados(): void
    {
        Queue::fake();

        $contextos = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$contextos): void {
            if ($event->message === 'ocr:recover-stale') {
                $contextos[] = $event->context;
            }
        });

        // Con identificadores ficticios de Render: la señal correlaciona
        // instancia, SHA y flag sin secretos ni payloads.
        putenv('RENDER_INSTANCE_ID=inst-fake-d9-001');
        putenv('RENDER_GIT_COMMIT=abcdef1234567890fedcba9876543210');
        try {
            $this->artisan('ocr:recover-stale')->assertSuccessful();
        } finally {
            putenv('RENDER_INSTANCE_ID');
            putenv('RENDER_GIT_COMMIT');
        }

        $this->assertNotEmpty($contextos);
        $inicio = $contextos[0];
        $this->assertSame('inicio', $inicio['phase'] ?? null);
        $this->assertSame('inst-fake-d9-001', $inicio['render_instance_id'] ?? null);
        $this->assertSame('inst-fake-d9-001', $inicio['instance'] ?? null);
        $this->assertSame('abcdef123456', $inicio['git_sha'] ?? null);
        $this->assertTrue($inicio['recovery_enabled'] ?? null);

        // Sin RENDER_INSTANCE_ID: el fallback local queda explícito y
        // distinguible — nunca se presenta como ID de instancia real.
        $contextos = [];
        $this->artisan('ocr:recover-stale')->assertSuccessful();

        $this->assertNotEmpty($contextos);
        $fallback = $contextos[0];
        $this->assertArrayHasKey('render_instance_id', $fallback);
        $this->assertNull($fallback['render_instance_id']);
        $this->assertStringStartsWith('local:', (string) ($fallback['instance'] ?? ''));
    }
}
