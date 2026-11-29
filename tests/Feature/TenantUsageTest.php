<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesOpenAI;
use Tests\TestCase;

class TenantUsageTest extends TestCase
{
    use FakesOpenAI;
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

        $this->fakeOpenAI();
    }

    public function test_dashboard_splits_monthly_usage_by_tenant(): void
    {
        $limited = $this->tenant('loja-a', 2000);
        $open = $this->tenant('loja-b');

        $this->spend($limited, 1500);
        $this->spend($open, 40);

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ]);

        $this->get('/admin')
            ->assertOk()
            ->assertSee('loja-a')
            ->assertSee('loja-b')
            ->assertSee('1,500 / 2,000')
            ->assertSee('Sem limite');
    }

    public function test_message_is_rejected_when_monthly_quota_is_already_reached(): void
    {
        $tenant = $this->tenant('loja-cota', 10);
        $this->spend($tenant, 10);

        $response = $this->postJson('/api/chat/message', [
            'message' => 'qual o prazo?',
            'tenant_slug' => 'loja-cota',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('error', 'A cota mensal de tokens deste agente foi atingida.');
        Http::assertNothingSent();
        $this->assertSame(1, Message::query()->count());
    }

    public function test_tenant_without_quota_can_send_a_message(): void
    {
        $this->tenant('loja-livre');

        $this->postJson('/api/chat/message', [
            'message' => 'olá',
            'tenant_slug' => 'loja-livre',
        ])->assertOk();

        Http::assertSentCount(1);
    }

    public function test_tokens_from_the_previous_month_do_not_count(): void
    {
        $tenant = $this->tenant('loja-mes', 10);
        $this->spend($tenant, 100, now()->subMonth());

        $this->postJson('/api/chat/message', [
            'message' => 'olá',
            'tenant_slug' => 'loja-mes',
        ])->assertOk();

        Http::assertSentCount(1);
    }

    public function test_admin_can_save_and_clear_the_monthly_quota(): void
    {
        $tenant = $this->tenant('loja-form');

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ]);

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, '500'))
            ->assertRedirect();

        $tenant->refresh();
        $this->assertSame(500, $tenant->monthlyTokenQuota());

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, ''))
            ->assertRedirect();

        $tenant->refresh();
        $this->assertNull($tenant->monthlyTokenQuota());
    }

    private function tenant(string $slug, ?int $quota = null): Tenant
    {
        return Tenant::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'system_prompt' => 'Prompt '.$slug,
            'is_active' => true,
            'settings' => $quota === null ? [] : ['monthly_token_quota' => $quota],
        ]);
    }

    private function spend(Tenant $tenant, int $tokens, mixed $when = null): void
    {
        $conversation = Conversation::query()->create([
            'tenant_id' => $tenant->id,
            'source' => 'test',
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => 'resposta',
            'total_tokens' => $tokens,
        ]);

        if ($when !== null) {
            $conversation->forceFill(['created_at' => $when, 'updated_at' => $when])->save();
            $message->forceFill(['created_at' => $when, 'updated_at' => $when])->save();
        }
    }

    /** @return array<string, mixed> */
    private function form(Tenant $tenant, string $quota): array
    {
        return [
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'is_active' => '1',
            'system_prompt' => $tenant->system_prompt,
            'monthly_token_quota' => $quota,
        ];
    }
}
