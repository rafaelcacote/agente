<?php

namespace Tests\Unit;

use App\Services\Catalog\RequestedDays;
use App\Services\Catalog\VisitSchedule;
use PHPUnit\Framework\TestCase;

class RequestedDaysTest extends TestCase
{
    // 2026-12-11 é uma sexta-feira.
    private string $friday = '2026-12-11';

    public function test_weekdays_point_to_the_next_occurrence(): void
    {
        $this->assertSame(['2026-12-13'], $this->dates('E domingo ?'));
        $this->assertSame(['2026-12-12'], $this->dates('e no sabádo?'));
        $this->assertSame(['2026-12-16'], $this->dates('tem vaga na quarta-feira?'));
        $this->assertSame(['2026-12-11'], $this->dates('e na sexta?'));
        $this->assertSame(['2026-12-18'], $this->dates('e na próxima sexta?'));
    }

    public function test_relative_days(): void
    {
        $this->assertSame(['2026-12-11'], $this->dates('Ainda tem vaga pra hoje ??'));
        $this->assertSame(['2026-12-12'], $this->dates('Quais os horários de amanhã ?'));
        $this->assertSame(['2026-12-13'], $this->dates('e depois de amanhã?'));
        $this->assertSame(['2026-12-12', '2026-12-13'], $this->dates('tem vaga no fim de semana?'));
    }

    public function test_several_days_in_one_message(): void
    {
        $this->assertSame(['2026-12-12', '2026-12-13'], $this->dates('Eu falei domingo você respondeu sábado'));
    }

    public function test_numeric_dates(): void
    {
        $this->assertSame(['2026-12-20'], $this->dates('tem vaga dia 20?'));
        $this->assertSame(['2026-12-04'], $this->dates('e na sexta dia 4?'));
        $this->assertSame(['2027-01-02'], $this->dates('tem vaga dia 2?', '2026-12-30'));
        $this->assertSame(['2026-12-24'], $this->dates('e 24/12?'));
        $this->assertSame(['2027-01-03'], $this->dates('e 03/01?'));
    }

    public function test_upcoming_days_without_a_specific_date(): void
    {
        $this->assertSame(['periodo' => 'proximos_dias', 'datas' => []], RequestedDays::resolve('sem ser hoje nos temos eventos?', $this->friday));
        $this->assertSame(['periodo' => 'proximos_dias', 'datas' => []], RequestedDays::resolve('quais os próximos eventos?', $this->friday));
    }

    public function test_messages_without_a_day_are_left_to_the_model(): void
    {
        $this->assertNull(RequestedDays::resolve('e às 17h?', $this->friday));
        $this->assertNull(RequestedDays::resolve('quais eventos disponiveis', $this->friday));
        $this->assertNull(RequestedDays::resolve('posso ir uma segunda vez?', $this->friday));
    }

    public function test_questions_about_an_existing_booking_are_recognized(): void
    {
        $this->assertTrue(VisitSchedule::asksAboutOwnBooking('fiz um agendamento para amanhã, como faço para cancelar?'));
        $this->assertTrue(VisitSchedule::asksAboutOwnBooking('Consigo alterar a data do meu agendamento?'));
        $this->assertTrue(VisitSchedule::asksAboutOwnBooking('Alterar a titularidade'));
        $this->assertTrue(VisitSchedule::asksAboutOwnBooking('não vou poder ir amanhã'));
        $this->assertFalse(VisitSchedule::asksAboutOwnBooking('tem vaga amanhã?'));
        $this->assertFalse(VisitSchedule::asksAboutOwnBooking('quais horarios estao esgotados na quinta?'));
    }

    /** @return array<int, string>|null */
    private function dates(string $message, ?string $today = null): ?array
    {
        return RequestedDays::resolve($message, $today ?? $this->friday)['datas'] ?? null;
    }
}
