<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\TenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
            'is_admin' => true,
        ]);
    }

    public function test_guest_is_redirected_from_dashboard(): void
    {
        $this->get('/admin')->assertRedirect(route('admin.login'));
    }

    public function test_admin_can_login_and_access_dashboard(): void
    {
        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ])->assertRedirect(route('admin.dashboard'));

        $this->get('/admin')->assertOk();
    }

    public function test_admin_can_create_tenant(): void
    {
        $this->loginAsAdmin();

        $response = $this->post('/admin/tenants', [
            'name' => 'Loja Teste',
            'slug' => 'loja-teste',
            'is_active' => '1',
            'system_prompt' => 'Você é o assistente da Loja Teste.',
            'allowed_origins' => "https://loja.test\n",
            'widget_primary_color' => '#112233',
            'widget_greeting' => 'Bem-vindo!',
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('tenants', [
            'slug' => 'loja-teste',
            'name' => 'Loja Teste',
        ]);
    }

    public function test_admin_can_view_conversation_detail(): void
    {
        $this->seed(TenantSeeder::class);

        $tenant = Tenant::query()->where('slug', 'default')->first();

        $conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'source' => 'test',
            'ip_address' => '127.0.0.1',
        ]);

        $this->loginAsAdmin();

        $this->get('/admin/conversations/'.$conversation->uuid)
            ->assertOk()
            ->assertSee($conversation->uuid);
    }

    public function test_admin_can_view_profile_and_change_password(): void
    {
        $this->loginAsAdmin();

        $this->get('/admin/profile')
            ->assertOk()
            ->assertSee('Admin')
            ->assertSee('admin@test.local')
            ->assertSee('Alterar senha');

        $this->put('/admin/profile/password', [
            'current_password' => 'secret-test-password',
            'password' => 'nova-senha-123',
            'password_confirmation' => 'nova-senha-123',
        ])->assertRedirect(route('admin.profile'));

        $this->post('/admin/logout');

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'nova-senha-123',
        ])->assertRedirect(route('admin.dashboard'));
    }

    public function test_password_change_requires_the_current_password(): void
    {
        $this->loginAsAdmin();

        $this->put('/admin/profile/password', [
            'current_password' => 'senha-errada',
            'password' => 'nova-senha-123',
            'password_confirmation' => 'nova-senha-123',
        ])->assertSessionHasErrors('current_password');

        $this->post('/admin/logout');

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ])->assertRedirect(route('admin.dashboard'));
    }

    public function test_a_client_cannot_enter_the_admin_panel(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Loja',
            'slug' => 'loja',
            'system_prompt' => 'Prompt',
            'is_active' => true,
        ]);

        $tenant->users()->create([
            'name' => 'Cliente',
            'email' => 'cliente@loja.test',
            'password' => 'senha-cliente',
        ]);

        $this->post('/admin/login', [
            'email' => 'cliente@loja.test',
            'password' => 'senha-cliente',
        ])->assertSessionHasErrors('email');

        $this->get('/admin')->assertRedirect(route('admin.login'));
    }

    public function test_admin_cannot_enter_the_client_portal(): void
    {
        $this->post('/portal/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ])->assertSessionHasErrors('email');
    }

    public function test_command_creates_an_admin_user(): void
    {
        $this->artisan('admin:create', [
            'email' => 'novo@admin.test',
            'password' => 'senha-admin-123',
        ])->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'novo@admin.test',
            'is_admin' => true,
            'tenant_id' => null,
        ]);
    }

    private function loginAsAdmin(): void
    {
        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ]);
    }
}
