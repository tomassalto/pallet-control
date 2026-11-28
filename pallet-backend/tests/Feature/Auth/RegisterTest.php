<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Usuario Nuevo',
            'email' => 'nuevo@example.com',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
        ], $overrides);
    }

    public function test_primer_registro_crea_superadmin_con_token(): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('user.email', 'nuevo@example.com')
            ->assertJsonPath('user.role', 'superadmin')
            ->assertJsonStructure(['user' => ['id', 'name', 'email', 'role'], 'token', 'message']);

        $user = User::where('email', 'nuevo@example.com')->sole();
        $this->assertTrue($user->isSuperAdmin());
        $this->assertTrue($user->is_active);
        // Sin verificación de email (H-052): el campo queda NULL, como
        // siempre fue el comportamiento efectivo del alta.
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check('secreto123', $user->password));
    }

    public function test_registro_posterior_crea_usuario_sin_rol_con_token(): void
    {
        User::factory()->superadmin()->create();

        $this->postJson('/api/v1/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('user.role', null)
            ->assertJsonStructure(['user', 'token', 'message']);

        $user = User::where('email', 'nuevo@example.com')->sole();
        $this->assertNull($user->role);
        $this->assertFalse($user->hasRole());
        $this->assertTrue($user->is_active);
        $this->assertNull($user->email_verified_at);
    }

    public function test_registro_deshabilitado_rechaza_altas_pero_permite_el_primero(): void
    {
        config(['app.registration_enabled' => false]);

        // Sin usuarios, el primer registro siempre se permite (crea el superadmin).
        $this->postJson('/api/v1/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('user.role', 'superadmin');

        // Con al menos un usuario, el registro público queda cerrado.
        $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => 'otro@example.com',
        ]))
            ->assertForbidden()
            ->assertJsonPath('message', 'El registro de nuevos usuarios está deshabilitado.');

        $this->assertSame(1, User::count());
    }

    public function test_registro_con_email_duplicado_devuelve_422(): void
    {
        User::factory()->create(['email' => 'nuevo@example.com']);

        $this->postJson('/api/v1/auth/register', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, User::count());
    }
}
