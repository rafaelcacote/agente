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

    public function test_the_model_sees_one_slot_consultation_instead_of_the_raw_event_apis(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(true);

        Http::preventStrayRequests();
        Http::fake([
            '*/chat/completions' => function ($request) {
                $names = collect($request->data()['tools'] ?? [])->pluck('function.name')->all();
                $this->assertSame(['consultar_eventos_e_horarios', 'listar_noticias'], $names);
                $this->assertArrayNotHasKey('tool_choice', $request->data());

                $periods = collect($request->data()['tools'])->firstWhere('function.name', 'consultar_eventos_e_horarios')['function']['parameters']['properties']['periodo']['enum'];
                $this->assertSame(['hoje', 'amanha', 'proximos_dias', 'data', 'a_partir_de_hoje'], $periods);

                $system = (string) ($request->data()['messages'][0]['content'] ?? '');
                $this->assertStringContainsString('chame consultar_eventos_e_horarios antes de responder', $system);

                return $this->openAI(['role' => 'assistant', 'content' => 'Olá!']);
            },
        ]);

        $this->assertSame('Olá!', $this->ask('Quais eventos têm?'));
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

    public function test_the_model_picks_today_and_gets_only_the_slots_that_have_not_ended(): void
    {
        $this->at('2026-12-05 17:10:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'hoje'],
            [
                $this->event(116, '2026-12-05', 'Visitação Mirante - INGRESSO GRATUITO'),
                $this->event(117, '2026-12-06', 'Amanhã'),
            ],
            [116 => [
                $this->sector('15:00', null, 35),
                $this->sector('16:00', 'Setor esgotado', 0),
                $this->sector('17:00', 'Setor esgotado', 0),
                $this->sector('17:30', null, 0),
                $this->sector('18:30', null, 35),
                ['nome' => 'Fetec', 'ingressos' => []],
            ]],
            $chatCalls,
            function (array $payload): void {
                $system = (string) ($payload['messages'][0]['content'] ?? '');
                $this->assertStringContainsString('sábado, 05/12/2026', $system);
                $this->assertStringContainsString('Agora são 17:10', $system);
            },
        );

        $reply = $this->ask('quais os horarios tem disponiveis para hoje?');

        $this->assertSame(1, $chatCalls);
        $this->assertStringStartsWith('Boa notícia: ainda há vagas para hoje (05/12)!', $reply);
        $this->assertStringContainsString('- 18:30 — 35 vagas', $reply);
        $this->assertStringContainsString('Já esgotados: 17:00.', $reply);
        $this->assertStringContainsString('O horário das 17:30 ainda não foi liberado', $reply);
        $this->assertStringNotContainsString('15:00', $reply);
        $this->assertStringNotContainsString('16:00', $reply);
        $this->assertStringNotContainsString('Fetec', $reply);
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/117/tickets');
    }

    public function test_upcoming_days_leave_past_dates_and_today_out(): void
    {
        $this->at('2026-12-06 10:40:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'proximos_dias'],
            [
                $this->event(115, '2026-12-04', 'Sexta'),
                $this->event(116, '2026-12-05', 'Sábado'),
                $this->event(117, '2026-12-06', 'Hoje'),
            ],
            [117 => [$this->sector('18:00', 'Setor esgotado', 0)]],
            $chatCalls,
        );

        $reply = $this->ask('sem ser hoje nos temos eventos?');

        $this->assertStringStartsWith('Por enquanto não há visitação prevista para os próximos dias.', $reply);
        $this->assertStringContainsString('E hoje (06/12) as vagas já se esgotaram.', $reply);
        $this->assertStringNotContainsString('04/12', $reply);
        $this->assertStringNotContainsString('05/12', $reply);
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/115/tickets');
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/116/tickets');
    }

    public function test_a_date_that_already_passed_is_not_listed(): void
    {
        $this->at('2026-12-06 10:40:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'data', 'data' => '2026-12-04'],
            [$this->event(115, '2026-12-04', 'Sexta')],
            [],
            $chatCalls,
        );

        $this->assertSame('O dia 04/12 já passou. Quer que eu veja os próximos dias?', $this->ask('e na sexta dia 4?'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/tickets'));
    }

    public function test_several_days_come_as_one_line_each(): void
    {
        $this->at('2026-12-07 15:53:00');
        $chatCalls = 0;
        $full = [
            $this->sector('15:00', null, 35),
            $this->sector('15:30', null, 35),
            $this->sector('16:00', null, 35),
            $this->sector('20:30', null, 35),
            $this->sector('17:30', null, 0),
        ];

        $this->fakeSite(
            ['periodo' => 'proximos_dias'],
            [
                $this->event(118, '2026-12-09', 'Quarta'),
                $this->event(119, '2026-12-10', 'Quinta'),
                $this->event(120, '2026-12-11', 'Sexta'),
            ],
            [118 => $full, 119 => $full, 120 => [$this->sector('15:00', 'Setor esgotado', 0)]],
            $chatCalls,
            function (array $payload): void {
                $tool = collect($payload['tools'])->firstWhere('function.name', 'consultar_eventos_e_horarios');
                $this->assertStringContainsString('sábado 2026-12-12', $tool['function']['description']);
                $this->assertStringContainsString('segunda 2026-12-07 (hoje)', $tool['function']['description']);
            },
        );

        $reply = $this->ask('quais os proximos eventos?');

        $this->assertSame(
            "Estas são as próximas datas de visitação: 🗓️\n"
            ."- Quarta (09/12): vaga em 4 horários, das 15:00 às 20:30\n"
            ."- Quinta (10/12): vaga em 4 horários, das 15:00 às 20:30\n"
            ."- Sexta (11/12): esgotado\n\n"
            ."Quer ver todos os horários de algum desses dias?\n\n"
            .'A entrada é gratuita. Garanta o seu horário: '.$this->site,
            $reply,
        );
    }

    public function test_a_day_without_visitation_points_to_the_days_that_have_it(): void
    {
        $this->at('2026-12-07 15:53:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'data', 'data' => '2026-12-12'],
            [
                $this->event(118, '2026-12-09', 'Quarta'),
                $this->event(119, '2026-12-10', 'Quinta'),
            ],
            [],
            $chatCalls,
        );

        $this->assertSame(
            "Não há visitação aberta para sábado, 12/12. 😕\n\n"
            .'Há visitação prevista para quarta (09/12) e quinta (10/12). Quer ver os horários de algum desses dias?',
            $this->ask('e no sábado?'),
        );
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/tickets'));
    }

    public function test_a_refusal_without_consulting_is_retried_with_the_consultation(): void
    {
        $this->at('2026-12-07 15:53:00');
        $choices = [];

        Http::fake(function ($request) use (&$choices) {
            if (str_contains($request->url(), 'chat/completions')) {
                $choices[] = $request->data()['tool_choice'] ?? null;

                if (count($choices) === 1) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => 'Não tenho informações sobre eventos no Mirante no momento.',
                    ]);
                }

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_horarios',
                        'type' => 'function',
                        'function' => ['name' => 'consultar_eventos_e_horarios', 'arguments' => '{"periodo":"proximos_dias"}'],
                    ]],
                ]);
            }

            if ($request->url() === $this->site.'/api/events') {
                return Http::response(['success' => true, 'data' => [$this->event(118, '2026-12-09', 'Quarta')]]);
            }

            if ($request->url() === $this->site.'/api/events/118/tickets') {
                return Http::response(['success' => true, 'data' => [$this->sector('18:30', null, 35)]]);
            }

            return Http::response('inesperado', 500);
        });

        $reply = $this->ask('quais proximos eventos?');

        $this->assertSame([null, ['type' => 'function', 'function' => ['name' => 'consultar_eventos_e_horarios']]], $choices);
        $this->assertStringStartsWith('Boa notícia: ainda há vagas para quarta-feira, 09/12!', $reply);
    }

    public function test_the_site_failing_gives_a_clear_answer(): void
    {
        $this->at('2026-12-06 10:40:00');
        $chatCalls = 0;

        $this->fakeSite(['periodo' => 'hoje'], null, [], $chatCalls);

        $reply = $this->ask('tem vaga hoje?');

        $this->assertStringStartsWith('Não consegui consultar os horários agora.', $reply);
        $this->assertStringContainsString($this->site, $reply);
    }

    public function test_a_question_answered_by_the_prompt_keeps_the_model_text(): void
    {
        config(['openai.api_key' => 'test-key']);
        $this->tenant(true);

        Http::preventStrayRequests();
        Http::fake([
            '*/chat/completions' => function ($request) {
                $this->assertArrayNotHasKey('tool_choice', $request->data());

                return $this->openAI(['role' => 'assistant', 'content' => 'A entrada é gratuita! 🎉']);
            },
        ]);

        $this->assertSame('A entrada é gratuita! 🎉', $this->ask('qual o valor do ingresso?'));
    }

    private function at(string $moment): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse($moment, 'America/Manaus'));
        $this->beforeApplicationDestroyed(fn () => Carbon::setTestNow());
        $this->tenant(true);
    }

    private function ask(string $question): string
    {
        return (string) $this->postJson('/api/chat/message', [
            'message' => $question,
            'tenant_slug' => 'mirante',
        ])->assertOk()->json('data.reply.content');
    }

    /**
     * @param  array<string, string>  $arguments
     * @param  array<int, array<string, mixed>>|null  $events
     * @param  array<int, array<int, array<string, mixed>>>  $tickets
     */
    private function fakeSite(array $arguments, ?array $events, array $tickets, int &$chatCalls, ?callable $inspect = null): void
    {
        Http::fake(function ($request) use ($arguments, $events, $tickets, &$chatCalls, $inspect) {
            if (str_contains($request->url(), 'chat/completions')) {
                $chatCalls++;

                if ($inspect !== null) {
                    $inspect($request->data());
                }

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_horarios',
                        'type' => 'function',
                        'function' => ['name' => 'consultar_eventos_e_horarios', 'arguments' => (string) json_encode($arguments)],
                    ]],
                ]);
            }

            if ($request->url() === $this->site.'/api/events') {
                return $events === null
                    ? Http::response('fora do ar', 503)
                    : Http::response(['success' => true, 'data' => $events]);
            }

            foreach ($tickets as $id => $sectors) {
                if ($request->url() === $this->site.'/api/events/'.$id.'/tickets') {
                    return Http::response(['success' => true, 'data' => $sectors]);
                }
            }

            return Http::response('inesperado', 500);
        });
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
