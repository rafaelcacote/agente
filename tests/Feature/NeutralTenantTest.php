<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Um tenant de outro assunto não herda regras de visitação nem de agenda. */
class NeutralTenantTest extends TestCase
{
    use RefreshDatabase;

    private string $site = 'https://www.loja.test';

    private const OTHER_SUBJECTS = '/compromisso|vistoria|agenda|evento|ingresso|visitaç|\bvisitas?\b|turno|mirante/iu';

    /** @var array<int, array<string, mixed>> requisições recebidas pela OpenAI simulada */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['openai.api_key' => 'test-key', 'openai.timezone' => 'America/Manaus']);
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'America/Manaus'));
        $this->beforeApplicationDestroyed(fn () => Carbon::setTestNow());
    }

    public function test_a_store_gets_neutral_instructions_and_keeps_every_record(): void
    {
        $this->store([['name' => 'listar_pedidos', 'description' => 'Pedidos e previsão de entrega', 'path' => '/api/pedidos', 'query' => []]]);
        $this->fakeModel(['listar_pedidos', 'Seu pedido sai hoje e chega em 18/12.']);

        $this->ask('meu pedido sai hoje?')
            ->assertJsonPath('data.reply.content', 'Seu pedido sai hoje e chega em 18/12.');

        $system = (string) $this->requests[0]['messages'][0]['content'];
        $this->assertStringContainsString('16/12/2026', $system);
        $this->assertStringContainsString('A descrição de cada uma diz o que ela devolve', $system);
        $this->assertDoesNotMatchRegularExpression(self::OTHER_SUBJECTS, $system);
        $this->assertArrayNotHasKey('tool_choice', $this->requests[0]);

        // A entrega de outro dia chega inteira ao modelo.
        $this->assertStringContainsString('2026-12-18', (string) last($this->requests[1]['messages'])['content']);
    }

    public function test_an_empty_list_keeps_the_model_text(): void
    {
        $this->store([['name' => 'listar_pedidos', 'description' => 'Pedidos', 'path' => '/api/pedidos', 'query' => []]]);
        $this->fakeModel(['listar_pedidos', 'Não encontrei pedidos de hoje.'], []);

        $this->ask('tem pedido de hoje?')
            ->assertJsonPath('data.reply.content', 'Não encontrei pedidos de hoje.');
    }

    public function test_a_tenant_without_apis_gets_only_the_date(): void
    {
        $this->store([]);
        $this->fakeModel([null, 'Abrimos às 8h.']);

        $this->ask('que horas abre hoje?')->assertJsonPath('data.reply.content', 'Abrimos às 8h.');

        $system = (string) $this->requests[0]['messages'][0]['content'];
        $this->assertStringContainsString('16/12/2026', $system);
        $this->assertDoesNotMatchRegularExpression(self::OTHER_SUBJECTS, $system);
        $this->assertArrayNotHasKey('tools', $this->requests[0]);
    }

    /** @param  array<int, array<string, mixed>>  $apis */
    private function store(array $apis): void
    {
        Tenant::create([
            'name' => 'Loja', 'slug' => 'loja', 'is_active' => true,
            'system_prompt' => 'Você atende a loja.',
            'settings' => ['catalog_base_url' => $this->site, 'catalog_apis' => $apis],
        ]);
    }

    private function ask(string $message): TestResponse
    {
        return $this->postJson('/api/chat/message', ['message' => $message, 'tenant_slug' => 'loja'])->assertOk();
    }

    /**
     * @param  array{0: string|null, 1: string}  $script  tool chamada primeiro (ou null) e texto final
     * @param  array<int, array<string, mixed>>|null  $orders
     */
    private function fakeModel(array $script, ?array $orders = null): void
    {
        [$tool, $text] = $script;
        $orders ??= [['numero' => 10, 'previsao_entrega' => '2026-12-18']];

        Http::preventStrayRequests();
        Http::fake([
            $this->site.'/api/pedidos' => Http::response(['itens' => $orders]),
            '*/chat/completions' => function ($request) use ($tool, $text) {
                $this->requests[] = $request->data();
                $call = $tool !== null && count($this->requests) === 1;
                $message = ['role' => 'assistant', 'content' => $call ? null : $text];

                if ($call) {
                    $message['tool_calls'] = [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => $tool, 'arguments' => '{}']]];
                }

                return Http::response([
                    'model' => 'gpt-4o-mini',
                    'choices' => [['message' => $message, 'finish_reason' => $call ? 'tool_calls' : 'stop']],
                    'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4, 'total_tokens' => 16],
                ]);
            },
        ]);
    }
}
