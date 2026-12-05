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
            ['17:00', '17:30', '18:30'],
            array_column($result['horarios'], 'horario'),
        );
        $this->assertSame(
            ['esgotado', 'nao_liberado', 'disponivel'],
            array_column($result['horarios'], 'situacao'),
        );
        $this->assertSame(35, $result['horarios'][2]['vagas']);
        $this->assertSame(3, $result['horarios_encerrados_omitidos']);
        $this->assertArrayNotHasKey('outros_setores', $result);
        $this->assertStringNotContainsString('Fetec', json_encode($result['data']));
        $this->assertStringNotContainsString('valor', json_encode($result['data']));
    }

    public function test_a_slot_still_inside_its_twenty_minutes_stays_in_progress(): void
    {
        $now = Carbon::parse('2026-12-05 15:10:00', 'America/Manaus');
        $result = json_decode((new VisitSlots)->annotate($this->tickets(), $now, true), true);
        $byTime = array_column($result['horarios'], null, 'horario');

        $this->assertSame('em_andamento', $byTime['15:00']['situacao']);
        $this->assertSame(10, $byTime['15:00']['minutos_restantes']);
        $this->assertSame(35, $byTime['15:00']['vagas']);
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

        $this->assertSame(['17:00', '17:30', '18:30'], array_column($result['data'][0]['horarios'], 'horario'));
        $this->assertSame(['15:00', '15:30', '16:00', '17:00', '17:30', '18:30'], array_column($result['data'][1]['horarios'], 'horario'));
        $this->assertArrayNotHasKey('hora_inicio', $result['data'][0]);
        $this->assertArrayNotHasKey('estatisticas', $result['data'][0]);
        $this->assertSame(720, $result['data'][0]['totais_do_dia']['capacidade_total']);
        $this->assertArrayNotHasKey('valor_min', $result['data'][0]['totais_do_dia']);
        $this->assertStringContainsString('somente os itens de horarios', $result['como_responder_horarios']);
    }

    public function test_the_reply_lists_open_sold_out_and_unreleased_slots(): void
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

        $this->assertStringContainsString('Hoje, 05/12/2026 — Visitação - INGRESSO GRATUITO', (string) $reply);
        $this->assertStringContainsString('18:30 — 35 vagas', (string) $reply);
        $this->assertStringContainsString("Esgotados:\n- 17:00", (string) $reply);
        $this->assertStringContainsString("Ainda não liberados:\n- 17:30", (string) $reply);
        $this->assertStringContainsString('A entrada é gratuita.', (string) $reply);
        $this->assertStringNotContainsString('15:00', (string) $reply);
        $this->assertStringNotContainsString('16:00', (string) $reply);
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
