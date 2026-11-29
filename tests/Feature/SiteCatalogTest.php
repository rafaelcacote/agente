<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteCatalogTest extends TestCase
{
    use RefreshDatabase;

    private string $site = 'https://www.miranteedileusaloz.com.br';

    public function test_the_agent_consults_the_event_list_before_answering(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(true);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'chat/completions')) {
                $alreadyConsulted = collect($request->data()['messages'] ?? [])
                    ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                if (! $alreadyConsulted) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_eventos',
                            'type' => 'function',
                            'function' => [
                                'name' => 'listar_eventos',
                                'arguments' => '{}',
                            ],
                        ]],
                    ]);
                }

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => 'A visitação é dia 22 de julho e o ingresso é gratuito.',
                ]);
            }

            if ($request->url() === $this->site.'/api/events') {
                return Http::response([
                    'success' => true,
                    'data' => [[
                        'id' => 33,
                        'nome' => 'Visitação Mirante - INGRESSO GRATUITO',
                        'data_inicio' => '2026-07-22',
                        'hora_inicio' => '15:00:00',
                        'local' => 'Mirante Edileusa Lóz',
                        'ativo' => 1,
                        'estatisticas' => [
                            'capacidade_total' => 720,
                            'vendidos_total' => 136,
                            'ocupacao_percentual' => 18.89,
                            'valor_min' => 0,
                            'valor_max' => 0,
                        ],
                    ]],
                ]);
            }

            return Http::response('inesperado', 500);
        });

        $this->postJson('/api/chat/message', [
            'message' => 'Quais eventos têm?',
            'tenant_slug' => 'mirante',
        ])->assertOk()
            ->assertJsonPath('data.reply.content', 'A visitação é dia 22 de julho e o ingresso é gratuito.');

        Http::assertSent(fn ($request) => $request->url() === $this->site.'/api/events');
    }

    public function test_a_tenant_without_a_site_does_not_receive_tools(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(false);

        Http::preventStrayRequests();
        Http::fake([
            '*/chat/completions' => $this->openAI([
                'role' => 'assistant',
                'content' => 'Posso ajudar com o que está no prompt.',
            ]),
        ]);

        $this->postJson('/api/chat/message', [
            'message' => 'Olá',
            'tenant_slug' => 'mirante',
        ])->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'chat/completions')
                && ! array_key_exists('tools', $request->data());
        });
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'miranteedileusaloz.com.br'));
    }

    public function test_ticket_lookup_ignores_events_outside_the_list_and_hides_author_email(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(true);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'chat/completions')) {
                $tools = collect($request->data()['messages'] ?? [])
                    ->filter(fn (array $message) => ($message['role'] ?? '') === 'tool')
                    ->values();

                if ($tools->isEmpty()) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_fora',
                                'type' => 'function',
                                'function' => ['name' => 'detalhe_evento', 'arguments' => '{"evento_id":99}'],
                            ],
                            [
                                'id' => 'call_news',
                                'type' => 'function',
                                'function' => ['name' => 'listar_noticias', 'arguments' => '{}'],
                            ],
                        ],
                    ]);
                }

                $combined = $tools->pluck('content')->implode("\n");
                $this->assertStringNotContainsString('marcuspmira@gmail.com', $combined);
                $this->assertStringContainsString('Esse evento não está na lista atual.', $combined);
                $this->assertStringContainsString('Jogos Escolares', $combined);

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => 'Não encontrei esse evento.',
                ]);
            }

            if ($request->url() === $this->site.'/api/events') {
                return Http::response([
                    'success' => true,
                    'data' => [['id' => 33, 'nome' => 'Visitação', 'ativo' => 1, 'estatisticas' => []]],
                ]);
            }

            if ($request->url() === $this->site.'/api/boavista/noticias') {
                return Http::response([
                    'data' => [[
                        'titulo' => 'Jogos Escolares',
                        'resumo' => 'Abertura das competições',
                        'data_publicacao' => '2026-11-29T01:58:00.000000Z',
                        'categoria' => ['nome' => 'Educação'],
                        'url' => 'https://boavista.rr.gov.br/noticias/jogos',
                        'autores' => [['nome' => 'Marcus Miranda', 'email' => 'marcuspmira@gmail.com']],
                    ]],
                ]);
            }

            return Http::response('inesperado', 500);
        });

        $this->postJson('/api/chat/message', [
            'message' => 'Me fala do evento 99 e das notícias',
            'tenant_slug' => 'mirante',
        ])->assertOk();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/events/99'));
    }

    public function test_sold_out_slot_is_the_one_with_a_message_and_no_tickets(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(true);
        $toolBody = null;

        Http::fake(function ($request) use (&$toolBody) {
            if (str_contains($request->url(), 'chat/completions')) {
                $tool = collect($request->data()['messages'] ?? [])->first(fn (array $message) => ($message['role'] ?? '') === 'tool');

                if ($tool === null) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_tickets',
                            'type' => 'function',
                            'function' => ['name' => 'ingressos_evento', 'arguments' => '{"evento_id":33}'],
                        ]],
                    ]);
                }

                $toolBody = (string) $tool['content'];

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => 'O horário de 17:30 está esgotado.',
                ]);
            }

            if ($request->url() === $this->site.'/api/events') {
                return Http::response([
                    'success' => true,
                    'data' => [['id' => 33, 'nome' => 'Visitação', 'ativo' => 1, 'estatisticas' => []]],
                ]);
            }

            if ($request->url() === $this->site.'/api/events/33/tickets') {
                return Http::response([
                    'success' => true,
                    'data' => [
                        [
                            'nome' => '15:00',
                            'mensagem' => 'Ingressos esgotados!',
                            'ingressos' => [[
                                'nome' => 'Entrada 15:00h',
                                'mostrar_esgotado' => 0,
                                'lotes' => [[
                                    'nome' => 'Gratuita',
                                    'valor_total' => 0,
                                    'quantidade' => 35,
                                ]],
                            ]],
                        ],
                        [
                            'nome' => '17:30',
                            'mensagem' => 'Ingressos esgotados!',
                            'ingressos' => [],
                        ],
                    ],
                ]);
            }

            return Http::response('inesperado', 500);
        });

        $this->postJson('/api/chat/message', [
            'message' => 'Quais horários têm ingresso?',
            'tenant_slug' => 'mirante',
        ])->assertOk();

        $decoded = json_decode((string) $toolBody, true);
        $this->assertSame(false, $decoded['horarios'][0]['esgotado']);
        $this->assertSame('', $decoded['horarios'][0]['mensagem']);
        $this->assertSame(35, $decoded['horarios'][0]['ingressos'][0]['lotes'][0]['quantidade']);
        $this->assertSame(true, $decoded['horarios'][1]['esgotado']);
        $this->assertStringNotContainsString('mostrar_esgotado', (string) $toolBody);
    }

    public function test_admin_saves_the_site_url_and_the_portal_cannot_remove_it(): void
    {
        $tenant = $this->tenant(false);

        User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
            'is_admin' => true,
        ]);

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ]);

        $this->put('/admin/tenants/'.$tenant->id, [
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'is_active' => '1',
            'system_prompt' => 'Prompt',
            'catalog_base_url' => $this->site.'/',
        ])->assertRedirect();

        $tenant->refresh();
        $this->assertSame($this->site, $tenant->catalogBaseUrl());

        $this->put('/admin/tenants/'.$tenant->id, [
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'is_active' => '1',
            'system_prompt' => 'Prompt',
            'catalog_base_url' => 'http://inseguro.test/api',
        ])->assertSessionHasErrors('catalog_base_url');

        $tenant->users()->create([
            'name' => 'Cliente',
            'email' => 'cliente@mirante.test',
            'password' => 'senha-cliente',
        ]);

        $this->post('/portal/login', [
            'email' => 'cliente@mirante.test',
            'password' => 'senha-cliente',
        ]);

        $this->put('/portal', [
            'system_prompt' => 'Prompt do cliente',
            'catalog_base_url' => 'https://outro.test',
        ])->assertRedirect();

        $tenant->refresh();
        $this->assertSame($this->site, $tenant->catalogBaseUrl());
        $this->assertSame('Prompt do cliente', $tenant->system_prompt);
    }

    private function tenant(bool $withSite): Tenant
    {
        return Tenant::query()->create([
            'name' => 'Mirante',
            'slug' => 'mirante',
            'system_prompt' => 'Você atende o Mirante.',
            'is_active' => true,
            'settings' => $withSite ? ['catalog_base_url' => $this->site] : [],
        ]);
    }

    /** @param  array<string, mixed>  $message */
    private function openAI(array $message)
    {
        return Http::response([
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => $message,
                'finish_reason' => isset($message['tool_calls']) ? 'tool_calls' : 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 5,
                'total_tokens' => 15,
            ],
        ]);
    }
}
