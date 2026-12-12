<?php

namespace Tests\Integration\Postgres;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Models\Pallet;
use App\Models\PalletBase;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Integration\Postgres\Concerns\RunsConcurrentRequests;
use Tests\TestCase;

/**
 * Acredita en PostgreSQL real las carreras del modelo OCR nuevo
 * (H-054/H-055): triggers concurrentes producen un solo intento y un
 * solo job; claims duplicados se excluyen entre procesos; barridos
 * concurrentes respetan el presupuesto durable; el trigger nunca
 * declara éxito para trabajo inexistente frente a la finalización.
 *
 * Los servidores artisan y los procesos artisan de apoyo corren con
 * OCR_RECOVERY_ENABLED=true y QUEUE_CONNECTION=database para que los
 * jobs queden en la tabla jobs (nunca se ejecuta OCR real).
 */
#[Group('postgres')]
class OcrRecoveryConcurrencyTest extends TestCase
{
    use RunsConcurrentRequests;

    private const PORT_A = 18031;

    private const PORT_B = 18032;

    /** @var array<string, string> */
    private const SERVER_ENV = [
        'OCR_RECOVERY_ENABLED' => 'true',
        'QUEUE_CONNECTION' => 'database',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('La extensión pdo_pgsql no está instalada en este runtime.');
        }

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Este gate sólo acredita concurrencia cuando usa PostgreSQL.');
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->startServer(self::PORT_A, self::SERVER_ENV);
        $this->startServer(self::PORT_B, self::SERVER_ENV);
    }

    protected function tearDown(): void
    {
        $this->stopServersAndProcesses();

        parent::tearDown();
    }

    private function token(): string
    {
        return User::factory()->withRole()->create()
            ->createToken('postgres-ocr')->plainTextToken;
    }

    /** @return array{Order, OrderTicket, OrderTicketPhoto} */
    private function pedidoConTicketFoto(array $photoAttrs = [], array $orderAttrs = []): array
    {
        $order = Order::factory()->create($orderAttrs);
        $ticket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-OCR']);
        $photo = OrderTicketPhoto::create(array_merge([
            'ticket_id' => $ticket->id,
            'path' => "orders/{$order->id}/tickets/{$ticket->id}/foto.webp",
            'original_name' => 'foto.webp',
        ], $photoAttrs));

        return [$order, $ticket, $photo];
    }

    private function triggerRequest(int $port, Order $order, OrderTicket $ticket, OrderTicketPhoto $photo, string $token): array
    {
        return [
            'port' => $port,
            'method' => 'POST',
            'path' => "/api/v1/orders/{$order->id}/tickets/{$ticket->id}/photos/{$photo->id}/trigger-ocr",
            'payload' => [],
            'token' => $token,
        ];
    }

    private function jobsOcrCount(): int
    {
        return DB::table('jobs')
            ->where('payload', 'like', '%ProcessTicketOcr%')
            ->count();
    }

    private function runArtisan(array $command, array $env = self::SERVER_ENV): Process
    {
        $process = new Process(
            array_merge([PHP_BINARY, 'artisan'], $command),
            base_path(),
            $env,
        );
        $process->setTimeout(60);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    // ───────────────────────────────────────────────────────────
    // 1. Dos triggers concurrentes: un intento y un job
    // ───────────────────────────────────────────────────────────

    public function test_dos_triggers_concurrentes_producen_un_intento_y_un_job(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $token = $this->token();
            [$order, $ticket, $photo] = $this->pedidoConTicketFoto();
            $jobsBefore = $this->jobsOcrCount();

            $gate = $this->openGateLock(
                'SELECT id FROM orders WHERE id = ? FOR UPDATE',
                $order->id,
            );

            [$multiHandle, $handles] = $this->startJsonRequests([
                $this->triggerRequest(self::PORT_A, $order, $ticket, $photo, $token),
                $this->triggerRequest(self::PORT_B, $order, $ticket, $photo, $token),
            ]);

            $this->waitForLockWaits(2, pump: $multiHandle);
            $gate->commit();
            $responses = $this->collectJsonResponses($multiHandle, $handles);
            unset($gate);

            foreach ($responses as $response) {
                $this->assertLessThan(500, $response['status'], json_encode($responses, JSON_PRETTY_PRINT));
                $this->assertContains($response['status'], [200, 409], json_encode($responses, JSON_PRETTY_PRINT));
            }

            $statuses = array_map(fn ($r) => $r['status'], $responses);
            $this->assertSame([200, 200], $statuses, json_encode($responses, JSON_PRETTY_PRINT));

            $accepted = array_values(array_filter(
                $responses,
                fn ($r) => ($r['body']['already_queued'] ?? null) === false,
            ));
            $idempotent = array_values(array_filter(
                $responses,
                fn ($r) => ($r['body']['already_queued'] ?? null) === true,
            ));

            // Exactamente una request crea el intento; la otra es
            // idempotente sobre el mismo UUID — nunca dos trabajos.
            $this->assertCount(1, $accepted, json_encode($responses, JSON_PRETTY_PRINT));
            $this->assertCount(1, $idempotent, json_encode($responses, JSON_PRETTY_PRINT));

            $fresh = $photo->fresh();
            $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
            $this->assertNotNull($fresh->ocr_attempt_id);
            $this->assertSame(0, $fresh->ocr_recovery_count);
            $this->assertSame($jobsBefore + 1, $this->jobsOcrCount());
        }
    }

    // ───────────────────────────────────────────────────────────
    // 2. Claims duplicados entre procesos artisan: exclusión real
    // ───────────────────────────────────────────────────────────

    public function test_claims_duplicados_con_procesos_concurrentes(): void
    {
        [$order, $ticket, $photo] = $this->pedidoConTicketFoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
        ]);

        $p1 = $this->runArtisan(['test:ocr-claim', (string) $photo->id, 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']);
        $p2 = $this->runArtisan(['test:ocr-claim', (string) $photo->id, 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']);

        $results = [];
        foreach ([$p1, $p2] as $process) {
            $process->wait();
            $results[] = trim($process->getOutput());
        }

        sort($results);
        $this->assertSame(['claimed', 'rejected'], $results, json_encode($results));

        $fresh = $photo->fresh();
        $this->assertSame('ejecutando', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame('dddddddd-dddd-4ddd-8ddd-dddddddddddd', $fresh->ocr_attempt_id);
    }

    // ───────────────────────────────────────────────────────────
    // 3. Barridos concurrentes con presupuesto 2/3 y 3/3
    // ───────────────────────────────────────────────────────────

    public function test_barridos_concurrentes_respetan_el_presupuesto_durable(): void
    {
        // Foto A: presupuesto 2/3 → una recuperación disponible.
        [$orderA, $ticketA, $photoA] = $this->pedidoConTicketFoto([
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
            'ocr_recovery_count' => 2,
        ]);

        // Foto B: presupuesto 3/3 → agotamiento, no recuperación.
        [$orderB, $ticketB, $photoB] = $this->pedidoConTicketFoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff',
            'ocr_recovery_count' => 3,
        ]);

        DB::table('order_ticket_photos')
            ->whereIn('id', [$photoA->id, $photoB->id])
            ->update(['updated_at' => now()->subSeconds(400)]);

        // Dos procesos de barrido sin el advisory lock del comando:
        // la exclusión real son los locks de fila y el UPDATE
        // condicional del servicio.
        $p1 = $this->runArtisan(['test:ocr-sweep']);
        $p2 = $this->runArtisan(['test:ocr-sweep']);
        $p1->wait();
        $p2->wait();

        $this->assertSame(0, $p1->getExitCode(), $p1->getErrorOutput());
        $this->assertSame(0, $p2->getExitCode(), $p2->getErrorOutput());

        $freshA = $photoA->fresh();
        $this->assertSame(3, $freshA->ocr_recovery_count, 'El presupuesto avanzó exactamente una vez.');
        $this->assertSame('encolado', $freshA->getRawOriginal('ocr_status'));
        $this->assertSame('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $freshA->ocr_attempt_id);

        $freshB = $photoB->fresh();
        $this->assertSame(3, $freshB->ocr_recovery_count);
        $this->assertSame('fallido', $freshB->getRawOriginal('ocr_status'));
        $this->assertSame('recovery_exhausted', $freshB->ocr_error);

        // Exactamente un job encolado: el de la foto A.
        $this->assertSame(1, $this->jobsOcrCount());
        $payload = DB::table('jobs')->where('payload', 'like', '%ProcessTicketOcr%')->value('payload');
        $this->assertStringContainsString('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', (string) $payload);
    }

    // ───────────────────────────────────────────────────────────
    // 4. Trigger vs finalización: nunca éxito para trabajo inexistente
    // ───────────────────────────────────────────────────────────

    public function test_trigger_vs_finalizacion_serializan_sin_5xx_ni_escrituras_huerfanas(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $token = $this->token();
            // Pedido finalizable: ítem completamente distribuido.
            $order = Order::factory()->create();
            $item = OrderItem::factory()->for($order)->create(['qty' => 10]);
            $pallet = Pallet::factory()->create();
            $order->pallets()->attach($pallet->id);
            $base = PalletBase::factory()->for($pallet, 'pallet')->create();
            $base->orderItems()->attach($item->id, ['qty' => 10]);
            $ticket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-OCR']);
            $photo = OrderTicketPhoto::create([
                'ticket_id' => $ticket->id,
                'path' => "orders/{$order->id}/tickets/{$ticket->id}/foto.webp",
                'original_name' => 'foto.webp',
            ]);
            $jobsBefore = $this->jobsOcrCount();

            $gate = $this->openGateLock(
                'SELECT id FROM orders WHERE id = ? FOR UPDATE',
                $order->id,
            );

            [$multiHandle, $handles] = $this->startJsonRequests([
                $this->triggerRequest(self::PORT_A, $order, $ticket, $photo, $token),
                [
                    'port' => self::PORT_B,
                    'method' => 'POST',
                    'path' => "/api/v1/orders/{$order->id}/finalize",
                    'payload' => [],
                    'token' => $token,
                ],
            ]);

            $this->waitForLockWaits(2, pump: $multiHandle);
            $gate->commit();
            $responses = $this->collectJsonResponses($multiHandle, $handles);
            unset($gate);

            $this->assertNo5xx($responses);

            $order->refresh();
            $photo->refresh();

            if ($order->status === 'done') {
                // Si el trigger ganó la carrera, su intento quedó
                // encolado antes del done: es trabajo real encolado
                // (un job), nunca un éxito sin job. Si perdió, la foto
                // no tiene estado nuevo.
                if ($photo->getRawOriginal('ocr_status') !== null) {
                    $this->assertSame('encolado', $photo->getRawOriginal('ocr_status'));
                    $this->assertNotNull($photo->ocr_attempt_id);
                    $this->assertSame($jobsBefore + 1, $this->jobsOcrCount());
                } else {
                    $this->assertSame(409, $responses[0]['status'], json_encode($responses, JSON_PRETTY_PRINT));
                    $this->assertSame($jobsBefore, $this->jobsOcrCount());
                }
            } else {
                // El finalize fue rechazado: el trigger creó su intento.
                $this->assertSame(200, $responses[0]['status'], json_encode($responses, JSON_PRETTY_PRINT));
                $this->assertSame('encolado', $photo->getRawOriginal('ocr_status'));
                $this->assertSame($jobsBefore + 1, $this->jobsOcrCount());
            }
        }
    }

    // ───────────────────────────────────────────────────────────
    // 5. Claim del job vs finalización: serialización real bajo locks
    // ───────────────────────────────────────────────────────────

    public function test_claim_del_job_vs_finalizacion_serializa_sin_escrituras_sobre_done(): void
    {
        $token = $this->token();
        // Pedido finalizable: ítem completamente distribuido.
        $order = Order::factory()->create();
        $item = OrderItem::factory()->for($order)->create(['qty' => 10]);
        $pallet = Pallet::factory()->create();
        $order->pallets()->attach($pallet->id);
        $base = PalletBase::factory()->for($pallet, 'pallet')->create();
        $base->orderItems()->attach($item->id, ['qty' => 10]);
        $ticket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-OCR']);
        $photo = OrderTicketPhoto::create([
            'ticket_id' => $ticket->id,
            'path' => "orders/{$order->id}/tickets/{$ticket->id}/foto.webp",
            'original_name' => 'foto.webp',
            'ocr_status' => 'encolado',
            'ocr_attempt_id' => 'abababab-abab-4bab-8bab-abababababab',
        ]);

        $gate = $this->openGateLock(
            'SELECT id FROM orders WHERE id = ? FOR UPDATE',
            $order->id,
        );

        // El claim del job (artisan) y la finalización (HTTP) compiten
        // por la misma fila de orders: el gate los deja esperando.
        $claim = $this->runArtisan([
            'test:ocr-claim', (string) $photo->id, 'abababab-abab-4bab-8bab-abababababab',
        ]);

        [$multiHandle, $handles] = $this->startJsonRequests([[
            'port' => self::PORT_B,
            'method' => 'POST',
            'path' => "/api/v1/orders/{$order->id}/finalize",
            'payload' => [],
            'token' => $token,
        ]]);

        $this->waitForLockWaits(2, pump: $multiHandle);
        $gate->commit();
        $responses = $this->collectJsonResponses($multiHandle, $handles);
        unset($gate);
        $claim->wait();

        $this->assertNo5xx($responses);
        $this->assertLessThan(400, $responses[0]['status'], json_encode($responses));

        $order->refresh();
        $photo->refresh();
        $claimed = $claim->getExitCode() === 0;

        if ($order->status === 'done') {
            // Si el claim ganó la serialización, su escritura quedó
            // confirmada antes del done (ejecutando es legítimo). Si
            // perdió, la autoridad del pedido lo rechazó y la foto
            // conserva el intento encolado sin tocar timestamps.
            if ($claimed) {
                $this->assertSame('ejecutando', $photo->getRawOriginal('ocr_status'));
            } else {
                $this->assertSame('encolado', $photo->getRawOriginal('ocr_status'));
                $this->assertSame('abababab-abab-4bab-8bab-abababababab', $photo->ocr_attempt_id);
                $this->assertNull($photo->ocr_processed_at);
            }
        } else {
            // La finalización fue rechazada: el claim procede.
            $this->assertTrue($claimed, $claim->getOutput() . $claim->getErrorOutput());
            $this->assertSame('ejecutando', $photo->getRawOriginal('ocr_status'));
        }
    }

    // ───────────────────────────────────────────────────────────
    // 6. Rotación de generación por barrido y transiciones rechazadas
    // ───────────────────────────────────────────────────────────

    public function test_barrido_rota_generacion_y_transiciones_viejas_son_rechazadas(): void
    {
        // Foto ejecutando stale con UUID viejo y presupuesto disponible.
        [$order, $ticket, $photo] = $this->pedidoConTicketFoto([
            'ocr_status' => 'ejecutando',
            'ocr_attempt_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'ocr_recovery_count' => 1,
        ]);
        DB::table('order_ticket_photos')
            ->where('id', $photo->id)
            ->update(['updated_at' => now()->subSeconds(400)]);

        // El barrido rota la generación: vuelve a encolado con UUID nuevo.
        $pSweep = $this->runArtisan(['test:ocr-sweep']);
        $pSweep->wait();
        $this->assertSame(0, $pSweep->getExitCode(), $pSweep->getErrorOutput());

        $rotated = $photo->fresh();
        $this->assertSame('encolado', $rotated->getRawOriginal('ocr_status'));
        $this->assertNotSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $rotated->ocr_attempt_id);
        $newUuid = (string) $rotated->ocr_attempt_id;
        $this->assertSame(2, $rotated->ocr_recovery_count);

        // Las transiciones del intento viejo son rechazadas: ni claim,
        // ni release, ni failed escriben sobre la generación nueva.
        foreach ([
            ['test:ocr-claim', 'rejected'],
            ['test:ocr-release', 'rejected'],
        ] as [$cmd, $esperado]) {
            $p = $this->runArtisan([$cmd, (string) $photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']);
            $p->wait();
            $this->assertSame(1, $p->getExitCode(), "{$cmd}: " . $p->getOutput() . $p->getErrorOutput());
            $this->assertStringContainsString($esperado, $p->getOutput());
        }

        $pOldFail = $this->runArtisan(['test:ocr-fail', (string) $photo->id, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']);
        $pOldFail->wait();
        $this->assertSame(0, $pOldFail->getExitCode());

        $fresh = $photo->fresh();
        $this->assertSame('encolado', $fresh->getRawOriginal('ocr_status'));
        $this->assertSame($newUuid, $fresh->ocr_attempt_id);
        $this->assertNull($fresh->ocr_error);

        // El intento vigente sí transiciona: claim → release → fail.
        $pClaim = $this->runArtisan(['test:ocr-claim', (string) $photo->id, $newUuid]);
        $pClaim->wait();
        $this->assertSame(0, $pClaim->getExitCode(), $pClaim->getOutput() . $pClaim->getErrorOutput());
        $this->assertSame('ejecutando', $photo->fresh()->getRawOriginal('ocr_status'));

        $pRelease = $this->runArtisan(['test:ocr-release', (string) $photo->id, $newUuid]);
        $pRelease->wait();
        $this->assertSame(0, $pRelease->getExitCode());
        $this->assertSame('encolado', $photo->fresh()->getRawOriginal('ocr_status'));

        $pFail = $this->runArtisan(['test:ocr-fail', (string) $photo->id, $newUuid]);
        $pFail->wait();
        $this->assertSame(0, $pFail->getExitCode());
        $final = $photo->fresh();
        $this->assertSame('fallido', $final->getRawOriginal('ocr_status'));
        $this->assertSame('job_exhausted', $final->ocr_error);
    }

    // ───────────────────────────────────────────────────────────
    // 7. Transiciones del job sobre pedido done: ninguna escritura
    // ───────────────────────────────────────────────────────────

    public function test_transiciones_del_job_no_escriben_sobre_pedido_done(): void
    {
        [$order, $ticket, $photo] = $this->pedidoConTicketFoto(
            [
                'ocr_status' => 'ejecutando',
                'ocr_attempt_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
                'ocr_recovery_count' => 1,
            ],
            ['status' => 'done'],
        );
        $antes = $photo->fresh()->getAttributes();

        $pClaim = $this->runArtisan(['test:ocr-claim', (string) $photo->id, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']);
        $pClaim->wait();
        $this->assertSame(1, $pClaim->getExitCode());

        $pRelease = $this->runArtisan(['test:ocr-release', (string) $photo->id, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']);
        $pRelease->wait();
        $this->assertSame(1, $pRelease->getExitCode());

        $pFail = $this->runArtisan(['test:ocr-fail', (string) $photo->id, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc']);
        $pFail->wait();
        $this->assertSame(0, $pFail->getExitCode());

        // Ni un campo ni un timestamp cambió sobre el pedido done.
        $this->assertSame($antes, $photo->fresh()->getAttributes());

        // Legado sobre done: la fila virgen tampoco se toca.
        [$order2, $ticket2, $photo2] = $this->pedidoConTicketFoto([], ['status' => 'done']);
        $antes2 = $photo2->fresh()->getAttributes();

        $pFailLegacy = $this->runArtisan(['test:ocr-fail', (string) $photo2->id, 'null']);
        $pFailLegacy->wait();
        $this->assertSame(0, $pFailLegacy->getExitCode());

        $this->assertSame($antes2, $photo2->fresh()->getAttributes());
        $this->assertNull($photo2->fresh()->getRawOriginal('ocr_status'));
        $this->assertNull($photo2->fresh()->ocr_processed_at);
    }

    private function assertNo5xx(array $responses): void
    {
        foreach ($responses as $response) {
            $this->assertLessThan(500, $response['status'], json_encode($responses, JSON_PRETTY_PRINT));
        }
    }
}
