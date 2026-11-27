<?php

namespace Tests\Integration\Postgres;

use App\Models\Order;
use App\Models\OrderTicket;
use App\Models\OrderTicketPhoto;
use App\Models\Pallet;
use App\Models\PalletBase;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Throwable;

/**
 * H-050 — CARACTERIZACIÓN (PostgreSQL) de los route bindings y
 * parámetros escalares sobre PKs bigint que SIGUEN vulnerables tras la
 * corrección por familias.
 *
 * ATENCIÓN: estos tests acreditan el comportamiento DEFECTUOSO vigente —
 * el {id} con type-hint int de Admin Storage produce TypeError de
 * coerción PHP → 500 genérico en AMBOS motores (no es QueryException ni
 * depende del motor). Las rutas /auth/verify/{id} y /auth/email/resend
 * apuntan a métodos inexistentes (Error → 500, hallazgo H-052).
 *
 * Familias ya corregidas con contrato propio (404, sin QueryException)
 * y fuera de esta caracterización: {pendingItem}
 * (`PendingItemRouteBindingTest`), la familia admin
 * {user}/{missingItemRequest}, el núcleo {order}/{pallet},
 * {ticket}/{photo} de tickets, los 4 bindings implícitos {base} de
 * PalletBaseController, las 5 resoluciones manuales {base}/{photo}
 * de fotos y anotaciones y los 2 bindings implícitos {customer}/{item}
 * (`AdminRouteBindingContractTest`,
 * `OrderPalletRouteBindingContractTest`,
 * `TicketPhotoRouteBindingContractTest`,
 * `PalletBaseRouteBindingContractTest`,
 * `ManualPhotoParameterContractTest` y
 * `CustomerItemRouteBindingContractTest`, trait
 * `RejectsInvalidIntegerRouteBindings`, D-033). Sólo queda el {id} int
 * de Admin Storage como binding bigint desprotegido.
 *
 * La captura con withoutExceptionHandling prueba el origen real de cada
 * 500 (TypeError o Error): ningún 500 de otro origen queda oculto.
 * Divergencias con SQLite: ver tests/Feature/Routing.
 */
#[Group('postgres')]
class BigintRouteBindingCharacterizationTest extends TestCase
{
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
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * Ejecuta el request sin el handler global para observar la excepción
     * real que originaría la respuesta, y restaura el handler al salir.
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

    private function afirmar500Generico($response, string $contexto): void
    {
        $response->assertStatus(500, $contexto)
            ->assertJsonPath('message', 'Ocurrió un error inesperado.')
            ->assertJsonStructure(['error_id'])
            ->assertHeader('X-Error-Id');
    }

    // ── {id} con type-hint int: TypeError, no QueryException ───────────────

    public function test_storage_delete_con_type_hint_int_falla_por_type_error(): void
    {
        Sanctum::actingAs($this->admin());

        // No es un QueryException: PHP rechaza el segmento al coaccionar
        // `int $id`. El 500 es independiente del motor (SQLite igual).
        $e = $this->excepcionDe(fn () => $this->deleteJson('/api/v1/admin/storage/pallets/abc'));
        $this->assertInstanceOf(\TypeError::class, $e);
        $this->afirmar500Generico($this->deleteJson('/api/v1/admin/storage/pallets/abc'), 'DELETE storage/pallets/abc');

        $e = $this->excepcionDe(fn () => $this->deleteJson('/api/v1/admin/storage/orders/abc'));
        $this->assertInstanceOf(\TypeError::class, $e);
        $this->afirmar500Generico($this->deleteJson('/api/v1/admin/storage/orders/abc'), 'DELETE storage/orders/abc');

        // '-1' sí coacciona a int y llega al whereKey: 404 limpio.
        $this->deleteJson('/api/v1/admin/storage/pallets/-1')->assertNotFound();

        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    // ── Pertenencia de hijos anidados ──────────────────────────────────────

    public function test_hijo_ajeno_al_padre_no_se_resuelve_como_propio(): void
    {
        Sanctum::actingAs(User::factory()->withRole()->create());
        $orderA = Order::factory()->create();
        $orderB = Order::factory()->create();
        $ticketAjeno = OrderTicket::create(['order_id' => $orderB->id, 'code' => 'AJENO']);
        $ticketPropio = OrderTicket::create(['order_id' => $orderA->id, 'code' => 'PROPIO']);
        $photoAjena = OrderTicketPhoto::create([
            'ticket_id' => $ticketAjeno->id,
            'path' => 'x.webp',
            'original_name' => 'x',
            'order_index' => 0,
        ]);

        $palletA = Pallet::factory()->create();
        $palletB = Pallet::factory()->create();
        $baseAjena = PalletBase::factory()->for($palletB)->create();

        // El binding resuelve por id global; la pertenencia la rechaza el
        // controlador/servicio con 404 — no se opera sobre el hijo ajeno.
        $this->deleteJson("/api/v1/orders/{$orderA->id}/tickets/{$ticketAjeno->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Ticket no encontrado');

        $this->getJson("/api/v1/orders/{$orderA->id}/tickets/{$ticketPropio->id}/photos/{$photoAjena->id}/ocr-status")
            ->assertNotFound();

        $this->patchJson("/api/v1/pallets/{$palletA->id}/bases/{$baseAjena->id}", ['name' => 'x'])
            ->assertNotFound();

        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    // ── Escalares, restricciones y ruta muerta ─────────────────────────────

    public function test_token_ean_y_ruta_muerta(): void
    {
        // {token} tiene regex: el 404 sale del matching, antes del throttle.
        $this->getJson('/api/v1/public/orders/abc')->assertNotFound();
        // {ean} escalar saneado a dígitos: sin comparación bigint.
        $this->getJson('/api/v1/products/by-ean/abc')->assertNotFound();

        // Ruta registrada hacia método inexistente (hallazgo separado):
        // Error de "undefined method", no QueryException — 500 en ambos motores.
        $e = $this->excepcionDe(fn () => $this->getJson('/api/v1/auth/verify/abc'));
        $this->assertInstanceOf(\Error::class, $e);
        $this->getJson('/api/v1/auth/verify/abc')->assertStatus(500);
    }
}
