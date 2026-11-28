<?php

namespace Tests\Integration\Postgres;

use App\Jobs\DeleteStoredFile;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Models\Pallet;
use App\Models\PalletBase;
use App\Models\PalletBasePhoto;
use App\Models\PalletPhoto;
use App\Models\PendingFileDeletion;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * H-050 — contrato objetivo en PostgreSQL del parámetro escalar {id}
 * de Admin Storage: DELETE /admin/storage/pallets/{id} y
 * /admin/storage/orders/{id}.
 *
 * Antes de la corrección la firma `int $id` producía TypeError de
 * coerción PHP → 500 genérico en AMBOS motores (caracterización
 * previa en BigintRouteBindingCharacterizationTest). Estos tests
 * acreditan que el segmento ahora se normaliza con la autoridad
 * común de D-033 dentro de la acción — después de auth:sanctum →
 * user.active → admin — y un valor inválido responde el mismo 404
 * que un id inexistente sin excepción, sin consulta por PK y sin
 * efectos (archivos, filas, logs, jobs ni intenciones durables).
 *
 * La matriz exhaustiva segmento × ruta y las precedencias completas
 * viven en el espejo SQLite
 * (tests/Feature/Admin/AdminStorageIdContractTest); acá se cubren
 * rutas representativas en ambos motores.
 */
#[Group('postgres')]
class AdminStorageIdContractTest extends TestCase
{
    private const SEGMENTOS_INVALIDOS = ['abc', '12abc', '1.5', '-1', '01', '99999999999999999999', '9223372036854775808'];

    private const SEGMENTOS_NUMERICOS = ['0', '99999', '9223372036854775807'];

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('La extensión pdo_pgsql no está instalada en este runtime.');
        }

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Este gate sólo corre contra PostgreSQL.');
        }

        Artisan::call('migrate:fresh', ['--force' => true]);

        config(['filesystems.default' => 'public']);
        Storage::fake('public');
        Queue::fake();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * @return array{Pallet, PalletBase, array<int, string>}
     */
    private function palletConArchivos(string $status = 'open'): array
    {
        $pallet = Pallet::factory()->create(['status' => $status]);
        $base = PalletBase::factory()->for($pallet, 'pallet')->create();

        $palletPhotoPath = "pallets/{$pallet->id}/p.webp";
        $basePhotoPath = "pallets/{$pallet->id}/bases/{$base->id}/b.webp";
        Storage::disk('public')->put($palletPhotoPath, 'x');
        Storage::disk('public')->put($basePhotoPath, 'x');

        PalletPhoto::create([
            'pallet_id' => $pallet->id,
            'path' => $palletPhotoPath,
            'original_name' => 'p.webp',
        ]);
        PalletBasePhoto::create([
            'base_id' => $base->id,
            'path' => $basePhotoPath,
            'original_name' => 'b.webp',
        ]);

        return [$pallet, $base, [$palletPhotoPath, $basePhotoPath]];
    }

    /**
     * @return array{Order, OrderTicket, OrderTicketPhoto, string}
     */
    private function orderConArchivos(string $status = 'open'): array
    {
        $order = Order::factory()->create(['status' => $status]);
        OrderItem::factory()->for($order)->create();
        $ticket = OrderTicket::create(['order_id' => $order->id, 'code' => 'T-1']);

        $path = "orders/{$order->id}/tickets/{$ticket->id}/t.webp";
        Storage::disk('public')->put($path, 'x');
        $photo = OrderTicketPhoto::create([
            'ticket_id' => $ticket->id,
            'path' => $path,
            'original_name' => 't.webp',
        ]);

        return [$order, $ticket, $photo, $path];
    }

    /**
     * Ejecuta el request sin el handler global para observar la excepción
     * real (restaura el handler al salir). Un 404 de la acción no lanza:
     * devuelve null — la prueba de que ningún TypeError ni QueryException
     * llega a producirse.
     */
    private function excepcionDe(callable $request): ?Throwable
    {
        $this->withoutExceptionHandling();
        try {
            $request();

            return null;
        } catch (Throwable $e) {
            return $e;
        } finally {
            $this->withExceptionHandling();
        }
    }

    /**
     * Registra un listener que vuelca el SQL emitido en $consultas.
     *
     * @param array<int, string> $consultas
     */
    private function capturarConsultas(array &$consultas): void
    {
        DB::listen(function ($query) use (&$consultas) {
            $consultas[] = $query->sql;
        });
    }

    /**
     * @param array<int, string> $consultas
     */
    private function assertSinConsultasA(array $consultas, string $tabla): void
    {
        $filtradas = array_values(array_filter(
            $consultas,
            fn (string $sql) => str_contains($sql, '"' . $tabla . '"')
        ));

        $this->assertSame([], $filtradas, "Se emitieron consultas sobre {$tabla}: " . implode(' | ', $filtradas));
    }

    /**
     * @param array<int, string> $consultas
     */
    private function assertConConsultasA(array $consultas, string $tabla): void
    {
        $this->assertNotEmpty(array_filter(
            $consultas,
            fn (string $sql) => str_contains($sql, '"' . $tabla . '"')
        ), "No se emitió ninguna consulta sobre {$tabla}");
    }

    // ── {id}: segmentos inválidos → 404 limpio, sin query ni efectos ───────

    #[Test]
    public function segmentos_invalidos_devuelven_404_sin_consultar_ni_excepcion(): void
    {
        Sanctum::actingAs($this->admin());
        [$pallet, $base, $paths] = $this->palletConArchivos();
        [$order, $ticket, $photo, $orderPath] = $this->orderConArchivos();

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (self::SEGMENTOS_INVALIDOS as $seg) {
            // Ni TypeError ni QueryException: la acción responde el 404
            // directamente desde la guarda.
            $e = $this->excepcionDe(fn () => $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}"));
            $this->assertNull($e, "DELETE storage/pallets/{$seg} lanzó " . ($e?->get_class() ?? 'nada'));
            $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}")
                ->assertNotFound("DELETE storage/pallets/{$seg}")
                ->assertExactJson(['message' => 'Pallet no encontrado']);

            $e = $this->excepcionDe(fn () => $this->deleteJson("/api/v1/admin/storage/orders/{$seg}"));
            $this->assertNull($e, "DELETE storage/orders/{$seg} lanzó " . ($e?->get_class() ?? 'nada'));
            $this->deleteJson("/api/v1/admin/storage/orders/{$seg}")
                ->assertNotFound("DELETE storage/orders/{$seg}")
                ->assertExactJson(['message' => 'Pedido no encontrado']);
        }

        // Prueba de no-consulta: las tablas objetivo nunca reciben el
        // segmento crudo.
        $this->assertSinConsultasA($consultas, 'pallets');
        $this->assertSinConsultasA($consultas, 'orders');

        // Cero efectos laterales.
        $this->assertNotNull($pallet->fresh());
        $this->assertNotNull($base->fresh());
        $this->assertNotNull($order->fresh());
        $this->assertNotNull($ticket->fresh());
        $this->assertNotNull($photo->fresh());
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        Storage::disk('public')->assertExists($orderPath);
        $this->assertSame(0, DB::table('activity_logs')->count());
        $this->assertSame(0, DB::table('pending_file_deletions')->count());
        Queue::assertNotPushed(DeleteStoredFile::class);
    }

    // ── Ids numéricos: contraste con el segmento inválido ─────────────────

    #[Test]
    public function segmentos_numericos_inexistentes_consultan_y_devuelven_404(): void
    {
        Sanctum::actingAs($this->admin());
        Pallet::factory()->create();
        Order::factory()->create();

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (self::SEGMENTOS_NUMERICOS as $seg) {
            $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Pallet no encontrado']);
            $this->deleteJson("/api/v1/admin/storage/orders/{$seg}")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Pedido no encontrado']);
        }

        // Un id bien formado sí emite la consulta por PK (bigint válido)
        // y la acción devuelve su 404 propio.
        $this->assertConConsultasA($consultas, 'pallets');
        $this->assertConConsultasA($consultas, 'orders');
        $this->assertSame(0, DB::table('activity_logs')->count());
        $this->assertSame(0, DB::table('pending_file_deletions')->count());
    }

    // ── Precedencias conservadas en PostgreSQL ─────────────────────────────

    #[Test]
    public function precedencias_401_403_se_conservan(): void
    {
        [$pallet] = $this->palletConArchivos();
        [$order] = $this->orderConArchivos();

        $uris = [
            'pallets/abc', "pallets/{$pallet->id}",
            'orders/abc', "orders/{$order->id}",
        ];

        // Anónimo: auth:sanctum gana → 401.
        foreach ($uris as $uri) {
            $this->deleteJson("/api/v1/admin/storage/{$uri}")->assertUnauthorized();
        }

        // Inactivo: user.active → 401 antes que admin y que la guarda.
        Sanctum::actingAs(User::factory()->inactive()->admin()->create());
        foreach ($uris as $uri) {
            $this->deleteJson("/api/v1/admin/storage/{$uri}")
                ->assertUnauthorized()
                ->assertExactJson(['message' => 'Credenciales inválidas.']);
        }

        // No-admin: admin → 403 aunque el segmento sea inválido.
        Sanctum::actingAs(User::factory()->withRole()->create());
        foreach ($uris as $uri) {
            $this->deleteJson("/api/v1/admin/storage/{$uri}")
                ->assertForbidden()
                ->assertJsonPath('error', 'Se requieren permisos de administrador');
        }

        $this->assertNotNull($pallet->fresh());
        $this->assertNotNull($order->fresh());
        $this->assertSame(0, DB::table('activity_logs')->count());
        $this->assertSame(0, DB::table('pending_file_deletions')->count());
        Queue::assertNotPushed(DeleteStoredFile::class);
    }

    // ── Flujos válidos y dominio ───────────────────────────────────────────

    #[Test]
    public function borrados_validos_y_finalizados_conservan_su_contrato(): void
    {
        Sanctum::actingAs($this->admin());
        [$pallet, $base, $paths] = $this->palletConArchivos();
        [$orderDone, $ticketDone, $photoDone, $orderDonePath] = $this->orderConArchivos('done');

        // Borrado válido: filas eliminadas, intención durable por objeto
        // y auditoría — la limpieza física queda para el job post-commit.
        $this->deleteJson("/api/v1/admin/storage/pallets/{$pallet->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('code', $pallet->code);

        $this->assertNull($pallet->fresh());
        $this->assertNull($base->fresh());
        $this->assertSame(0, PalletPhoto::count());
        $this->assertSame(0, PalletBasePhoto::count());
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        Queue::assertPushed(DeleteStoredFile::class, 2);
        $this->assertEqualsCanonicalizing(
            $paths,
            PendingFileDeletion::whereNull('completed_at')->pluck('path')->all(),
        );
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'admin_pallet_deleted')->count());

        // Pedido finalizado: 409 sin efectos; segmento inválido → 404.
        $this->deleteJson("/api/v1/admin/storage/orders/{$orderDone->id}")
            ->assertConflict()
            ->assertExactJson(['message' => 'El pedido está finalizado. Reabrilo antes de eliminarlo.']);
        $this->deleteJson('/api/v1/admin/storage/orders/abc')->assertNotFound();

        $this->assertNotNull($orderDone->fresh());
        $this->assertNotNull($ticketDone->fresh());
        $this->assertNotNull($photoDone->fresh());
        Storage::disk('public')->assertExists($orderDonePath);
        $this->assertSame(2, DB::table('pending_file_deletions')->count());
    }

    // ── Casos límite del filtro (contrato D-033) ───────────────────────────

    #[Test]
    public function segmentos_limite_del_filtro_conservan_su_semantica(): void
    {
        Sanctum::actingAs($this->admin());
        $pallet = Pallet::factory()->create();
        $order = Order::factory()->create();

        // '+' y espacios se normalizan al id y el borrado llega a la
        // entidad real.
        $this->deleteJson('/api/v1/admin/storage/pallets/+' . $pallet->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->deleteJson('/api/v1/admin/storage/orders/%20' . $order->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertNull($pallet->fresh());
        $this->assertNull($order->fresh());

        // Ceros a la izquierda → 404 sin consultar.
        $palletCeros = Pallet::factory()->create();
        $consultas = [];
        $this->capturarConsultas($consultas);
        foreach (['0' . $palletCeros->id, '00' . $palletCeros->id] as $seg) {
            $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}")
                ->assertNotFound("pallet rechazado {$seg}")
                ->assertExactJson(['message' => 'Pallet no encontrado']);
        }
        $this->assertSinConsultasA($consultas, 'pallets');
        $this->assertNotNull($palletCeros->fresh());
    }
}
