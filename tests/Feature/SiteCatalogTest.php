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

    /** @var array<string, mixed> retorno da consulta de horários entregue ao modelo */
    private array $toolData = [];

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
                $this->assertStringNotContainsString('vistorias', $system);
            },
        );

        $reply = $this->ask('quais os horarios tem disponiveis para hoje?');

        $this->assertSame(2, $chatCalls);
        $this->assertSame('Resposta escrita pelo modelo.', $reply);
        $this->assertCount(1, $this->toolData['datas']);
        $day = $this->toolData['datas'][0];
        $this->assertSame('hoje (05/12)', $day['dia']);
        $this->assertSame(['18:30'], $day['turnos_com_vaga']);
        $this->assertSame(['17:00'], $day['turnos_esgotados']);
        $this->assertStringNotContainsString('17:30', (string) json_encode($this->toolData));
        $this->assertSame(2, $day['turnos_que_ja_encerraram_hoje']);
        $this->assertSame($this->site, $this->toolData['link_reserva']);
        $this->assertStringContainsString('Responda primeiro exatamente o que a pessoa perguntou', $this->toolData['como_responder']);
        $this->assertStringNotContainsString('Fetec', (string) json_encode($this->toolData));
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/117/tickets');
    }

    public function test_without_remaining_stock_the_model_gets_no_number_of_places(): void
    {
        $this->at('2026-12-15 17:40:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'amanha'],
            [$this->event(124, '2026-12-16', 'Amanhã') + ['estatisticas' => ['capacidade_total' => 385, 'vendidos_total' => 237]]],
            [124 => [$this->sector('15:00', null, 35), $this->sector('17:00', 'Setor esgotado', 0)]],
            $chatCalls,
        );

        $this->ask('quantas vagas tem amanhã?');

        $this->assertSame(['15:00'], $this->toolData['datas'][0]['turnos_com_vaga']);
        $days = (string) json_encode($this->toolData['datas']);

        // Nem a capacidade do turno, nem os totais do dia, nem o saldo calculado.
        foreach (['35', '385', '237', '148'] as $number) {
            $this->assertStringNotContainsString($number, $days);
        }

        $this->assertArrayNotHasKey('vagas_por_horario', $this->toolData['datas'][0]);
        $this->assertStringContainsString('nunca calcule nem estime', $this->toolData['como_responder']);
    }

    public function test_the_model_gets_the_places_left_of_each_open_slot(): void
    {
        $this->at('2026-12-15 17:40:00');
        $chatCalls = 0;
        $open = $this->sector('15:00', null, 35);
        $open['ingressos'][0]['lotes'][0]['quantidade_restante'] = 27;

        $this->fakeSite(
            ['periodo' => 'amanha'],
            [$this->event(124, '2026-12-16', 'Amanhã') + ['estatisticas' => ['capacidade_total' => 385, 'vendidos_total' => 237]]],
            [124 => [
                $open + ['quantidade_restante' => 27],
                $this->sector('17:00', 'Setor esgotado', 0),
                $this->sector('17:30', null, 0) + ['quantidade_restante' => 31],
                $this->sector('Fetec', null, 0) + ['quantidade_restante' => 300],
            ]],
            $chatCalls,
        );

        $this->ask('quantas vagas tem amanhã?');

        $day = $this->toolData['datas'][0];
        $this->assertSame(['15:00'], $day['turnos_com_vaga']);
        $this->assertSame(['15:00' => 27], $day['vagas_por_horario']);
        $this->assertStringNotContainsString('17:30', (string) json_encode($this->toolData));

        foreach (['31', '300', '35', '385', '237', '148'] as $number) {
            $this->assertStringNotContainsString($number, (string) json_encode($this->toolData['datas']));
        }
    }

    public function test_sunday_is_resolved_on_the_server_even_when_the_model_picks_saturday(): void
    {
        $this->at('2026-12-11 21:42:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'data', 'data' => '2026-12-12'],
            [
                $this->event(130, '2026-12-12', 'Sábado'),
                $this->event(131, '2026-12-13', 'Domingo'),
            ],
            [
                130 => [$this->sector('15:00', null, 35)],
                131 => [$this->sector('16:00', null, 8), $this->sector('17:00', 'Setor esgotado', 0)],
            ],
            $chatCalls,
        );

        $this->ask('E domingo ?');

        $this->assertSame(['domingo, 13/12'], array_column($this->toolData['datas'], 'dia'));
        $this->assertSame(['16:00'], $this->toolData['datas'][0]['turnos_com_vaga']);
        $this->assertSame(['sábado (12/12)'], $this->toolData['outras_datas_com_visitacao']);
        Http::assertNotSent(fn ($request) => $request->url() === $this->site.'/api/events/130/tickets');
    }

    public function test_a_question_about_cancelling_gets_the_model_text_and_not_the_slot_list(): void
    {
        $this->at('2026-12-11 21:45:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'amanha'],
            [$this->event(130, '2026-12-12', 'Sábado')],
            [130 => [$this->sector('15:00', null, 35)]],
            $chatCalls,
            null,
            'Para cancelar, fale com o suporte pelo WhatsApp (92) 98225-2000.',
        );

        $reply = $this->ask('Fiz um agendamento para amanhã e como faço para cancelar ?');

        $this->assertSame('Para cancelar, fale com o suporte pelo WhatsApp (92) 98225-2000.', $reply);
        $this->assertStringNotContainsString('Boa notícia', $reply);
        $this->assertStringContainsString('reserva que já fez', $this->toolData['atencao']);
        $this->assertStringContainsString('nunca as reservas da pessoa', $this->toolData['como_responder']);
    }

    public function test_the_prompt_says_booking_questions_do_not_use_the_slot_consultation(): void
    {
        $this->at('2026-12-11 21:45:00');
        $chatCalls = 0;
        $system = '';

        $this->fakeSite(
            ['periodo' => 'hoje'],
            [$this->event(130, '2026-12-11', 'Hoje')],
            [130 => [$this->sector('21:30', null, 35)]],
            $chatCalls,
            function (array $payload) use (&$system): void {
                $system = (string) ($payload['messages'][0]['content'] ?? '');
            },
        );

        $this->ask('tem vaga hoje?');

        $this->assertStringContainsString('reserva que a pessoa já fez (cancelar', $system);
        $this->assertArrayNotHasKey('atencao', $this->toolData);
    }

    public function test_the_ready_text_is_used_only_when_the_model_returns_nothing(): void
    {
        $this->at('2026-12-05 17:10:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'hoje'],
            [$this->event(116, '2026-12-05', 'Hoje')],
            [116 => [$this->sector('17:30', null, 0), $this->sector('18:30', null, 35)]],
            $chatCalls,
            null,
            '',
        );

        $reply = $this->ask('tem vaga hoje?');

        $this->assertStringStartsWith('Boa notícia: ainda há vagas para hoje (05/12)!', $reply);
        $this->assertStringContainsString("\n- 18:30\n", $reply);
        $this->assertStringNotContainsString('35', $reply);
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

        $this->ask('sem ser hoje nos temos eventos?');

        $this->assertSame('próximos dias, sem contar hoje', $this->toolData['pedido']);
        $this->assertSame([], $this->toolData['datas']);
        $this->assertSame('hoje (06/12)', $this->toolData['situacao_de_hoje']['dia']);
        $this->assertSame(['18:00'], $this->toolData['situacao_de_hoje']['turnos_esgotados']);
        $this->assertStringNotContainsString('04/12', (string) json_encode($this->toolData));
        $this->assertStringNotContainsString('05/12', (string) json_encode($this->toolData));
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

        $this->ask('e na sexta dia 4?');

        $this->assertSame(['sexta-feira, 04/12'], $this->toolData['datas_que_ja_passaram']);
        $this->assertSame([], $this->toolData['datas']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/tickets'));
    }

    public function test_upcoming_days_also_tell_the_model_that_today_still_has_room(): void
    {
        $this->at('2026-12-13 09:22:00');
        $chatCalls = 0;

        $this->fakeSite(
            ['periodo' => 'proximos_dias'],
            [$this->event(140, '2026-12-13', 'Hoje')],
            [140 => [$this->sector('15:00', null, 35), $this->sector('16:30', 'Setor esgotado', 0)]],
            $chatCalls,
        );

        $this->ask('quais os proximos eventos?');

        $this->assertSame([], $this->toolData['datas']);
        $this->assertSame(['15:00'], $this->toolData['situacao_de_hoje']['turnos_com_vaga']);
    }

    public function test_several_days_come_as_one_entry_each(): void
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

        $this->ask('quais os proximos eventos?');

        $this->assertSame(['quarta-feira, 09/12', 'quinta-feira, 10/12', 'sexta-feira, 11/12'], array_column($this->toolData['datas'], 'dia'));
        $this->assertSame(['15:00', '15:30', '16:00', '20:30'], $this->toolData['datas'][0]['turnos_com_vaga']);
        $this->assertStringNotContainsString('17:30', (string) json_encode($this->toolData));
        $this->assertSame([], $this->toolData['datas'][2]['turnos_com_vaga']);
        $this->assertSame(['15:00'], $this->toolData['datas'][2]['turnos_esgotados']);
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

        $this->ask('e no sábado?');

        $this->assertSame(['sábado, 12/12'], $this->toolData['datas_pedidas_sem_visitacao']);
        $this->assertSame(['quarta (09/12)', 'quinta (10/12)'], $this->toolData['outras_datas_com_visitacao']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/tickets'));
        $this->assertStringContainsString('quando as vagas desse dia da semana costumam ser liberadas', $this->toolData['como_responder']);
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

                if (count($choices) === 2) {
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

                return $this->openAI(['role' => 'assistant', 'content' => 'Na quarta (09/12) há vaga às 18h30.']);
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

        $this->assertSame([null, ['type' => 'function', 'function' => ['name' => 'consultar_eventos_e_horarios']], null], $choices);
        $this->assertSame('Na quarta (09/12) há vaga às 18h30.', $reply);
    }

    public function test_the_site_failing_reaches_the_model_as_an_error(): void
    {
        $this->at('2026-12-06 10:40:00');
        $chatCalls = 0;

        $this->fakeSite(['periodo' => 'hoje'], null, [], $chatCalls);

        $this->assertSame('Resposta escrita pelo modelo.', $this->ask('tem vaga hoje?'));
        $this->assertSame('Não foi possível consultar os horários agora.', $this->toolData['erro']);
        $this->assertSame($this->site, $this->toolData['link_reserva']);
    }

    public function test_the_site_failing_with_a_silent_model_gives_a_clear_answer(): void
    {
        $this->at('2026-12-06 10:40:00');
        $chatCalls = 0;

        $this->fakeSite(['periodo' => 'hoje'], null, [], $chatCalls, null, '');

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
     * Primeira chamada à OpenAI: o modelo pede a consulta de horários.
     * Chamadas seguintes: o modelo escreve $finalText. O retorno da consulta fica em $this->toolData.
     *
     * @param  array<string, string>  $arguments
     * @param  array<int, array<string, mixed>>|null  $events
     * @param  array<int, array<int, array<string, mixed>>>  $tickets
     */
    private function fakeSite(array $arguments, ?array $events, array $tickets, int &$chatCalls, ?callable $inspect = null, string $finalText = 'Resposta escrita pelo modelo.'): void
    {
        Http::fake(function ($request) use ($arguments, $events, $tickets, &$chatCalls, $inspect, $finalText) {
            if (str_contains($request->url(), 'chat/completions')) {
                $chatCalls++;

                if ($inspect !== null) {
                    $inspect($request->data());
                }

                if ($chatCalls > 1) {
                    $tool = collect($request->data()['messages'])->last(fn (array $message): bool => ($message['role'] ?? '') === 'tool');
                    $this->toolData = (array) json_decode((string) ($tool['content'] ?? '{}'), true);

                    return $this->openAI(['role' => 'assistant', 'content' => $finalText]);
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
