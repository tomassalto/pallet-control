<?php

namespace Tests\Feature\Routing;

use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\OrderItemController;
use App\Models\Concerns\RejectsInvalidIntegerRouteBindings;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PalletBase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * H-050 — contrato objetivo (SQLite) de los 2 bindings implícitos
 * restantes sobre PKs bigint: {customer} (GET show) y {item}
 * (PATCH update de OrderItemController), vía el trait
 * App\Models\Concerns\RejectsInvalidIntegerRouteBindings (D-033).
 *
 * Un segmento que no es un entero no negativo dentro del rango bigint
 * debe responder 404 antes de consultar la tabla — en SQLite el 404 ya
 * salía de la comparación sin error de tipo, pero emitía la query;
 * en PostgreSQL esa misma comparación abortaba con SQLSTATE[22P02]/
 * [22003] → 500 (espejo en tests/Integration/Postgres).
 *
 * Precedencia vigente que estos tests fijan:
 * auth:sanctum (401) → SubstituteBindings (404) → user.active (401) →
 * has.role (GET libre / escritura 403) → Form Request / controlador.
 *
 * Son las dos últimas rutas con binding implícito sin protección de la
 * matriz H-050: el {id} int de Admin Storage queda fuera del trait por
 * forma de defecto distinta (TypeError en ambos motores) y sigue en la
 * caracterización. Las regresiones de R-05 (cantidades asignadas,
 * conflictos de estado, inmutabilidad del pedido done) se ejercitan
 * acá sobre el binding ya protegido.
 */
class CustomerItemRouteBindingContractTest extends TestCase
{
    use RefreshDatabase;

    private const SEGMENTOS_INVALIDOS = ['abc', '12abc', '1.5', '-1', '01', '99999999999999999999', '9223372036854775808'];

    private const SEGMENTOS_NUMERICOS = ['0', '99999', '9223372036854775807'];

    private function usuario(): User
    {
        return User::factory()->withRole()->create();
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
     * Toda ruta de la familia debe declarar el parámetro con el
     * type-hint del modelo esperado: es lo que convierte el segmento en
     * binding implícito (y por tanto en el alcance del trait). Una ruta
     * futura con el parámetro escalar, renombrado o ligado a otro
     * modelo rompe este test.
     */
    private function assertBindingTipado($route, string $parametro, string $modelo): void
    {
        $uri = $route->uri();

        $this->assertSame(
            $modelo,
            $this->tipoParametro($route, $parametro),
            "{$uri} :: \${$parametro} debe ser {$modelo}"
        );
    }

    // ── Inventario automático y test estructural ───────────────────────────

    #[Test]
    public function las_rutas_de_la_familia_estan_cubiertas_por_el_binding_esperado(): void
    {
        $this->assertContains(
            RejectsInvalidIntegerRouteBindings::class,
            class_uses_recursive(Customer::class),
            'Customer debe usar RejectsInvalidIntegerRouteBindings'
        );
        $this->assertContains(
            RejectsInvalidIntegerRouteBindings::class,
            class_uses_recursive(OrderItem::class),
            'OrderItem debe usar RejectsInvalidIntegerRouteBindings'
        );

        $rutasCustomer = [];
        $rutasItem = [];

        foreach (Route::getRoutes() as $route) {
            if (in_array('customer', $route->parameterNames(), true)) {
                $rutasCustomer[] = $route;
            }
            if (in_array('item', $route->parameterNames(), true)) {
                $rutasItem[] = $route;
            }
        }

        // Exactamente un binding implícito por modelo: con esto el
        // inventario H-050 queda sin bindings bigint desprotegidos.
        $this->assertCount(1, $rutasCustomer, 'Se esperaba 1 ruta con {customer}');
        $this->assertCount(1, $rutasItem, 'Se esperaba 1 ruta con {item}');

        $routeCustomer = $rutasCustomer[0];
        $this->assertSame('api/v1/customers/{customer}', $routeCustomer->uri());
        $this->assertSame(CustomerController::class . '@show', $routeCustomer->getActionName());
        $this->assertBindingTipado($routeCustomer, 'customer', Customer::class);
        $this->assertContains('GET', $routeCustomer->methods());

        $routeItem = $rutasItem[0];
        $this->assertSame('api/v1/order-items/{item}', $routeItem->uri());
        $this->assertSame(OrderItemController::class . '@update', $routeItem->getActionName());
        $this->assertBindingTipado($routeItem, 'item', OrderItem::class);
        $this->assertContains('PATCH', $routeItem->methods());
    }

    // ── {customer}/{item}: segmentos inválidos → 404 sin consultar ─────────

    #[Test]
    public function segmentos_invalidos_devuelven_404_sin_consultar(): void
    {
        Sanctum::actingAs($this->usuario());
        Customer::factory()->create();
        $item = OrderItem::factory()->create(['qty' => 10]);
        $base = PalletBase::factory()->create();
        $base->orderItems()->attach($item->id, ['qty' => 4]);

        $customersAntes = Customer::count();
        $itemsAntes = OrderItem::count();

        $consultas = [];
        $this->capturarConsultas($consultas);

        foreach (self::SEGMENTOS_INVALIDOS as $seg) {
            $this->getJson("/api/v1/customers/{$seg}")->assertNotFound("GET customers/{$seg}");
            $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5])
                ->assertNotFound("PATCH order-items/{$seg}");
        }

        // El rechazo ocurre en el binding: ninguna consulta toca
        // customers ni order_items.
        $this->assertSinConsultasA($consultas, 'customers');
        $this->assertSinConsultasA($consultas, 'order_items');

        // Cero efectos laterales: filas intactas (incluida la
        // asignación del item) y cero activity logs.
        $this->assertSame($customersAntes, Customer::count());
        $this->assertSame($itemsAntes, OrderItem::count());
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'qty' => 10]);
        $this->assertDatabaseHas('pallet_base_order_items', [
            'order_item_id' => $item->id, 'qty' => 4,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    #[Test]
    public function id_invalido_no_cambia_cantidades_ni_genera_actividad(): void
    {
        Sanctum::actingAs($this->usuario());
        $item = OrderItem::factory()->create([
            'qty' => 10,
            'status' => 'pending',
            'done_qty' => 3,
        ]);
        $base = PalletBase::factory()->create();
        $base->orderItems()->attach($item->id, ['qty' => 4]);

        // Payload que, si alcanzara el servicio, cambiaría todo: el
        // binding lo rechaza antes.
        foreach (self::SEGMENTOS_INVALIDOS as $seg) {
            $this->patchJson("/api/v1/order-items/{$seg}", [
                'qty' => 99,
                'status' => 'done',
                'done_qty' => 99,
            ])->assertNotFound("PATCH order-items/{$seg}");
        }

        $fresh = $item->fresh();
        $this->assertSame(10, (int) $fresh->qty);
        $this->assertSame(3, (int) $fresh->done_qty);
        $this->assertSame('pending', $fresh->status);
        $this->assertDatabaseHas('pallet_base_order_items', [
            'order_item_id' => $item->id, 'qty' => 4,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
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
            // '0' y los enteros fuera de rango de filas pasan la guarda
            // del trait (son enteros ≥ 0 válidos para filter_var) y sí
            // consultan.
            $this->getJson("/api/v1/customers/{$seg}")->assertNotFound("GET customers/{$seg}");
            $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5])
                ->assertNotFound("PATCH order-items/{$seg}");
        }

        // Contraste con el segmento inválido: un id bien formado emite
        // la consulta por PK y el binding devuelve null → 404.
        $this->assertConConsultasA($consultas, 'customers');
        $this->assertConConsultasA($consultas, 'order_items');
        $this->assertDatabaseCount('activity_logs', 0);
    }

    // ── Casos límite del filtro (contrato D-033) ───────────────────────────

    #[Test]
    public function segmentos_limite_del_filtro_conservan_su_semantica(): void
    {
        Sanctum::actingAs($this->usuario());
        $customer = Customer::factory()->create();
        $item = OrderItem::factory()->create(['qty' => 10]);

        // filter_var acepta signo '+' y espacios alrededor del número:
        // se normalizan al id y el binding resuelve → flujo normal.
        $this->getJson('/api/v1/customers/+' . $customer->id)->assertOk();
        $this->getJson('/api/v1/customers/%20' . $customer->id)->assertOk();
        $this->patchJson('/api/v1/order-items/+' . $item->id, ['qty' => 12])->assertOk();
        $this->patchJson('/api/v1/order-items/%20' . $item->id, ['qty' => 14])->assertOk();

        // Rechaza ceros a la izquierda → 404 sin consultar.
        foreach (['0' . $customer->id, '00' . $customer->id] as $seg) {
            $this->getJson("/api/v1/customers/{$seg}")->assertNotFound("customer rechazado {$seg}");
        }
        foreach (['0' . $item->id, '00' . $item->id] as $seg) {
            $this->patchJson("/api/v1/order-items/{$seg}", ['qty' => 5])
                ->assertNotFound("item rechazado {$seg}");
        }
    }

    // ── Flujos válidos representativos ─────────────────────────────────────

    #[Test]
    public function customer_valido_devuelve_200_con_sus_pedidos(): void
    {
        Sanctum::actingAs($this->usuario());
        $customer = Customer::factory()->create();
        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('id', $customer->id)
            ->assertJsonPath('orders.0.id', $order->id);
    }

    #[Test]
    public function item_valido_actualiza_campos_y_registra_auditoria(): void
    {
        Sanctum::actingAs($this->usuario());
        $item = OrderItem::factory()->create([
            'qty' => 10,
            'status' => 'pending',
            'done_qty' => 0,
        ]);

        $this->patchJson("/api/v1/order-items/{$item->id}", [
            'qty' => 14,
            'status' => 'done',
            'done_qty' => 14,
        ])->assertOk()
            ->assertJsonPath('qty', 14)
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('done_qty', 14);

        $this->assertDatabaseHas('order_items', [
            'id' => $item->id,
            'qty' => 14,
            'status' => 'done',
            'done_qty' => 14,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'item_quantity_changed',
            'entity_type' => 'order_item',
            'entity_id' => $item->id,
        ]);
    }

    // ── Regresiones R-05 sobre el binding ya protegido ─────────────────────

    #[Test]
    public function reduccion_por_debajo_de_lo_asignado_sigue_409_sin_efectos(): void
    {
        Sanctum::actingAs($this->usuario());
        $item = OrderItem::factory()->create(['qty' => 10]);
        $base = PalletBase::factory()->create();
        $base->orderItems()->attach($item->id, ['qty' => 8]);

        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 4])
            ->assertConflict()
            ->assertJsonPath('message', 'La cantidad no puede ser menor que las 8 unidades ya asignadas.')
            ->assertJsonPath('assigned', 8)
            ->assertJsonPath('requested', 4);

        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'qty' => 10]);
        $this->assertDatabaseHas('pallet_base_order_items', [
            'order_item_id' => $item->id, 'qty' => 8,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    #[Test]
    public function done_qty_mayor_que_qty_sigue_409(): void
    {
        Sanctum::actingAs($this->usuario());
        $item = OrderItem::factory()->create(['qty' => 10, 'done_qty' => 4]);

        $this->patchJson("/api/v1/order-items/{$item->id}", ['done_qty' => 11])
            ->assertConflict()
            ->assertJsonPath('qty', 10)
            ->assertJsonPath('done_qty', 11);

        $this->assertDatabaseHas('order_items', [
            'id' => $item->id,
            'qty' => 10,
            'done_qty' => 4,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    #[Test]
    public function pedido_finalizado_sigue_409_despues_de_resolver_el_binding(): void
    {
        Sanctum::actingAs($this->usuario());
        $order = Order::factory()->done()->create();
        $item = OrderItem::factory()->for($order)->create(['qty' => 10]);

        // Los bindings resolvieron las entidades reales: la regla de
        // dominio (D-031) responde 409, no el binding.
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 20])
            ->assertConflict()
            ->assertJsonPath('message', 'El pedido está finalizado. Reabrilo antes de modificarlo.');

        // Con id inválido el 404 del binding sigue ganando al 409.
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 20])->assertNotFound();

        $this->assertSame(10, (int) $item->fresh()->qty);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    // ── Precedencias vigentes ──────────────────────────────────────────────

    #[Test]
    public function anonimo_recibe_401_antes_del_binding(): void
    {
        foreach (['abc', '1'] as $seg) {
            $this->getJson("/api/v1/customers/{$seg}")->assertUnauthorized();
            $this->patchJson("/api/v1/order-items/{$seg}", [])->assertUnauthorized();
        }
    }

    #[Test]
    public function inactivo_recibe_el_resultado_del_binding_antes_del_401(): void
    {
        Sanctum::actingAs(User::factory()->inactive()->withRole()->create());
        $customer = Customer::factory()->create();
        $item = OrderItem::factory()->create();

        // El binding precede a user.active: inválido → 404, válido → 401.
        $this->getJson('/api/v1/customers/abc')->assertNotFound();
        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Credenciales inválidas.']);
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 5])->assertNotFound();
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 5])
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Credenciales inválidas.']);
    }

    #[Test]
    public function sin_rol_lee_clientes_pero_el_binding_sigue_activo_en_escritura(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $customer = Customer::factory()->create();
        $item = OrderItem::factory()->create();

        // GET pasa has.role para cualquier autenticado: el binding es
        // el único guardián del segmento — inválido 404, válido 200.
        $this->getJson('/api/v1/customers/abc')->assertNotFound();
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk();

        // PATCH exige rol: inválido → 404 antes del 403; válido → 403.
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 5])->assertNotFound();
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => 5])
            ->assertForbidden()
            ->assertJsonPath('message', 'Tu cuenta está pendiente de activación. Un administrador debe asignarte un rol antes de poder realizar cambios.');
    }

    #[Test]
    public function payload_invalido_no_alcanza_la_validacion_con_item_invalido(): void
    {
        Sanctum::actingAs($this->usuario());
        OrderItem::factory()->create();
        $item = OrderItem::factory()->create();

        // Item inválido/inexistente gana al 422 del Form Request.
        $this->patchJson('/api/v1/order-items/abc', ['qty' => 'no-numero', 'status' => 'xxx'])
            ->assertNotFound();
        $this->patchJson('/api/v1/order-items/99999', [])->assertNotFound();

        // Con binding válido el mismo payload inválido sí es 422.
        $this->patchJson("/api/v1/order-items/{$item->id}", ['qty' => -1, 'status' => 'cancelled'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['qty', 'status']);

        $this->assertDatabaseCount('activity_logs', 0);
    }
}
