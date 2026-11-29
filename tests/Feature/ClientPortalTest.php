<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_the_portal(): void
    {
        $this->get('/portal')->assertRedirect(route('portal.login'));
    }

    public function test_two_clients_only_reach_their_own_agent(): void
    {
        $alpha = $this->tenant('loja-alpha', 'Loja Alpha', 'Prompt da Alpha', 999);
        $beta = $this->tenant('loja-beta', 'Loja Beta', 'Prompt da Beta', 50);

        $alpha->users()->create([
            'name' => 'Ana',
            'email' => 'ana@loja.test',
            'password' => 'senha-alpha',
        ]);
        $beta->users()->create([
            'name' => 'Bruno',
            'email' => 'bruno@loja.test',
            'password' => 'senha-beta',
        ]);

        $ownConversation = Conversation::query()->create([
            'tenant_id' => $alpha->id,
            'source' => 'widget',
        ]);
        $otherConversation = Conversation::query()->create([
            'tenant_id' => $beta->id,
            'source' => 'widget',
        ]);
        Message::query()->create([
            'conversation_id' => $otherConversation->id,
            'role' => 'user',
            'content' => 'segredo da beta',
        ]);

        $this->post('/portal/login', [
            'email' => 'ana@loja.test',
            'password' => 'senha-alpha',
        ])->assertRedirect(route('portal.home'));

        $this->get('/portal')
            ->assertOk()
            ->assertSee('Prompt da Alpha')
            ->assertDontSee('Prompt da Beta')
            ->assertDontSee('Loja Beta');

        $this->get('/admin')->assertRedirect(route('admin.login'));

        $this->get('/portal/conversations/'.$ownConversation->uuid)->assertOk();
        $this->get('/portal/conversations/'.$otherConversation->uuid)->assertNotFound();
        $this->get('/portal/conversations')->assertOk()->assertDontSee('segredo da beta');

        $this->put('/portal', [
            'system_prompt' => 'Prompt novo da Alpha',
            'allowed_origins' => "https://alpha.test\n",
            'widget_primary_color' => '#112233',
            'widget_greeting' => 'Oi da Alpha',
            'monthly_token_quota' => '1',
        ])->assertRedirect(route('portal.home'));

        $alpha->refresh();
        $beta->refresh();

        $this->assertSame('Prompt novo da Alpha', $alpha->system_prompt);
        $this->assertSame(999, $alpha->monthlyTokenQuota());
        $this->assertSame(['https://alpha.test'], $alpha->getAllowedOrigins());
        $this->assertSame('Prompt da Beta', $beta->system_prompt);
        $this->assertSame(50, $beta->monthlyTokenQuota());
    }

    public function test_admin_can_create_a_portal_user(): void
    {
        User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
            'is_admin' => true,
        ]);

        $tenant = $this->tenant('loja-gamma', 'Loja Gamma', 'Prompt', null);

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ]);

        $this->post('/admin/tenants/'.$tenant->id.'/portal-user', [
            'portal_name' => 'Carla',
            'portal_email' => 'carla@loja.test',
            'portal_password' => 'senha-carla',
        ])->assertRedirect(route('admin.tenants.edit', $tenant));

        $this->assertDatabaseHas('users', [
            'email' => 'carla@loja.test',
            'tenant_id' => $tenant->id,
        ]);

        $this->post('/admin/logout');

        $this->post('/portal/login', [
            'email' => 'carla@loja.test',
            'password' => 'senha-carla',
        ])->assertRedirect(route('portal.home'));
    }

    public function test_user_without_a_tenant_cannot_enter_the_portal(): void
    {
        User::factory()->create([
            'email' => 'solto@example.com',
            'password' => 'senha-solta',
        ]);

        $this->post('/portal/login', [
            'email' => 'solto@example.com',
            'password' => 'senha-solta',
        ])->assertSessionHasErrors('email');
    }

    private function tenant(string $slug, string $name, string $prompt, ?int $quota): Tenant
    {
        return Tenant::query()->create([
            'name' => $name,
            'slug' => $slug,
            'system_prompt' => $prompt,
            'is_active' => true,
            'settings' => $quota === null ? [] : ['monthly_token_quota' => $quota],
        ]);
    }
}
