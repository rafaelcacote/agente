<?php

namespace Tests\Unit;

use App\Services\Catalog\VisitSlots;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class VisitSlotsTest extends TestCase
{
    public function test_past_slots_drop_out_and_the_rest_keep_their_status(): void
    {
        $now = Carbon::parse('2026-12-05 17:10:00', 'America/Manaus');
        $result = json_decode((new VisitSlots)->annotate($this->tickets(), $now, true), true);

        $this->assertSame(
            ['17:00', '18:30'],
            array_column($result['horarios'], 'horario'),
        );
        $this->assertSame(
            ['esgotado', 'disponivel'],
            array_column($result['horarios'], 'situacao'),
        );
        $this->assertSame(3, $result['horarios_encerrados_omitidos']);
        $this->assertArrayNotHasKey('outros_setores', $result);
        $this->assertStringNotContainsString('Fetec', json_encode($result['data']));
        $this->assertStringNotContainsString('valor', json_encode($result['data']));
    }

    public function test_the_slot_capacity_is_never_sent_as_places_left(): void
    {
        $now = Carbon::parse('2026-12-05 15:10:00', 'America/Manaus');
        $json = (new VisitSlots)->annotate($this->tickets(), $now, true);
        $result = json_decode($json, true);

        $this->assertStringContainsString('"quantidade":35', str_replace(' ', '', $this->tickets()));
        $this->assertStringNotContainsString('35', (string) json_encode([$result['data'], $result['horarios']]));
        $this->assertStringContainsString('Só cite número de vagas que esteja em vagas daquele horário', $result['como_responder_horarios']);
    }

    public function test_places_left_come_from_the_remaining_stock(): void
    {
        $lot = fn (int $left): array => [['mostrar_esgotado' => 0, 'quantidade_restante' => $left, 'lotes' => [
            ['quantidade' => 35, 'vendidos' => 35 - $left, 'quantidade_restante' => $left, 'ativo' => 1],
        ]]];
        $json = (string) json_encode(['data' => [
            ['nome' => '15:00', 'quantidade_restante' => 16, 'ingressos' => $lot(16)],
            ['nome' => '15:30', 'quantidade_restante' => 0, 'ingressos' => $lot(0)],
            ['nome' => '16:00', 'mensagem' => 'Setor esgotado', 'ingressos' => []],
            ['nome' => '17:30', 'quantidade_restante' => 31, 'ingressos' => []],
            ['nome' => '19:30', 'quantidade_restante' => 1, 'ingressos' => $lot(1)],
            ['nome' => 'Fetec', 'quantidade_restante' => 300, 'ingressos' => []],
        ]]);
        $now = Carbon::parse('2026-12-16 15:05:00', 'America/Manaus');

        $annotated = (new VisitSlots)->annotate($json, $now, true);
        $result = json_decode($annotated, true);
        $reply = (string) (new VisitSlots)->reply($annotated);

        $this->assertSame([
            ['horario' => '15:00', 'situacao' => 'em_andamento', 'vagas' => 16, 'minutos_restantes' => 15],
            ['horario' => '15:30', 'situacao' => 'esgotado'],
            ['horario' => '16:00', 'situacao' => 'esgotado'],
            ['horario' => '19:30', 'situacao' => 'disponivel', 'vagas' => 1],
        ], $result['horarios']);

        // Saldo de horário não liberado, de setor que não é visita e a capacidade ficam de fora.
        foreach (['17:30', '31', '300', '35', 'vendidos'] as $hidden) {
            $this->assertStringNotContainsString($hidden, (string) json_encode($result['data']));
        }

        $this->assertStringContainsString('- 15:00 — 16 vagas, já começou, faltam 15 minutos', $reply);
        $this->assertStringContainsString("\n- 19:30 — 1 vaga\n", $reply);
    }

    public function test_a_lot_without_remaining_stock_leaves_the_number_unknown(): void
    {
        $json = (string) json_encode(['data' => [
            ['nome' => '15:00', 'ingressos' => [['lotes' => [
                ['quantidade' => 35, 'quantidade_restante' => 4, 'ativo' => 1],
                ['quantidade' => 35, 'ativo' => 1],
            ]]]],
        ]]);
        $now = Carbon::parse('2026-12-16 10:00:00', 'America/Manaus');
        $result = json_decode((new VisitSlots)->annotate($json, $now, true), true);

        $this->assertSame([['horario' => '15:00', 'situacao' => 'disponivel']], $result['horarios']);
    }

    public function test_a_slot_still_inside_its_twenty_minutes_stays_in_progress(): void
    {
        $now = Carbon::parse('2026-12-05 15:10:00', 'America/Manaus');
        $result = json_decode((new VisitSlots)->annotate($this->tickets(), $now, true), true);
        $byTime = array_column($result['horarios'], null, 'horario');

        $this->assertSame('em_andamento', $byTime['15:00']['situacao']);
        $this->assertSame(10, $byTime['15:00']['minutos_restantes']);
        $this->assertArrayNotHasKey('vagas', $byTime['15:00']);
        $this->assertSame('disponivel', $byTime['15:30']['situacao']);
        $this->assertSame('esgotado', $byTime['16:00']['situacao']);
    }

    public function test_stock_wins_over_a_sold_out_message(): void
    {
        $now = Carbon::parse('2026-12-05 10:00:00', 'America/Manaus');
        $result = json_decode((new VisitSlots)->annotate($this->tickets(), $now, false), true);

        $this->assertSame('disponivel', $result['data'][0]['situacao']);
        $this->assertArrayNotHasKey('mensagem', $result['data'][0]);
        $this->assertSame('esgotado', $result['horarios'][2]['situacao']);
    }

    public function test_today_drops_past_slots_and_another_day_keeps_them(): void
    {
        $now = Carbon::parse('2026-12-05 17:10:00', 'America/Manaus');
        $json = json_encode([
            'data' => [
                [
                    'id' => 116,
                    'nome' => 'Hoje',
                    'data_inicio' => '2026-12-05',
                    'hora_inicio' => '15:00:00',
                    'hora_fim' => '20:30:00',
                    'estatisticas' => [
                        'capacidade_total' => 720,
                        'vendidos_total' => 354,
                        'valor_min' => 0,
                        'valor_max' => 0,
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

        $result = json_decode((new VisitSlots)->attachToEvents((string) $json, fn (): string => $this->tickets(), $now, '2026-12-05'), true);

        $this->assertSame(['17:00', '18:30'], array_column($result['data'][0]['horarios'], 'horario'));
        $this->assertSame(['15:00', '15:30', '16:00', '17:00', '18:30'], array_column($result['data'][1]['horarios'], 'horario'));
        $this->assertArrayNotHasKey('hora_inicio', $result['data'][0]);
        $this->assertArrayNotHasKey('estatisticas', $result['data'][0]);
        $this->assertSame(720, $result['data'][0]['totais_do_dia']['capacidade_total']);
        $this->assertArrayNotHasKey('valor_min', $result['data'][0]['totais_do_dia']);
        $this->assertStringContainsString('somente os itens de horarios', $result['como_responder_horarios']);
    }

    public function test_the_reply_lists_open_and_sold_out_slots_but_not_unreleased_ones(): void
    {
        $now = Carbon::parse('2026-12-05 17:10:00', 'America/Manaus');
        $json = json_encode([
            'data' => [[
                'id' => 116,
                'nome' => 'Visitação - INGRESSO GRATUITO',
                'data_inicio' => '2026-12-05',
                'hora_inicio' => '15:00:00',
                'hora_fim' => '20:30:00',
            ]],
        ]);

        $attached = (new VisitSlots)->attachToEvents((string) $json, fn (): string => $this->tickets(), $now, '2026-12-05');
        $reply = (new VisitSlots)->reply($attached, '2026-12-05', 'https://www.miranteedileusaloz.com.br');

        $this->assertStringStartsWith('Boa notícia: ainda há vagas para hoje (05/12)!', (string) $reply);
        $this->assertStringContainsString("\n- 18:30\n", (string) $reply);
        $this->assertStringNotContainsString('35', (string) $reply);
        $this->assertStringContainsString('Já esgotados: 17:00.', (string) $reply);
        $this->assertStringNotContainsString('17:30', (string) $reply);
        $this->assertStringContainsString('Garanta o seu horário: https://www.miranteedileusaloz.com.br', (string) $reply);
        $this->assertStringNotContainsString('15:00', (string) $reply);
        $this->assertStringNotContainsString('16:00', (string) $reply);
    }

    public function test_past_events_and_a_finished_today_are_left_out(): void
    {
        $now = Carbon::parse('2026-12-06 21:00:00', 'America/Manaus');
        $json = json_encode([
            'data' => [
                ['id' => 118, 'nome' => 'Quarta', 'data_inicio' => '2026-12-09'],
                ['id' => 115, 'nome' => 'Sexta', 'data_inicio' => '2026-12-04'],
                ['id' => 116, 'nome' => 'Sábado', 'data_inicio' => '2026-12-05'],
                ['id' => 117, 'nome' => 'Hoje', 'data_inicio' => '2026-12-06'],
            ],
        ]);
        $asked = [];

        $attached = (new VisitSlots)->attachToEvents((string) $json, function (int $id) use (&$asked): string {
            $asked[] = $id;

            return $this->tickets();
        }, $now, '2026-12-06');
        $result = json_decode($attached, true);
        $reply = (string) (new VisitSlots)->reply($attached, '2026-12-06', 'https://www.miranteedileusaloz.com.br');

        $this->assertSame(['Quarta'], array_column($result['data'], 'nome'));
        $this->assertSame([118, 117], $asked);
        $this->assertSame(3, $result['eventos_encerrados_omitidos']);
        $this->assertStringStartsWith('Boa notícia: ainda há vagas para quarta-feira, 09/12!', $reply);
        $this->assertStringNotContainsString('04/12', $reply);
        $this->assertStringNotContainsString('05/12', $reply);
        $this->assertStringNotContainsString('06/12', $reply);
    }

    public function test_only_past_events_means_no_upcoming_dates(): void
    {
        $now = Carbon::parse('2026-12-06 10:00:00', 'America/Manaus');
        $json = json_encode([
            'data' => [
                ['id' => 115, 'nome' => 'Sexta', 'data_inicio' => '2026-12-04'],
                ['id' => 116, 'nome' => 'Sábado', 'data_inicio' => '2026-12-05'],
            ],
        ]);

        $attached = (new VisitSlots)->attachToEvents((string) $json, fn (): string => $this->tickets(), $now, '2026-12-06');
        $reply = (string) (new VisitSlots)->reply($attached, '2026-12-06', 'https://www.miranteedileusaloz.com.br');

        $this->assertStringStartsWith('No momento não há próximas datas de visitação abertas.', $reply);
        $this->assertStringNotContainsString('04/12', $reply);
    }

    public function test_upcoming_days_leave_today_out_and_say_when_there_is_nothing(): void
    {
        $json = json_encode([
            'data' => [[
                'id' => 117,
                'data_inicio' => '2026-12-06',
                'horarios' => [['horario' => '15:00', 'situacao' => 'esgotado']],
            ]],
        ]);

        $reply = (string) (new VisitSlots)->reply((string) $json, '2026-12-06', 'https://www.miranteedileusaloz.com.br', VisitSlots::PERIODO_PROXIMOS);

        $this->assertStringStartsWith('Por enquanto não há visitação prevista para os próximos dias.', $reply);
        $this->assertStringContainsString('E hoje (06/12) as vagas já se esgotaram.', $reply);
        $this->assertStringNotContainsString('Poxa, não há mais vagas para hoje', $reply);
    }

    public function test_upcoming_days_list_only_dates_after_today(): void
    {
        $json = json_encode([
            'data' => [
                ['id' => 117, 'data_inicio' => '2026-12-06', 'horarios' => [['horario' => '18:30', 'situacao' => 'disponivel', 'vagas' => 5]]],
                ['id' => 118, 'data_inicio' => '2026-12-09', 'horarios' => [['horario' => '16:00', 'situacao' => 'disponivel', 'vagas' => 35]]],
            ],
        ]);

        $reply = (string) (new VisitSlots)->reply((string) $json, '2026-12-06', null, VisitSlots::PERIODO_PROXIMOS);

        $this->assertStringStartsWith('Boa notícia: ainda há vagas para quarta-feira, 09/12!', $reply);
        $this->assertStringNotContainsString('06/12', $reply);
        $this->assertStringNotContainsString('18:30', $reply);
    }

    public function test_tomorrow_without_an_event_says_so_and_mentions_today(): void
    {
        $json = json_encode([
            'data' => [
                ['id' => 117, 'data_inicio' => '2026-12-06', 'horarios' => [['horario' => '18:30', 'situacao' => 'disponivel', 'vagas' => 5]]],
                ['id' => 118, 'data_inicio' => '2026-12-09', 'horarios' => [['horario' => '16:00', 'situacao' => 'disponivel', 'vagas' => 35]]],
            ],
        ]);

        $reply = (string) (new VisitSlots)->reply((string) $json, '2026-12-06', null, VisitSlots::PERIODO_AMANHA);

        $this->assertStringStartsWith('Ainda não há visitação aberta para segunda-feira, 07/12.', $reply);
        $this->assertStringContainsString('Hoje (06/12) ainda tem vaga às 18:30.', $reply);
        $this->assertStringNotContainsString('09/12', $reply);
    }

    public function test_a_fully_booked_day_gets_a_plain_answer_instead_of_a_list(): void
    {
        $json = json_encode([
            'horarios' => [
                ['horario' => '15:00', 'situacao' => 'esgotado'],
                ['horario' => '15:30', 'situacao' => 'esgotado'],
                ['horario' => '18:00', 'situacao' => 'esgotado'],
            ],
        ]);
        $data = json_decode((string) $json, true);
        $data['data'] = [[
            'id' => 117,
            'data_inicio' => '2026-12-06',
            'horarios' => $data['horarios'],
        ]];

        $reply = (string) (new VisitSlots)->reply((string) json_encode($data), '2026-12-06', 'https://www.miranteedileusaloz.com.br');

        $this->assertStringStartsWith('Poxa, não há mais vagas para hoje (06/12)', $reply);
        $this->assertStringContainsString('Que tal escolher outro dia?', $reply);
        $this->assertStringNotContainsString('15:00', $reply);
        $this->assertStringNotContainsString('Garanta o seu horário', $reply);
    }

    public function test_a_day_with_only_unreleased_slots_has_nothing_open(): void
    {
        $now = Carbon::parse('2026-12-05 10:00:00', 'America/Manaus');
        $events = (string) json_encode(['data' => [['id' => 117, 'nome' => 'Amanhã', 'data_inicio' => '2026-12-06']]]);
        $tickets = (string) json_encode(['data' => [['nome' => '17:30', 'ingressos' => []]]]);

        $result = (new VisitSlots)->consult($events, fn (): string => $tickets, $now, '2026-12-05', 'amanha', [], null);
        $day = $result['dados']['datas'][0];

        $this->assertSame([], $day['turnos_com_vaga']);
        $this->assertSame('Nenhum horário aberto para reserva nesta data.', $day['aviso']);
        $this->assertStringStartsWith('Não há horário aberto para reserva para domingo, 06/12.', $result['texto']);
        $this->assertStringNotContainsString('17:30', (string) json_encode($result));
    }

    private function tickets(): string
    {
        $slot = function (string $time, ?string $message, int $quantity): array {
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
        };

        return (string) json_encode([
            'data' => [
                $slot('15:00', 'Ingressos esgotados!', 35),
                $slot('15:30', null, 10),
                $slot('16:00', 'Setor esgotado', 0),
                $slot('17:00', 'Setor esgotado', 0),
                $slot('17:30', null, 0),
                $slot('18:30', null, 35),
                ['nome' => 'Fetec', 'ingressos' => []],
            ],
        ]);
    }
}
