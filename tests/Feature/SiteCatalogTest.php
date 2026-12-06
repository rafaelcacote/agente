<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteCatalogTest extends TestCase
{
    use RefreshDatabase;

    private string $site = 'https://www.miranteedileusaloz.com.br';

    public function test_the_agent_consults_the_event_list_before_answering(): void
    {
        config(['openai.api_key' => 'test-key']);
        Carbon::setTestNow(Carbon::parse('2026-07-20 10:00:00', 'America/Manaus'));
        $this->beforeApplicationDestroyed(fn () => Carbon::setTestNow());
        $this->tenant(true);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'chat/completions')) {
                $alreadyConsulted = collect($request->data()['messages'] ?? [])
                    ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                if (! $alreadyConsulted) {
                    $this->assertSame('listar_eventos', $request->data()['tool_choice']['function']['name'] ?? null);
                    $system = collect($request->data()['messages'] ?? [])->first(fn (array $message) => ($message['role'] ?? '') === 'system');
                    $this->assertStringContainsString('prevalecem sobre o texto do prompt', (string) ($system['content'] ?? ''));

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

    public function test_a_greeting_does_not_force_a_catalog_call(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(true);

        Http::fake([
            '*/chat/completions' => $this->openAI([
                'role' => 'assistant',
                'content' => 'Olá! Posso ajudar com os eventos.',
            ]),
        ]);

        $this->postJson('/api/chat/message', [
            'message' => 'Olá',
            'tenant_slug' => 'mirante',
        ])->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'chat/completions')
                && array_key_exists('tools', $request->data())
                && ! array_key_exists('tool_choice', $request->data());
        });
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/events'));
    }

    public function test_event_detail_uses_the_registered_path_and_hides_author_email(): void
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
                                'function' => ['name' => 'detalhe_evento', 'arguments' => '{"id":99}'],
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
                $this->assertStringContainsString('Não foi possível consultar agora.', $combined);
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

        Http::assertSent(fn ($request) => $request->url() === $this->site.'/api/events/99');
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
                            'function' => ['name' => 'ingressos_evento', 'arguments' => '{"id":33}'],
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
        $this->assertSame('Ingressos esgotados!', $decoded['data'][1]['mensagem']);
        $this->assertSame([], $decoded['data'][1]['ingressos']);
        $this->assertSame(35, $decoded['data'][0]['ingressos'][0]['lotes'][0]['quantidade']);
        $this->assertSame('disponivel', $decoded['horarios'][0]['situacao']);
        $this->assertSame('esgotado', $decoded['horarios'][1]['situacao']);
    }

    public function test_today_after_seventeen_only_lists_slots_that_have_not_ended(): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-05 17:10:00', 'America/Manaus'));
        $this->tenant(true);
        $toolBody = null;

        try {
            Http::fake(function ($request) use (&$toolBody) {
                if (str_contains($request->url(), 'chat/completions')) {
                    $tool = collect($request->data()['messages'] ?? [])->first(fn (array $message) => ($message['role'] ?? '') === 'tool');

                    if ($tool === null) {
                        $system = collect($request->data()['messages'] ?? [])->first(fn (array $message) => ($message['role'] ?? '') === 'system');
                        $this->assertStringContainsString('Agora são 17:10', (string) ($system['content'] ?? ''));
                        $this->assertSame('listar_eventos', $request->data()['tool_choice']['function']['name'] ?? null);

                        return $this->openAI([
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_eventos',
                                'type' => 'function',
                                'function' => ['name' => 'listar_eventos', 'arguments' => '{}'],
                            ]],
                        ]);
                    }

                    $toolBody = (string) $tool['content'];

                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => 'Não há compromissos para hoje, 05/12/2026.',
                    ]);
                }

                if ($request->url() === $this->site.'/api/events') {
                    return Http::response([
                        'success' => true,
                        'data' => [
                            [
                                'id' => 116,
                                'nome' => 'Visitação Mirante - INGRESSO GRATUITO',
                                'data_inicio' => '2026-12-05',
                                'hora_inicio' => '15:00:00',
                                'hora_fim' => '20:30:00',
                                'estatisticas' => [
                                    'capacidade_total' => 720,
                                    'vendidos_total' => 354,
                                    'valor_min' => 0,
                                ],
                            ],
                            [
                                'id' => 117,
                                'nome' => 'Amanhã',
                                'data_inicio' => '2026-12-06',
                                'hora_inicio' => '15:00:00',
                                'hora_fim' => '20:30:00',
                            ],
                        ],
                    ]);
                }

                if ($request->url() === $this->site.'/api/events/116/tickets') {
                    return Http::response([
                        'success' => true,
                        'data' => [
                            $this->sector('15:00', null, 35),
                            $this->sector('16:00', 'Setor esgotado', 0),
                            $this->sector('17:00', 'Setor esgotado', 0),
                            $this->sector('17:30', null, 0),
                            $this->sector('18:30', null, 35),
                            ['nome' => 'Fetec', 'ingressos' => []],
                        ],
                    ]);
                }

                return Http::response('inesperado', 500);
            });

            $reply = $this->postJson('/api/chat/message', [
                'message' => 'quais os horarios tem disponiveis para hoje?',
                'tenant_slug' => 'mirante',
            ])->assertOk()->json('data.reply.content');
        } finally {
            Carbon::setTestNow();
        }

        $decoded = json_decode((string) $toolBody, true);
        $horarios = $decoded['data'][0]['horarios'];

        $this->assertCount(1, $decoded['data']);
        $this->assertSame(['17:00', '17:30', '18:30'], array_column($horarios, 'horario'));
        $this->assertSame(['esgotado', 'nao_liberado', 'disponivel'], array_column($horarios, 'situacao'));
        $this->assertSame(35, $horarios[2]['vagas']);
        $this->assertSame(2, $decoded['data'][0]['horarios_encerrados_omitidos']);
        $this->assertArrayNotHasKey('hora_inicio', $decoded['data'][0]);
        $this->assertArrayNotHasKey('estatisticas', $decoded['data'][0]);
        $this->assertStringNotContainsString('15:00', (string) $toolBody);
        $this->assertStringNotContainsString('16:00', (string) $toolBody);
        $this->assertStringNotContainsString('Fetec', (string) $toolBody);
        $this->assertStringContainsString('ainda há vagas para hoje (05/12)', (string) $reply);
        $this->assertStringContainsString('- 18:30 — 35 vagas', (string) $reply);
        $this->assertStringContainsString('Já esgotados: 17:00.', (string) $reply);
        $this->assertStringContainsString('O horário das 17:30 ainda não foi liberado', (string) $reply);
        $this->assertStringNotContainsString('Não há compromissos', (string) $reply);
        $this->assertStringNotContainsString('15:00', (string) $reply);
        Http::assertSent(fn ($request) => $request->url() === $this->site.'/api/events/116/tickets');
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/117/tickets');
    }

    public function test_a_follow_up_about_today_stays_on_the_event_grade(): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'America/Manaus'));
        $this->tenant(true);

        try {
            Http::fake(function ($request) {
                if (str_contains($request->url(), 'chat/completions')) {
                    $consulted = collect($request->data()['messages'] ?? [])
                        ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                    if (! $consulted) {
                        $this->assertSame('listar_eventos', $request->data()['tool_choice']['function']['name'] ?? null);

                        return $this->openAI([
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_eventos',
                                'type' => 'function',
                                'function' => ['name' => 'listar_eventos', 'arguments' => '{}'],
                            ]],
                        ]);
                    }

                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => 'Não há compromissos para hoje, 06/12/2026.',
                    ]);
                }

                if ($request->url() === $this->site.'/api/events') {
                    return Http::response([
                        'success' => true,
                        'data' => [
                            $this->event(115, '2026-12-04', 'Visitação Mirante - INGRESSO GRATUITO'),
                            $this->event(116, '2026-12-05', 'Visitação Mirante - INGRESSO GRATUITO - 05/12'),
                            $this->event(117, '2026-12-06', 'Visitação Mirante - INGRESSO GRATUITO - 06/12'),
                        ],
                    ]);
                }

                if ($request->url() === $this->site.'/api/events/117/tickets') {
                    return Http::response([
                        'success' => true,
                        'data' => [
                            $this->sector('15:00', 'Setor esgotado', 0),
                            $this->sector('17:30', null, 0),
                        ],
                    ]);
                }

                return Http::response('inesperado', 500);
            });

            $reply = $this->postJson('/api/chat/message', [
                'message' => 'e para hoje quais que temos',
                'tenant_slug' => 'mirante',
            ])->assertOk()->json('data.reply.content');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertStringStartsWith('Poxa, não há mais vagas para hoje (06/12)', (string) $reply);
        $this->assertStringContainsString('o horário das 17:30 ainda não foi liberado', (string) $reply);
        $this->assertStringContainsString('Que tal escolher outro dia?', (string) $reply);
        $this->assertStringNotContainsString('Não há compromissos', (string) $reply);
        $this->assertStringNotContainsString('04/12/2026', (string) $reply);
        $this->assertStringNotContainsString('05/12/2026', (string) $reply);
        Http::assertSent(fn ($request) => $request->url() === $this->site.'/api/events/117/tickets');
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/115/tickets');
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/116/tickets');
    }

    public function test_questions_about_later_days_do_not_answer_with_today(): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:40:00', 'America/Manaus'));
        $this->beforeApplicationDestroyed(fn () => Carbon::setTestNow());
        $this->tenant(true);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'chat/completions')) {
                $consulted = collect($request->data()['messages'] ?? [])
                    ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                if (! $consulted) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_eventos',
                            'type' => 'function',
                            'function' => ['name' => 'listar_eventos', 'arguments' => '{}'],
                        ]],
                    ]);
                }

                return $this->openAI(['role' => 'assistant', 'content' => 'Não há compromissos para hoje.']);
            }

            if ($request->url() === $this->site.'/api/events') {
                return Http::response([
                    'success' => true,
                    'data' => [
                        $this->event(116, '2026-12-05', 'Sábado'),
                        $this->event(117, '2026-12-06', 'Hoje'),
                    ],
                ]);
            }

            if ($request->url() === $this->site.'/api/events/117/tickets') {
                return Http::response(['success' => true, 'data' => [$this->sector('18:00', 'Setor esgotado', 0)]]);
            }

            return Http::response('inesperado', 500);
        });

        foreach (['quais proximos eventos?', 'nos temos eventos previstos para depois de hoje?', 'sem ser hoje nos temos eventos?'] as $question) {
            $reply = (string) $this->postJson('/api/chat/message', [
                'message' => $question,
                'tenant_slug' => 'mirante',
            ])->assertOk()->json('data.reply.content');

            $this->assertStringStartsWith('Por enquanto não há visitação prevista para os próximos dias.', $reply, $question);
            $this->assertStringContainsString('E hoje (06/12) as vagas já se esgotaram.', $reply, $question);
            $this->assertStringNotContainsString('05/12', $reply, $question);
        }
    }

    public function test_questions_that_are_not_about_slots_keep_the_model_answer(): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:49:00', 'America/Manaus'));
        $this->beforeApplicationDestroyed(fn () => Carbon::setTestNow());
        $this->tenant(true);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'chat/completions')) {
                $this->assertArrayNotHasKey('tool_choice', $request->data());
                $consulted = collect($request->data()['messages'] ?? [])
                    ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                if (! $consulted) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_eventos',
                            'type' => 'function',
                            'function' => ['name' => 'listar_eventos', 'arguments' => '{}'],
                        ]],
                    ]);
                }

                return $this->openAI(['role' => 'assistant', 'content' => 'Resposta do prompt.']);
            }

            if ($request->url() === $this->site.'/api/events') {
                return Http::response(['success' => true, 'data' => [$this->event(117, '2026-12-06', 'Hoje')]]);
            }

            if ($request->url() === $this->site.'/api/events/117/tickets') {
                return Http::response(['success' => true, 'data' => [$this->sector('18:00', 'Setor esgotado', 0)]]);
            }

            return Http::response('inesperado', 500);
        });

        $questions = [
            'qual o valor do ingresso?',
            'quanto custa o ingresso?',
            'o ingresso é gratuito?',
            'criança de 2 anos precisa de ingresso?',
            'posso levar meu cachorro hoje?',
            'esqueci a senha do login',
            'e se chover hoje?',
            'como agendo um grupo da escola?',
        ];

        foreach ($questions as $question) {
            $this->postJson('/api/chat/message', [
                'message' => $question,
                'tenant_slug' => 'mirante',
            ])->assertOk()->assertJsonPath('data.reply.content', 'Resposta do prompt.');
        }
    }

    public function test_a_site_without_registered_apis_does_not_receive_tools(): void
    {
        config(['openai.api_key' => 'test-key']);

        Tenant::query()->create([
            'name' => 'Mirante',
            'slug' => 'mirante-sem-api',
            'system_prompt' => 'Você atende o Mirante.',
            'is_active' => true,
            'settings' => ['catalog_base_url' => $this->site],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/chat/completions' => $this->openAI([
                'role' => 'assistant',
                'content' => 'Posso ajudar com o que está no prompt.',
            ]),
        ]);

        $this->postJson('/api/chat/message', [
            'message' => 'Quais eventos têm?',
            'tenant_slug' => 'mirante-sem-api',
        ])->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'chat/completions')
                && ! array_key_exists('tools', $request->data());
        });
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'miranteedileusaloz.com.br'));
    }

    public function test_the_mirante_registration_receives_its_apis(): void
    {
        $mirante = Tenant::query()->create([
            'name' => 'Mirante Edileusa Lóz',
            'slug' => 'mirante-loz',
            'system_prompt' => 'Prompt',
            'is_active' => true,
            'settings' => ['catalog_base_url' => $this->site],
        ]);

        $other = Tenant::query()->create([
            'name' => 'Outro',
            'slug' => 'outro',
            'system_prompt' => 'Prompt',
            'is_active' => true,
            'settings' => ['catalog_base_url' => 'https://outro.test'],
        ]);

        $migration = require database_path('migrations/2026_12_04_100000_copy_mirante_apis_into_tenant_settings.php');
        $migration->up();

        $mirante->refresh();
        $other->refresh();

        $this->assertSame([
            '/api/events',
            '/api/events/{id}',
            '/api/events/{id}/tickets',
            '/api/boavista/noticias',
        ], array_column($mirante->catalogApis(), 'path'));
        $this->assertSame([], $other->catalogApis());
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
            'settings' => $withSite ? [
                'catalog_base_url' => $this->site,
                'catalog_apis' => $this->apis(),
            ] : [],
        ]);
    }

    /** @return array<int, array{name: string, description: string, path: string, query: array<int, string>}> */
    private function apis(): array
    {
        return [
            [
                'name' => 'listar_eventos',
                'description' => 'Lista os eventos em destaque, com data, horário, local, capacidade e preços.',
                'path' => '/api/events',
                'query' => [],
            ],
            [
                'name' => 'detalhe_evento',
                'description' => 'Endereço, cidade e mapa de um evento. Use o id retornado por listar_eventos.',
                'path' => '/api/events/{id}',
                'query' => [],
            ],
            [
                'name' => 'ingressos_evento',
                'description' => 'Horários, tipos de ingresso, valor e estoque de um evento.',
                'path' => '/api/events/{id}/tickets',
                'query' => [],
            ],
            [
                'name' => 'listar_noticias',
                'description' => 'Notícias da home: título, resumo, data, categoria e URL.',
                'path' => '/api/boavista/noticias',
                'query' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function event(int $id, string $day, string $name): array
    {
        return [
            'id' => $id,
            'nome' => $name,
            'data_inicio' => $day,
            'hora_inicio' => '15:00:00',
            'hora_fim' => '20:30:00',
        ];
    }

    /** @return array<string, mixed> */
    private function sector(string $time, ?string $message, int $quantity): array
    {
        $sector = ['nome' => $time, 'ingressos' => []];

        if ($message !== null) {
            $sector['mensagem'] = $message;
        }

        if ($quantity > 0) {
            $sector['ingressos'] = [[
                'mostrar_esgotado' => 0,
                'lotes' => [[
                    'nome' => 'Gratuita',
                    'valor_total' => 0,
                    'quantidade' => $quantity,
                    'ativo' => 1,
                ]],
            ]];
        }

        return $sector;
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
