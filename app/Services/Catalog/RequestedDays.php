<?php

namespace App\Services\Catalog;

/**
 * Descobre no servidor qual dia a pessoa pediu ("domingo", "amanhã", "dia 12", "12/12").
 * O modelo errava essa conta: "e domingo?" virava sábado. Quando a mensagem traz um dia
 * explícito, esta data vale mais do que a escolhida pelo modelo.
 */
final class RequestedDays
{
    private const WEEKDAYS = [
        'domingo' => 0,
        'segunda' => 1,
        'terca' => 2,
        'quarta' => 3,
        'quinta' => 4,
        'sexta' => 5,
        'sabado' => 6,
    ];

    /**
     * @return array{periodo: string, datas: array<int, string>}|null null quando a mensagem não cita um dia
     */
    public static function resolve(string $message, string $today): ?array
    {
        $text = self::normalize($message);

        if ($text === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) !== 1) {
            return null;
        }

        if (preg_match('/\b(sem ser|depois de|alem de|fora) hoje\b|\bproxim[oa]s (dias|datas|eventos|visitac)|\b(semana que vem|proxima semana)\b/', $text) === 1) {
            return ['periodo' => 'proximos_dias', 'datas' => []];
        }

        $dates = self::numericDates($text, $today);

        if ($dates === []) {
            $dates = self::namedDays($text, $today);
        }

        if ($dates === []) {
            return null;
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return ['periodo' => 'data', 'datas' => $dates];
    }

    /** @return array<int, string> */
    private static function numericDates(string $text, string $today): array
    {
        [$year, $month, $day] = array_map('intval', explode('-', $today));
        $dates = [];

        if (preg_match_all('/\b(\d{1,2})\/(\d{1,2})(?:\/(\d{2,4}))?\b/', $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $d = (int) $match[1];
                $m = (int) $match[2];
                $y = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : $year;
                $y = $y < 100 ? 2000 + $y : $y;

                if (! isset($match[3]) || $match[3] === '') {
                    $y = $m < $month ? $year + 1 : $year;
                }

                if (checkdate($m, $d, $y)) {
                    $dates[] = sprintf('%04d-%02d-%02d', $y, $m, $d);
                }
            }
        }

        if (preg_match_all('/\bdia (\d{1,2})\b(?!\s*\/)/', $text, $matches) > 0) {
            foreach ($matches[1] as $value) {
                $d = (int) $value;
                $y = $year;
                $m = $month;

                // Dia de até uma semana atrás é a data que passou; antes disso, é o mês seguinte.
                if ($d < $day && $day - $d > 7) {
                    $m++;

                    if ($m > 12) {
                        $m = 1;
                        $y++;
                    }
                }

                if (checkdate($m, $d, $y)) {
                    $dates[] = sprintf('%04d-%02d-%02d', $y, $m, $d);
                }
            }
        }

        return $dates;
    }

    /** @return array<int, string> */
    private static function namedDays(string $text, string $today): array
    {
        $dates = [];

        if (preg_match('/\bdepois de amanha\b/', $text) === 1) {
            $dates[] = self::shift($today, 2);
            $text = (string) preg_replace('/\bdepois de amanha\b/', ' ', $text);
        }

        if (preg_match('/\bamanha\b/', $text) === 1) {
            $dates[] = self::shift($today, 1);
        }

        if (preg_match('/\bhoje\b/', $text) === 1) {
            $dates[] = $today;
        }

        if (preg_match('/\bfim de semana\b|\bfinal de semana\b/', $text) === 1) {
            $dates[] = self::nextWeekday($today, 6, false);
            $dates[] = self::nextWeekday($today, 0, false);
        }

        foreach (self::WEEKDAYS as $name => $weekday) {
            if (preg_match('/(\bproxim[oa] )?\b'.$name.'(-feira)?\b(?! (vez|opcao|via))/', $text, $match) === 1) {
                $dates[] = self::nextWeekday($today, $weekday, ($match[1] ?? '') !== '');
            }
        }

        return $dates;
    }

    private static function nextWeekday(string $today, int $weekday, bool $skipToday): string
    {
        $current = (int) date('w', (int) strtotime($today.' 12:00:00'));
        $offset = ($weekday - $current + 7) % 7;

        if ($offset === 0 && $skipToday) {
            $offset = 7;
        }

        return self::shift($today, $offset);
    }

    private static function shift(string $today, int $days): string
    {
        return date('Y-m-d', (int) strtotime($today.' 12:00:00 +'.$days.' day'));
    }

    private static function normalize(string $message): string
    {
        $text = mb_strtolower($message);
        $text = strtr($text, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a',
            'é' => 'e', 'ê' => 'e',
            'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ü' => 'u',
            'ç' => 'c',
        ]);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
