<?php

namespace Tests\Integration\Postgres;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PalletBase;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * H-050 — contrato objetivo en PostgreSQL de los 2 bindings implícitos
 * restantes sobre PKs bigint: {customer} (GET show) y {item} (PATCH
 * update de OrderItemController), vía el trait
 * App\Models\Concerns\RejectsInvalidIntegerRouteBindings (D-033).
 *
 * Antes del trait, un segmento no numérico llegaba a la comparación
 * `id = '...'` contra bigint y PostgreSQL abortaba con
 * SQLSTATE[22P02]/[22003] → 500 genérico (GET customers/{customer} y
 * PATCH order-items/{item} quedaron caracterizados en
 * BigintRouteBindingCharacterizationTest). Estos tests acreditan que
 * ahora el segmento se rechaza en el binding con
 * ModelNotFoundException (404) sin emitir la consulta por PK: sin
 * excepciones de clase 22 y sin 5xx.
 *
 * La matriz exhaustiva segmento × ruta y las regresiones de R-05 viven
 * en el espejo SQLite
 * (tests/Feature/Routing/CustomerItemRouteBindingContractTest); acá se
 * cubren rutas representativas en ambos motores.
 */
#[Group('postgres')]
class CustomerItemRouteBindingContractTest extends TestCase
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
    }

    private function usuario(): User
    {
        return User::factory()->withRole()->create();
    }

    /**
     * Ejecuta el request sin el handler global para observar la excepción
     * real del binding (restaura el handler al salir).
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

    // ── {customer}/{item}: segmentos inválidos → 404, sin query ni 22P02 ──

    #[Test]
    public function segmentos_invalidos_devuelven_404_sin_consultar_bigint(): void
    {
        Sanctum::actingAs($this->usuario());
        Customer::factory()->create();
        $item = OrderItem::factory()->create(['qty' => 10]);
        $base = PalletBase::factory()->create();
        $base->orderItems()->attach($item->id, ['qty' => 4]);

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (self::SEGMENTOS_INVALIDOS as $seg) {
            // La excepción real es ModelNotFoundException: ninguna
            // QueryException de clase 22 llega a producirse.
            $e = $this->excepcionDe(fn () => $this->getJson("/api/v1/customers/{$seg}"));
            $this->assertInstanceOf(ModelNotFoundException::class, $e, "GET customers/{$seg}");
            $this->getJson("/api/v1/customers/{$seg}")->assertNotFound("GET customers/{$seg}");

            $e = $this->excepcionDe(fn () => $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5]));
            $this->assertInstanceOf(ModelNotFoundException::class, $e, "PATCH order-items/{$seg}");
            $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5])
                ->assertNotFound("PATCH order-items/{$seg}");
        }

        // Prueba de no-consulta: el binding rechaza antes de emitir la
        // comparación por PK en ninguna de las dos tablas.
        $this->assertSinConsultasA($consultas, 'customers');
        $this->assertSinConsultasA($consultas, 'order_items');

        // Cero efectos laterales: cantidades, asignaciones y auditoría
        // intactas aunque el payload pretendía cambiarlas.
        $fresh = $item->fresh();
        $this->assertSame(10, (int) $fresh->qty);
        $this->assertDatabaseHas('pallet_base_order_items', [
            'order_item_id' => $item->id, 'qty' => 4,
        ]);
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    // ── Ids numéricos: contraste con el segmento inválido ─────────────────

    #[Test]
    public function segmentos_numericos_inexistentes_consultan_y_devuelven_404(): void
    {
        Sanctum::actingAs($this->usuario());
        Customer::factory()->create();
        OrderItem::factory()->create();

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (self::SEGMENTOS_NUMERICOS as $seg) {
            $this->getJson("/api/v1/customers/{$seg}")->assertNotFound("GET customers/{$seg}");
            $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5])
                ->assertNotFound("PATCH order-items/{$seg}");
        }

        // Un id bien formado sí emite la consulta por PK (bigint válido)
        // y el binding devuelve null → 404, nunca 22P02/22003.
        $this->assertConConsultasA($consultas, 'customers');
        $this->assertConConsultasA($consultas, 'order_items');
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    // ── Flujos válidos representativos ─────────────────────────────────────

    #[Test]
    public function ids_validos_conservan_el_flujo_normal(): void
    {
        Sanctum::actingAs($this->usuario());
        $customer = Customer::factory()->create();
        $order = Order::factory()->create(['customer_id' => $customer->id]);
        $item = OrderItem::factory()->for($order)->create(['qty' => 10]);

        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('id', $customer->id)
            ->assertJsonPath('orders.0.id', $order->id);

        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 14])
            ->assertOk()
            ->assertJsonPath('qty', 14);

        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'qty' => 14]);
        $this->assertGreaterThan(0, DB::table('activity_logs')->count());
    }

    // ── Precedencias conservadas en PostgreSQL ─────────────────────────────

    #[Test]
    public function precedencias_auth_binding_rol_se_conservan(): void
    {
        // Anónimo: auth:sanctum gana → 401, con id válido o inválido.
        $this->getJson('/api/v1/customers/abc')->assertUnauthorized();
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 5])->assertUnauthorized();

        $customer = Customer::factory()->create();
        $item = OrderItem::factory()->create();

        // Inactivo: binding antes que user.active → 404 inválido / 401 válido.
        Sanctum::actingAs(User::factory()->inactive()->withRole()->create());
        $this->getJson('/api/v1/customers/abc')->assertNotFound();
        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Credenciales inválidas.']);
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 5])->assertNotFound();
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 5])
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Credenciales inválidas.']);

        // Sin rol: GET pasa has.role (inválido → 404, válido → 200);
        // PATCH exige rol (inválido → 404, válido → 403).
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/customers/abc')->assertNotFound();
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk();
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 5])->assertNotFound();
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 5])
            ->assertForbidden()
            ->assertJsonPath('message', 'Tu cuenta está pendiente de activación. Un administrador debe asignarte un rol antes de poder realizar cambios.');

        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    #[Test]
    public function payload_invalido_y_dominio_conservan_su_contrato(): void
    {
        Sanctum::actingAs($this->usuario());
        $orderDone = Order::factory()->done()->create();
        $itemDone = OrderItem::factory()->for($orderDone)->create(['qty' => 10]);
        $item = OrderItem::factory()->create(['qty' => 10]);
        $base = PalletBase::factory()->create();
        $base->orderItems()->attach($item->id, ['qty' => 8]);

        // Item inválido/inexistente gana al 422 del Form Request y al
        // 409 de dominio.
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 'no-numero'])->assertNotFound();
        $this->patchJson('/api/v1/order-items/99999', [])->assertNotFound();
        $this->patchJson("/api/v1/order-items/{$itemDone->id}", ['qty' => 'no-numero'])->assertUnprocessable();

        // Con binding válido: payload inválido → 422; dominio → 409.
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => -1, 'status' => 'cancelled'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['qty', 'status']);
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 4])
            ->assertConflict()
            ->assertJsonPath('assigned', 8)
            ->assertJsonPath('requested', 4);
        $this->patchJson("/api/v1/order-items/{$itemDone->id}", ['qty' => 20])
            ->assertConflict()
            ->assertJsonPath('message', 'El pedido está finalizado. Reabrilo antes de modificarlo.');

        $this->assertSame(10, (int) $item->fresh()->qty);
        $this->assertSame(10, (int) $itemDone->fresh()->qty);
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    // ── Casos límite del filtro (contrato D-033) ───────────────────────────

    #[Test]
    public function segmentos_limite_del_filtro_conservan_su_semantica(): void
    {
        Sanctum::actingAs($this->usuario());
        $customer = Customer::factory()->create();
        $item = OrderItem::factory()->create(['qty' => 10]);

        // filter_var acepta '+' y espacios alrededor del número.
        $this->getJson('/api/v1/customers/+' . $customer->id)->assertOk();
        $this->getJson('/api/v1/customers/%20' . $customer->id)->assertOk();
        $this->patchJson('/api/v1/order-items/+' . $item->id, ['qty' => 12])->assertOk();
        $this->patchJson('/api/v1/order-items/%20' . $item->id, ['qty' => 14])->assertOk();

        // Rechaza ceros a la izquierda → 404.
        foreach (['0' . $customer->id, '00' . $customer->id] as $seg) {
            $this->getJson("/api/v1/customers/{$seg}")->assertNotFound("customer rechazado {$seg}");
        }
        foreach (['0' . $item->id, '00' . $item->id] as $seg) {
            $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5])
                ->assertNotFound("item rechazado {$seg}");
        }
    }
}
