<?php

namespace App\Services\Catalog;

/**
 * Separa registros da data pedida quando a pessoa pergunta por "hoje".
 * O modelo não conhece o calendário atual e trata o próximo registro como se fosse hoje.
 */
final class SameDayRecords
{
    public static function today(?string $timezone = null): string
    {
        $timezone = $timezone ?: (string) config('openai.timezone', 'America/Manaus');

        return now()->timezone($timezone)->toDateString();
    }

    public static function label(string $iso): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $match) !== 1) {
            return $iso;
        }

        return $match[3].'/'.$match[2].'/'.$match[1];
    }

    public function hasDates(string $json): bool
    {
        $data = json_decode($json, true);

        return is_array($data) && $this->collectDays($data) !== [];
    }

    public function containsDay(string $json, string $day): bool
    {
        $data = json_decode($json, true);

        return is_array($data) && in_array($day, $this->collectDays($data), true);
    }

    public function isEmptySchedule(string $json): bool
    {
        $data = json_decode($json, true);

        if (! is_array($data) || array_key_exists('erro', $data) || $this->collectDays($data) !== []) {
            return false;
        }

        return ! $this->hasRecord($data) && $this->hasEmptyList($data);
    }

    public function restrict(string $json, string $day): string
    {
        $data = json_decode($json, true);

        if (! is_array($data)) {
            return $json;
        }

        $days = $this->collectDays($data);

        if ($days === []) {
            return $json;
        }

        if (! in_array($day, $days, true)) {
            return $this->encode([
                'data_consultada' => $day,
                'registros' => [],
                'aviso' => 'Nenhum compromisso em '.self::label($day).'. Diga que não há compromisso para hoje. Não liste compromissos de outras datas.',
            ]);
        }

        return $this->encode($this->keepDay($data, $day));
    }

    /** @param  array<mixed>  $node
     * @return array<int, string>
     */
    private function collectDays(array $node): array
    {
        $days = [];

        if (array_is_list($node)) {
            foreach ($node as $item) {
                if (is_array($item)) {
                    $days = array_merge($days, $this->collectDays($item));
                }
            }

            return array_values(array_unique($days));
        }

        $days = array_merge($days, $this->recordDays($node));

        foreach ($node as $value) {
            if (is_array($value)) {
                $days = array_merge($days, $this->collectDays($value));
            }
        }

        return array_values(array_unique($days));
    }

    /** @param  array<mixed>  $record
     * @return array<int, string>
     */
    private function recordDays(array $record): array
    {
        [$preferred, $fallback] = $this->classify($record);
        $days = $preferred !== [] ? $preferred : $fallback;

        return array_values(array_unique($days));
    }

    /**
     * @param  array<mixed>  $record
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function classify(array $record): array
    {
        $preferred = [];
        $fallback = [];

        foreach ($record as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if (is_array($value)) {
                if (! array_is_list($value)) {
                    [$nestedPreferred, $nestedFallback] = $this->classify($value);
                    $preferred = array_merge($preferred, $nestedPreferred);
                    $fallback = array_merge($fallback, $nestedFallback);
                }

                continue;
            }

            $day = $this->dayFromValue($value);

            if ($day === null || $this->ignoredKey($key)) {
                continue;
            }

            if ($this->preferredKey($key)) {
                $preferred[] = $day;
            } else {
                $fallback[] = $day;
            }
        }

        return [$preferred, $fallback];
    }

    /** @param  array<mixed>  $node */
    private function keepDay(array $node, string $day): array
    {
        if (array_is_list($node)) {
            $kept = [];

            foreach ($node as $item) {
                if (is_array($item) && ! array_is_list($item)) {
                    $days = $this->recordDays($item);

                    if ($days !== [] && ! in_array($day, $days, true)) {
                        continue;
                    }
                }

                $kept[] = is_array($item) ? $this->keepDay($item, $day) : $item;
            }

            return $kept;
        }

        $kept = [];

        foreach ($node as $key => $value) {
            $kept[$key] = is_array($value) ? $this->keepDay($value, $day) : $value;
        }

        return $kept;
    }

    /** @param  array<mixed>  $node */
    private function hasRecord(array $node): bool
    {
        if (array_is_list($node)) {
            foreach ($node as $item) {
                if (is_array($item) && $item !== [] && (! array_is_list($item) || $this->hasRecord($item))) {
                    return true;
                }
            }

            return false;
        }

        foreach ($node as $value) {
            if (is_array($value) && $this->hasRecord($value)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<mixed>  $node */
    private function hasEmptyList(array $node): bool
    {
        if (array_is_list($node)) {
            return $node === [];
        }

        foreach ($node as $value) {
            if (is_array($value) && $this->hasEmptyList($value)) {
                return true;
            }
        }

        return false;
    }

    private function preferredKey(string $key): bool
    {
        return preg_match('/data|date|agend|in[ií]cio|^inicio$|scheduled|appointment|^dia$|^quando$|^dt_/iu', $key) === 1;
    }

    private function ignoredKey(string $key): bool
    {
        return preg_match('/criac|atualiz|created|updated|deleted|timestamp|modified/iu', $key) === 1;
    }

    private function dayFromValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T\s].*)?$/', $value, $match) === 1) {
            return $this->validDate($match[1], $match[2], $match[3]);
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})(?:\s.*)?$/', $value, $match) === 1) {
            return $this->validDate($match[3], $match[2], $match[1]);
        }

        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})(?:\s.*)?$/', $value, $match) === 1) {
            return $this->validDate($match[3], $match[2], $match[1]);
        }

        return null;
    }

    private function validDate(string $year, string $month, string $day): ?string
    {
        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $year, (int) $month, (int) $day);
    }

    /** @param  array<string, mixed>  $payload */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? '{"erro":"Não foi possível consultar agora."}' : $json;
    }
}
