<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CustomerStoreContractTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAJE_SIN_ROL = 'Tu cuenta está pendiente de activación. Un administrador debe asignarte un rol antes de poder realizar cambios.';

    private const MENSAJE_INACTIVO = 'Credenciales inválidas.';

    private function usuarioConRol(): User
    {
        return User::factory()->withRole()->create();
    }

    private function usuarioSinRol(): User
    {
        return User::factory()->create();
    }

    // ── a. Autenticación y autorización antes que la validación ────────────

    #[Test]
    public function sin_auth_devuelve_401_aun_con_cuerpo_invalido(): void
    {
        $this->postJson('/api/v1/customers', [])
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->postJson('/api/v1/customers', ['name' => 'X'])
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    #[Test]
    public function usuario_inactivo_devuelve_401_aun_con_cuerpo_invalido(): void
    {
        Sanctum::actingAs(User::factory()->withRole()->inactive()->create());

        $this->postJson('/api/v1/customers', [])
            ->assertUnauthorized()
            ->assertExactJson(['message' => self::MENSAJE_INACTIVO]);

        $this->postJson('/api/v1/customers', ['name' => str_repeat('a', 300)])
            ->assertUnauthorized()
            ->assertExactJson(['message' => self::MENSAJE_INACTIVO]);
    }

    #[Test]
    public function sin_rol_devuelve_403_aun_con_cuerpo_invalido(): void
    {
        Sanctum::actingAs($this->usuarioSinRol());

        $this->postJson('/api/v1/customers', [])
            ->assertForbidden()
            ->assertExactJson(['message' => self::MENSAJE_SIN_ROL]);

        // La autorización precede a la validación: body inválido sigue dando 403.
        $this->postJson('/api/v1/customers', ['name' => 123, 'quit' => str_repeat('q', 300)])
            ->assertForbidden()
            ->assertExactJson(['message' => self::MENSAJE_SIN_ROL]);

        $this->assertDatabaseCount('customers', 0);
    }

    // ── b. 422 de validación con cuerpo exacto y orden de errores ──────────

    #[Test]
    public function store_body_vacio_devuelve_422(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', [])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.required',
                'errors' => [
                    'name' => ['validation.required'],
                ],
            ]);

        $this->assertSame(['name'], array_keys($response->json('errors')));
        $this->assertDatabaseCount('customers', 0);
    }

    #[Test]
    public function store_name_null_vacio_o_espacios_devuelve_422(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        foreach ([null, '', '   '] as $valor) {
            $this->postJson('/api/v1/customers', ['name' => $valor])
                ->assertUnprocessable()
                ->assertExactJson([
                    'message' => 'validation.required',
                    'errors' => [
                        'name' => ['validation.required'],
                    ],
                ]);
        }

        $this->assertDatabaseCount('customers', 0);
    }

    #[Test]
    public function store_name_no_string_devuelve_422(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', ['name' => 123])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.string',
                'errors' => [
                    'name' => ['validation.string'],
                ],
            ]);

        $this->assertSame(['name'], array_keys($response->json('errors')));
        $this->assertDatabaseCount('customers', 0);
    }

    #[Test]
    public function store_name_largo_devuelve_422(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', ['name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.max.string',
                'errors' => [
                    'name' => ['validation.max.string'],
                ],
            ]);

        $this->assertSame(['name'], array_keys($response->json('errors')));
        $this->assertDatabaseCount('customers', 0);
    }

    #[Test]
    public function store_quit_no_string_o_largo_devuelve_422(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', ['name' => 'Cliente', 'quit' => 123])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.string',
                'errors' => [
                    'quit' => ['validation.string'],
                ],
            ]);
        $this->assertSame(['quit'], array_keys($response->json('errors')));

        $response = $this->postJson('/api/v1/customers', ['name' => 'Cliente', 'quit' => str_repeat('q', 256)])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.max.string',
                'errors' => [
                    'quit' => ['validation.max.string'],
                ],
            ]);
        $this->assertSame(['quit'], array_keys($response->json('errors')));

        $this->assertDatabaseCount('customers', 0);
    }

    #[Test]
    public function store_ambos_campos_invalidos_respeta_orden_de_claves(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', [
            'name' => str_repeat('a', 256),
            'quit' => str_repeat('q', 256),
        ])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.max.string (and 1 more error)',
                'errors' => [
                    'name' => ['validation.max.string'],
                    'quit' => ['validation.max.string'],
                ],
            ]);

        $this->assertSame(['name', 'quit'], array_keys($response->json('errors')));
        $this->assertDatabaseCount('customers', 0);
    }

    #[Test]
    public function store_quit_duplicado_devuelve_422_sin_filas_nuevas(): void
    {
        Sanctum::actingAs($this->usuarioConRol());
        Customer::factory()->create(['name' => 'Existente', 'quit' => 'QUIT-1']);

        $response = $this->postJson('/api/v1/customers', ['name' => 'Nuevo', 'quit' => 'QUIT-1'])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'validation.unique',
                'errors' => [
                    'quit' => ['validation.unique'],
                ],
            ]);

        $this->assertSame(['quit'], array_keys($response->json('errors')));
        $this->assertDatabaseCount('customers', 1);
    }

    #[Test]
    public function store_name_duplicado_choca_con_unique_de_base(): void
    {
        Sanctum::actingAs($this->usuarioConRol());
        Customer::factory()->create(['name' => 'Cliente Repetido', 'quit' => 'Q-1']);

        // `name` no tiene regla `unique` en validación: el duplicado pasa la
        // validación y la constraint UNIQUE de la tabla produce un 500
        // genérico del handler. Comportamiento vigente, documentado como
        // defecto aparte (no se corrige en este bloque).
        $response = $this->postJson('/api/v1/customers', ['name' => 'Cliente Repetido', 'quit' => 'Q-2'])
            ->assertStatus(500)
            ->assertJsonPath('message', 'Ocurrió un error inesperado.');

        $errorId = $response->json('error_id');
        $this->assertIsString($errorId);
        $this->assertNotSame('', $errorId);
        $this->assertSame($errorId, $response->headers->get('X-Error-Id'));

        $this->assertDatabaseCount('customers', 1);
    }

    // ── c. Alta válida: 201 y cuerpo actual ─────────────────────────────────

    #[Test]
    public function store_valido_devuelve_201_con_el_modelo(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', [
            'name' => 'Cliente SA',
            'quit' => 'QUIT-9',
        ])->assertCreated();

        $customer = Customer::query()->sole();
        $this->assertSame('Cliente SA', $customer->name);
        $this->assertSame('QUIT-9', $customer->quit);

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'quit', 'created_at', 'updated_at'],
            array_keys($response->json())
        );
        $this->assertSame($customer->id, $response->json('id'));
        $this->assertSame('Cliente SA', $response->json('name'));
        $this->assertSame('QUIT-9', $response->json('quit'));
        $this->assertNotNull($response->json('created_at'));
        $this->assertNotNull($response->json('updated_at'));
    }

    #[Test]
    public function store_quit_ausente_null_o_vacio_crea_con_quit_null(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $this->postJson('/api/v1/customers', ['name' => 'Sin Quit'])
            ->assertCreated()
            ->assertJsonPath('quit', null);

        $this->postJson('/api/v1/customers', ['name' => 'Quit Null', 'quit' => null])
            ->assertCreated()
            ->assertJsonPath('quit', null);

        // ConvertEmptyStringsToNull: '' llega como null y `nullable` lo admite.
        $this->postJson('/api/v1/customers', ['name' => 'Quit Vacio', 'quit' => ''])
            ->assertCreated()
            ->assertJsonPath('quit', null);

        $this->assertSame(3, Customer::query()->whereNull('quit')->count());
    }

    #[Test]
    public function store_ignora_campos_fuera_del_allowlist(): void
    {
        Sanctum::actingAs($this->usuarioConRol());

        $response = $this->postJson('/api/v1/customers', [
            'name' => 'Cliente Base',
            'quit' => 'Q-7',
            'role' => 'admin',
            'id' => 9999,
            'is_active' => false,
            'orders' => [],
        ])->assertCreated();

        $customer = Customer::query()->sole();
        $this->assertSame('Cliente Base', $customer->name);
        $this->assertSame('Q-7', $customer->quit);

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'quit', 'created_at', 'updated_at'],
            array_keys($response->json())
        );
    }
}
