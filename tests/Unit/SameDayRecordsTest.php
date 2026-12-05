<?php

namespace Tests\Unit;

use App\Services\Catalog\SameDayRecords;
use PHPUnit\Framework\TestCase;

class SameDayRecordsTest extends TestCase
{
    public function test_appointments_on_another_day_become_an_empty_today_result(): void
    {
        $json = json_encode([
            'itens' => [[
                'tipo' => 'Vistoria',
                'processo' => '0228076-64.2026.8.04.1000',
                'data' => '28/01/2027',
                'hora' => '11:30',
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $result = (new SameDayRecords)->restrict((string) $json, '2026-12-04');

        $this->assertStringContainsString('Nenhum compromisso em 04/12/2026', $result);
        $this->assertStringNotContainsString('0228076', $result);
        $this->assertStringNotContainsString('28/01/2027', $result);
    }

    public function test_created_at_does_not_make_a_future_appointment_count_as_today(): void
    {
        $json = json_encode([
            'itens' => [[
                'data' => '2027-01-28',
                'created_at' => '2026-12-04T08:00:00',
            ]],
        ]);

        $records = new SameDayRecords;

        $this->assertTrue($records->hasDates((string) $json));
        $this->assertFalse($records->containsDay((string) $json, '2026-12-04'));
    }

    public function test_a_mixed_list_keeps_only_today(): void
    {
        $json = json_encode([
            'itens' => [
                ['titulo' => 'Hoje', 'data' => '2026-12-04', 'hora' => '09:00'],
                ['titulo' => 'Janeiro', 'data' => '2027-01-28', 'hora' => '11:30'],
            ],
        ]);

        $result = json_decode((new SameDayRecords)->restrict((string) $json, '2026-12-04'), true);

        $this->assertSame(['Hoje'], array_column($result['itens'], 'titulo'));
    }

    public function test_a_payload_without_dates_stays_unchanged(): void
    {
        $json = '{"itens":[{"titulo":"Audiência"}]}';

        $this->assertSame($json, (new SameDayRecords)->restrict($json, '2026-12-04'));
        $this->assertFalse((new SameDayRecords)->isEmptySchedule($json));
    }

    public function test_an_empty_list_is_an_empty_schedule_and_an_error_is_not(): void
    {
        $records = new SameDayRecords;

        $this->assertTrue($records->isEmptySchedule('{"itens":[]}'));
        $this->assertFalse($records->isEmptySchedule('{"erro":"Não foi possível consultar agora."}'));
    }
}
