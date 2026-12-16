<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Tenant;
use App\Services\Chat\CancelPurchaseAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CancelPurchaseTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> requisições recebidas pela OpenAI simulada */
    private array $requests = [];

    public function test_a_site_without_the_option_never_offers_the_action(): void
    {
        $this->fakeModel([['content' => 'Cancele em Minhas compras.']]);

        $this->ask('quero cancelar meu ingresso')
            ->assertOk()
            ->assertJsonPath('data.action', null);

        $this->assertArrayNotHasKey('tools', $this->requests[0]);
        $this->assertStringNotContainsString(CancelPurchaseAction::TOOL, $this->systemPrompt());
    }

    public function test_the_cancel_request_returns_the_action_to_the_widget(): void
    {
        $this->fakeModel([
            ['tool' => CancelPurchaseAction::TOOL],
            ['content' => 'Escolha a compra logo abaixo.'],
        ]);

        $this->ask('quero cancelar meu ingresso', ['cancelar_compra'])
            ->assertOk()
            ->assertJsonPath('data.action', 'cancelar_compra')
            ->assertJsonPath('data.reply.content', 'Escolha a compra logo abaixo.')
            ->assertJsonPath('data.reply.tokens.total', 32);

        $this->assertSame([CancelPurchaseAction::TOOL], $this->toolNames());
        $this->assertStringContainsString('nunca diga que algo foi cancelado', $this->systemPrompt());
        $this->assertSame('tool', last($this->requests[1]['messages'])['role']);
        $this->assertSame(1, Message::where('role', 'assistant')->count());
    }

    public function test_a_logged_out_person_is_told_to_log_in_first(): void
    {
        $this->fakeModel([
            ['tool' => CancelPurchaseAction::TOOL],
            ['content' => ''],
        ]);

        $this->ask('como cancelo meu ingresso?', ['cancelar_compra'], loggedIn: false)
            ->assertOk()
            ->assertJsonPath('data.action', 'cancelar_compra')
            ->assertJsonPath('data.reply.content', CancelPurchaseAction::FALLBACK_LOGIN);

        $this->assertSame(CancelPurchaseAction::result(false), last($this->requests[1]['messages'])['content']);
    }

    public function test_a_logged_in_person_is_told_to_choose_the_purchase(): void
    {
        $this->fakeModel([
            ['tool' => CancelPurchaseAction::TOOL],
            ['content' => 'Escolha a compra logo abaixo.'],
        ]);

        $this->ask('como cancelo meu ingresso?', ['cancelar_compra'], loggedIn: true)
            ->assertOk()
            ->assertJsonPath('data.action', 'cancelar_compra');

        $this->assertSame(CancelPurchaseAction::result(true), last($this->requests[1]['messages'])['content']);
        $this->assertNotSame(CancelPurchaseAction::result(false), CancelPurchaseAction::result(true));
    }

    public function test_other_questions_do_not_open_the_cancellation(): void
    {
        $this->fakeModel([['content' => 'Sim, a entrada é gratuita.']]);

        $this->ask('é de graça?', ['cancelar_compra'])
            ->assertOk()
            ->assertJsonPath('data.action', null);

        $this->assertArrayNotHasKey('tool_choice', $this->requests[0]);
    }

    public function test_an_empty_model_reply_still_explains_what_opened(): void
    {
        $this->fakeModel([
            ['tool' => CancelPurchaseAction::TOOL],
            ['content' => ''],
        ]);

        $this->ask('cancelar', ['cancelar_compra'])
            ->assertOk()
            ->assertJsonPath('data.action', 'cancelar_compra')
            ->assertJsonPath('data.reply.content', CancelPurchaseAction::FALLBACK);
    }

    public function test_the_action_works_together_with_the_site_consultations(): void
    {
        $this->fakeModel([
            ['tool' => CancelPurchaseAction::TOOL],
            ['content' => 'Escolha a compra logo abaixo.'],
        ]);

        $this->ask('quero cancelar', ['cancelar_compra'], [
            'catalog_base_url' => 'https://www.exemplo.com.br',
            'catalog_apis' => [
                ['name' => 'listar_eventos', 'description' => 'Eventos', 'path' => '/api/events', 'query' => []],
                ['name' => 'ingressos_evento', 'description' => 'Ingressos', 'path' => '/api/events/{id}/tickets', 'query' => []],
            ],
        ])->assertOk()->assertJsonPath('data.action', 'cancelar_compra');

        $this->assertSame(['consultar_eventos_e_horarios', CancelPurchaseAction::TOOL], $this->toolNames());
    }

    public function test_unknown_capabilities_are_ignored(): void
    {
        $this->fakeModel([['content' => 'Olá!']]);

        $this->ask('oi', ['outra_coisa'])->assertOk()->assertJsonPath('data.action', null);

        $this->assertArrayNotHasKey('tools', $this->requests[0]);
    }

    public function test_malformed_capabilities_are_rejected(): void
    {
        Http::preventStrayRequests();

        $this->ask('oi', [['cancelar_compra']])->assertStatus(422);
    }

    /**
     * @param  array<int, mixed>|null  $capabilities
     * @param  array<string, mixed>  $settings
     */
    private function ask(string $message, ?array $capabilities = null, array $settings = [], ?bool $loggedIn = null): TestResponse
    {
        Tenant::create([
            'name' => 'Site', 'slug' => 'site', 'is_active' => true,
            'system_prompt' => 'Atenda o site.', 'settings' => $settings,
        ]);

        return $this->postJson('/api/chat/message', array_filter([
            'message' => $message,
            'tenant_slug' => 'site',
            'capabilities' => $capabilities,
            'customer_logged_in' => $loggedIn,
        ], fn ($value) => $value !== null));
    }

    /** @param  array<int, array{content?: string, tool?: string}>  $replies */
    private function fakeModel(array $replies): void
    {
        config(['openai.api_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['*/chat/completions' => function ($request) use (&$replies) {
            $this->requests[] = $request->data();
            $reply = array_shift($replies);
            $message = ['role' => 'assistant', 'content' => $reply['content'] ?? null];

            if (isset($reply['tool'])) {
                $message['tool_calls'] = [[
                    'id' => 'call_1', 'type' => 'function',
                    'function' => ['name' => $reply['tool'], 'arguments' => '{}'],
                ]];
            }

            return Http::response([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => $message, 'finish_reason' => isset($reply['tool']) ? 'tool_calls' : 'stop']],
                'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4, 'total_tokens' => 16],
            ]);
        }]);
    }

    /** @return array<int, string> */
    private function toolNames(): array
    {
        return collect($this->requests[0]['tools'] ?? [])->pluck('function.name')->all();
    }

    private function systemPrompt(): string
    {
        return (string) $this->requests[0]['messages'][0]['content'];
    }
}
