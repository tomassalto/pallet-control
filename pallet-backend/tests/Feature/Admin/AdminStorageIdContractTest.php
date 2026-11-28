<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Api\Admin\StorageController;
use App\Jobs\DeleteStoredFile;
use App\Models\ActivityLog;
use App\Models\Concerns\RejectsInvalidIntegerRouteBindings;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * H-050 — contrato objetivo (SQLite) del parámetro escalar {id} de
 * Admin Storage: DELETE /admin/storage/pallets/{id} y
 * /admin/storage/orders/{id}, que hasta acá declaraban `int $id` y
 * producían TypeError → 500 en AMBOS motores con un segmento no
 * numérico (espejo en tests/Integration/Postgres).
 *
 * La corrección aplica la autoridad común de D-033 sin cambiar de
 * mecanismo: Pallet::normalizeRouteId() / Order::normalizeRouteId()
 * normalizan el segmento en el punto exacto donde antes corría el
 * whereKey, dentro de la acción — después de TODO el middleware
 * (auth:sanctum → user.active → admin). Un segmento que no es un
 * entero no negativo dentro del rango bigint devuelve null y la
 * acción responde el mismo 404 que un id inexistente, sin consultar
 * la tabla objetivo ni abrir efectos.
 *
 * Precedencia vigente que estos tests fijan: anónimo 401, inactivo
 * 401 y no-admin 403 nunca llegan al segmento — a diferencia del
 * binding implícito, la guarda corre dentro de la acción y el
 * middleware decide primero. El 409 de entidad finalizada (D-031) y
 * la limpieza durable (D-018/D-027) conservan su lugar posterior.
 */
class AdminStorageIdContractTest extends TestCase
{
    use RefreshDatabase;

    private const SEGMENTOS_INVALIDOS = ['abc', '12abc', '1.5', '-1', '01', '99999999999999999999', '9223372036854775808'];

    private const SEGMENTOS_NUMERICOS = ['0', '99999', '9223372036854775807'];

    protected function setUp(): void
    {
        parent::setUp();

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

    /**
     * Nombre de clase del type-hint del parámetro de ruta, o null si es
     * escalar/ausente (resolución manual, fuera del binding implícito).
     */
    private function tipoParametro($route, string $parametro): ?string
    {
        $action = $route->getActionName();

        if ($action === 'Closure' || ! str_contains($action, '@')) {
            return null;
        }

        [$class, $method] = explode('@', $action);

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parametroRef) {
            if ($parametroRef->getName() !== $parametro) {
                continue;
            }

            $tipo = $parametroRef->getType();

            return $tipo instanceof ReflectionNamedType && ! $tipo->isBuiltin()
                ? $tipo->getName()
                : null;
        }

        return null;
    }

    /**
     * Fuente de la acción controladora (método completo) para verificar
     * que usa la autoridad común de normalización.
     */
    private function fuenteAccion(string $actionName): string
    {
        [$class, $method] = explode('@', $actionName);
        $ref = new ReflectionMethod($class, $method);
        $lineas = file($ref->getFileName());

        return implode('', array_slice(
            $lineas,
            $ref->getStartLine() - 1,
            $ref->getEndLine() - $ref->getStartLine() + 1,
        ));
    }

    // ── Inventario automático y test estructural ───────────────────────────

    #[Test]
    public function las_rutas_admin_storage_usan_la_autoridad_comun(): void
    {
        foreach ([Pallet::class, Order::class] as $modelo) {
            $this->assertContains(
                RejectsInvalidIntegerRouteBindings::class,
                class_uses_recursive($modelo),
                "{$modelo} debe usar RejectsInvalidIntegerRouteBindings"
            );
        }

        // Las 5 rutas del grupo admin/storage; sólo las 2 DELETE llevan
        // {id}, y como escalar — nunca como binding implícito de modelo.
        $esperadas = [
            'api/v1/admin/storage/pallets/{id}' => StorageController::class . '@deletePallet',
            'api/v1/admin/storage/orders/{id}' => StorageController::class . '@deleteOrder',
        ];

        $totalStorage = 0;
        $conId = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/admin/storage')) {
                continue;
            }

            $totalStorage++;

            if (in_array('id', $route->parameterNames(), true)) {
                $conId[$route->uri() . '|' . $route->getActionName()] = $route;
            }
        }

        $this->assertSame(5, $totalStorage, 'Admin storage debe tener exactamente 5 rutas');
        $this->assertCount(2, $conId, 'Se esperaban 2 rutas con {id}');

        foreach ($esperadas as $uri => $accion) {
            $clave = $uri . '|' . $accion;
            $this->assertArrayHasKey($clave, $conId, "Falta la ruta {$accion}");

            $route = $conId[$clave];
            $this->assertNull(
                $this->tipoParametro($route, 'id'),
                "{$uri}: {id} debe llegar como segmento escalar, sin type-hint de modelo"
            );
            $this->assertContains('DELETE', $route->methods());
            $this->assertStringContainsString(
                'normalizeRouteId',
                $this->fuenteAccion($accion),
                "{$accion} debe normalizar el segmento con la autoridad común"
            );
        }
    }

    // ── {id}: segmentos inválidos → 404 sin consultar ni tocar efectos ─────

    #[Test]
    public function segmentos_invalidos_devuelven_404_sin_consultar_ni_tocar_efectos(): void
    {
        Sanctum::actingAs($this->admin());
        [$pallet, $base, $paths] = $this->palletConArchivos();
        [$order, $ticket, $photo, $orderPath] = $this->orderConArchivos();

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (self::SEGMENTOS_INVALIDOS as $seg) {
            // El 404 es idéntico al de un id inexistente: inválido y
            // inexistente son indistinguibles para el cliente.
            $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}")
                ->assertNotFound("DELETE storage/pallets/{$seg}")
                ->assertExactJson(['message' => 'Pallet no encontrado']);
            $this->deleteJson("/api/v1/admin/storage/orders/{$seg}")
                ->assertNotFound("DELETE storage/orders/{$seg}")
                ->assertExactJson(['message' => 'Pedido no encontrado']);
        }

        // La guarda corre antes de la consulta: ninguna tabla objetivo
        // recibe el segmento crudo.
        $this->assertSinConsultasA($consultas, 'pallets');
        $this->assertSinConsultasA($consultas, 'orders');

        // Cero efectos laterales: filas, archivos, auditoría, jobs e
        // intenciones durables intactos.
        $this->assertNotNull($pallet->fresh());
        $this->assertNotNull($base->fresh());
        $this->assertSame(1, PalletPhoto::count());
        $this->assertSame(1, PalletBasePhoto::count());
        $this->assertNotNull($order->fresh());
        $this->assertNotNull($ticket->fresh());
        $this->assertNotNull($photo->fresh());
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        Storage::disk('public')->assertExists($orderPath);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('pending_file_deletions', 0);
        Queue::assertNotPushed(DeleteStoredFile::class);
    }

    // ── Precedencia: el middleware decide antes que la guarda ──────────────

    #[Test]
    public function anonimo_inactivo_y_no_admin_nunca_llegan_al_segmento(): void
    {
        [$pallet] = $this->palletConArchivos();
        [$order] = $this->orderConArchivos();

        $uris = [
            'pallets/abc', "pallets/{$pallet->id}",
            'orders/abc', "orders/{$order->id}",
        ];

        // Anónimo: auth:sanctum → 401 con segmento válido o inválido.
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

        // Activo sin rol admin: admin → 403 aunque el segmento sea
        // inválido — la guarda vive dentro de la acción, después del
        // middleware (a diferencia del 404 del binding implícito).
        Sanctum::actingAs(User::factory()->withRole()->create());
        foreach ($uris as $uri) {
            $this->deleteJson("/api/v1/admin/storage/{$uri}")
                ->assertForbidden()
                ->assertJsonPath('error', 'Se requieren permisos de administrador');
        }

        // Nadie ejecutó el borrado: entidades, archivos, auditoría,
        // jobs e intenciones intactos.
        $this->assertNotNull($pallet->fresh());
        $this->assertNotNull($order->fresh());
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('pending_file_deletions', 0);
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
            // '0' y los enteros fuera de rango de filas pasan la guarda:
            // son enteros ≥ 0 válidos para filter_var y sí consultan.
            $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Pallet no encontrado']);
            $this->deleteJson("/api/v1/admin/storage/orders/{$seg}")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Pedido no encontrado']);
        }

        // Contraste con el segmento inválido: un id bien formado emite
        // la consulta por PK y el 404 llega desde la acción.
        $this->assertConConsultasA($consultas, 'pallets');
        $this->assertConConsultasA($consultas, 'orders');
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('pending_file_deletions', 0);
        Queue::assertNotPushed(DeleteStoredFile::class);
    }

    // ── Casos límite del filtro (contrato D-033) ───────────────────────────

    #[Test]
    public function segmentos_limite_del_filtro_conservan_su_semantica(): void
    {
        Sanctum::actingAs($this->admin());

        // filter_var acepta '+' y espacios alrededor del número: se
        // normalizan al id y el borrado llega a la entidad real.
        $palletMas = Pallet::factory()->create();
        $palletEspacio = Pallet::factory()->create();
        $orderMas = Order::factory()->create();

        $this->deleteJson('/api/v1/admin/storage/pallets/+' . $palletMas->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->deleteJson('/api/v1/admin/storage/pallets/%20' . $palletEspacio->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->deleteJson('/api/v1/admin/storage/orders/+' . $orderMas->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertNull($palletMas->fresh());
        $this->assertNull($palletEspacio->fresh());
        $this->assertNull($orderMas->fresh());

        // Rechaza ceros a la izquierda → 404 sin consultar, aunque la
        // coerción anterior los habría llevado a la entidad real.
        $palletCeros = Pallet::factory()->create();
        $orderCeros = Order::factory()->create();

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (['0' . $palletCeros->id, '00' . $palletCeros->id] as $seg) {
            $this->deleteJson("/api/v1/admin/storage/pallets/{$seg}")
                ->assertNotFound("pallet rechazado {$seg}")
                ->assertExactJson(['message' => 'Pallet no encontrado']);
        }
        foreach (['0' . $orderCeros->id, '00' . $orderCeros->id] as $seg) {
            $this->deleteJson("/api/v1/admin/storage/orders/{$seg}")
                ->assertNotFound("order rechazado {$seg}")
                ->assertExactJson(['message' => 'Pedido no encontrado']);
        }

        $this->assertSinConsultasA($consultas, 'pallets');
        $this->assertSinConsultasA($consultas, 'orders');
        $this->assertNotNull($palletCeros->fresh());
        $this->assertNotNull($orderCeros->fresh());
    }

    // ── Flujos válidos: borrado con limpieza durable ───────────────────────

    #[Test]
    public function pallet_valido_se_borra_con_intenciones_durables_y_auditoria(): void
    {
        Sanctum::actingAs($this->admin());
        [$pallet, $base, $paths] = $this->palletConArchivos();

        $this->deleteJson("/api/v1/admin/storage/pallets/{$pallet->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('code', $pallet->code);

        $this->assertNull($pallet->fresh());
        $this->assertNull($base->fresh());
        $this->assertSame(0, PalletPhoto::count());
        $this->assertSame(0, PalletBasePhoto::count());

        // Cero I/O durante la tx: los archivos siguen existiendo y el
        // job no corrió — la limpieza es durable e eventual (D-018/D-027).
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        Queue::assertPushed(DeleteStoredFile::class, 2);
        $this->assertEqualsCanonicalizing(
            $paths,
            PendingFileDeletion::whereNull('completed_at')->pluck('path')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['admin_pallet_deleted', 'admin_pallet_deleted'],
            PendingFileDeletion::pluck('reason')->all(),
        );

        $log = ActivityLog::where('action', 'admin_pallet_deleted')->sole();
        $this->assertSame($pallet->id, $log->entity_id);
    }

    #[Test]
    public function pedido_valido_se_borra_con_intenciones_durables_y_auditoria(): void
    {
        Sanctum::actingAs($this->admin());
        [$order, $ticket, $photo, $path] = $this->orderConArchivos();

        $this->deleteJson("/api/v1/admin/storage/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('code', $order->code);

        $this->assertNull($order->fresh());
        $this->assertNull($ticket->fresh());
        $this->assertNull($photo->fresh());

        Storage::disk('public')->assertExists($path);
        Queue::assertPushed(DeleteStoredFile::class, 1);
        $intent = PendingFileDeletion::sole();
        $this->assertSame($path, $intent->path);
        $this->assertSame('admin_order_deleted', $intent->reason);
        $this->assertNull($intent->completed_at);

        $log = ActivityLog::where('action', 'admin_order_deleted')->sole();
        $this->assertSame($order->id, $log->entity_id);
        $this->assertSame('order', $log->entity_type);
    }

    // ── Entidad finalizada: 409 sólo después de resolver el segmento ───────

    #[Test]
    public function entidad_finalizada_responde_409_y_segmento_invalido_gana_404(): void
    {
        Sanctum::actingAs($this->admin());
        [$pallet, $base, $paths] = $this->palletConArchivos('done');
        [$order, $ticket, $photo, $orderPath] = $this->orderConArchivos('done');

        $this->deleteJson("/api/v1/admin/storage/pallets/{$pallet->id}")
            ->assertConflict()
            ->assertExactJson(['message' => 'El pallet está finalizado. Reabrilo antes de eliminarlo.']);
        $this->deleteJson("/api/v1/admin/storage/orders/{$order->id}")
            ->assertConflict()
            ->assertExactJson(['message' => 'El pedido está finalizado. Reabrilo antes de eliminarlo.']);

        // Con segmento inválido la guarda responde 404 antes de que el
        // dominio pueda evaluar el 409.
        $this->deleteJson('/api/v1/admin/storage/pallets/abc')->assertNotFound();
        $this->deleteJson('/api/v1/admin/storage/orders/abc')->assertNotFound();

        // Cero efectos: filas, archivos, auditoría, jobs e intenciones.
        $this->assertNotNull($pallet->fresh());
        $this->assertNotNull($base->fresh());
        $this->assertNotNull($order->fresh());
        $this->assertNotNull($ticket->fresh());
        $this->assertNotNull($photo->fresh());
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        Storage::disk('public')->assertExists($orderPath);
        $this->assertDatabaseCount('pending_file_deletions', 0);
        Queue::assertNotPushed(DeleteStoredFile::class);
    }
}
