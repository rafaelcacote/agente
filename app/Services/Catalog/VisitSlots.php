<?php

namespace App\Services\Catalog;

use Illuminate\Support\Carbon;

/**
 * Transforma a grade bruta de ingressos em turnos com situação.
 * Horário já encerrado no dia de hoje sai da lista: a permanência de cada turno é 20 minutos.
 */
final class VisitSlots
{
    private const PERMANENCIA_MINUTOS = 20;

    public const COMO = 'Liste somente os itens de horarios. Cada um tem horario e situacao: disponivel (há vaga; informe vagas), em_andamento (o turno começou e ainda há vaga; informe vagas e minutos_restantes), esgotado (sem vaga) ou nao_liberado (ainda não abriu para reserva). Comece pelos que têm vaga. Se houver, diga em seguida quais estão esgotados e quais não foram liberados. Não cite horário ausente dessa lista, nem os que já encerraram. Não descreva a visitação como um intervalo único e não use totais do dia como vagas de um turno. Não fale de preço. Se horarios vier vazio, diga que não há turno com vaga nesse período.';

    /**
     * @param  callable(int): string  $ticketsFor
     */
    public function attachToEvents(string $json, callable $ticketsFor, Carbon $now, string $today): string
    {
        $data = json_decode($json, true);

        if (! is_array($data) || array_key_exists('erro', $data)) {
            return $json;
        }

        $listKey = $this->listKey($data);

        if ($listKey === null) {
            return $json;
        }

        $events = $data[$listKey];
        $changed = false;
        $fetched = 0;
        $finished = 0;

        foreach ($events as $index => $event) {
            if (! is_array($event) || ! $this->isEvent($event)) {
                continue;
            }

            $day = $this->eventDay($event);

            if ($day !== null && $day < $today) {
                unset($events[$index]);
                $finished++;
                $changed = true;

                continue;
            }

            if ($fetched >= 8) {
                $events[$index]['horarios_aviso'] = 'Os horários deste evento não foram consultados agora.';
                $changed = true;

                continue;
            }

            $fetched++;
            $ticketJson = $ticketsFor((int) $event['id']);
            $tickets = json_decode($ticketJson, true);

            if (! is_array($tickets) || array_key_exists('erro', $tickets)) {
                $events[$index]['horarios'] = [];
                $events[$index]['horarios_aviso'] = 'Não foi possível consultar os horários deste evento agora.';
                $events[$index] = $this->withoutFakeRange($events[$index]);
                $changed = true;

                continue;
            }

            $sectors = $this->sectorsOf($tickets);

            if ($sectors === null) {
                $events[$index]['horarios'] = [];
                $events[$index]['horarios_aviso'] = 'A consulta de horários não trouxe turnos.';
                $events[$index] = $this->withoutFakeRange($events[$index]);
                $changed = true;

                continue;
            }

            $summary = $this->summarize($sectors, $now, $day === $today);

            if ($day === $today && $summary['horarios'] === [] && $summary['encerrados'] > 0) {
                unset($events[$index]);
                $finished++;
                $changed = true;

                continue;
            }

            $events[$index]['horarios'] = $summary['horarios'];

            if ($summary['encerrados'] > 0) {
                $events[$index]['horarios_encerrados_omitidos'] = $summary['encerrados'];
            }

            if ($summary['outros'] !== []) {
                $events[$index]['outros_setores'] = $summary['outros'];
            }

            $events[$index] = $this->withoutFakeRange($events[$index]);
            $changed = true;
        }

        if (! $changed) {
            return $json;
        }

        $events = array_values($events);
        usort($events, fn (mixed $left, mixed $right): int => (is_array($left) ? (string) $this->eventDay($left) : '') <=> (is_array($right) ? (string) $this->eventDay($right) : ''));
        $data[$listKey] = $events;
        $extra = [
            'horarios_em' => 'cada evento',
            'agora' => $now->format('H:i'),
        ];

        if ($finished > 0) {
            $extra['eventos_encerrados_omitidos'] = $finished;
        }

        if ($events === []) {
            $extra['aviso'] = 'Não há próximas datas de visitação abertas. Não cite datas que já passaram.';
        }

        return $this->encode($this->withInstructions($data, $extra));
    }

    public function annotate(string $json, Carbon $now, bool $dropPast): string
    {
        $data = json_decode($json, true);

        if (! is_array($data) || array_key_exists('erro', $data)) {
            return $json;
        }

        $listKey = $this->listKey($data);
        $sectors = $listKey === null ? null : $data[$listKey];

        if (! is_array($sectors) || ! $this->looksLikeSectors($sectors)) {
            return $json;
        }

        $summary = $this->summarize($sectors, $now, $dropPast);

        if ($listKey === null) {
            return $json;
        }

        $data[$listKey] = $summary['sectors'];
        $extra = [
            'horarios' => $summary['horarios'],
            'agora' => $now->format('H:i'),
        ];

        if ($summary['encerrados'] > 0) {
            $extra['horarios_encerrados_omitidos'] = $summary['encerrados'];
        }

        if ($summary['outros'] !== []) {
            $extra['outros_setores'] = $summary['outros'];
        }

        return $this->encode($this->withInstructions($data, $extra));
    }

    /**
     * @param  callable(int): string  $ticketsFor
     */
    public function answer(string $eventsJson, callable $ticketsFor, Carbon $now, string $today, string $period, ?string $date, ?string $site): string
    {
        $tomorrow = date('Y-m-d', (int) strtotime($today.' 12:00:00 +1 day'));

        if ($period === 'data') {
            if ($date === null) {
                $period = 'a_partir_de_hoje';
            } elseif ($date < $today) {
                return 'O dia '.substr(SameDayRecords::label($date), 0, 5).' já passou. Quer que eu veja os próximos dias?';
            } elseif ($date === $today) {
                $period = 'hoje';
            } elseif ($date === $tomorrow) {
                $period = 'amanha';
            }
        }

        $data = json_decode($eventsJson, true);

        if (! is_array($data) || array_key_exists('erro', $data) || ! is_array($data['data'] ?? null)) {
            return $this->unavailable($site);
        }

        $data['data'] = array_values(array_filter($data['data'], function (mixed $event) use ($period, $date, $today, $tomorrow): bool {
            if (! is_array($event)) {
                return false;
            }

            $day = $this->eventDay($event);

            if ($day === null || $day < $today) {
                return false;
            }

            return match ($period) {
                'hoje' => $day === $today,
                'amanha' => $day === $today || $day === $tomorrow,
                'data' => $day === $date,
                default => true,
            };
        }));

        $attached = $data['data'] === []
            ? (string) json_encode($data)
            : $this->attachToEvents((string) json_encode($data), $ticketsFor, $now, $today);
        $decoded = json_decode($attached, true);
        $events = is_array($decoded) ? $this->eventsWithGrade($decoded) : [];

        $reply = match ($period) {
            'proximos_dias' => $this->reply($attached, $today, $site, self::PERIODO_PROXIMOS),
            'amanha' => $this->reply($attached, $today, $site, self::PERIODO_AMANHA),
            default => $events === [] ? $this->emptyAnswer($period, $date, $today, $decoded, $site) : $this->reply($attached, $today, $site),
        };

        return $reply ?? $this->unavailable($site);
    }

    private function emptyAnswer(string $period, ?string $date, string $today, mixed $decoded, ?string $site): string
    {
        $ended = is_array($decoded) && (int) ($decoded['eventos_encerrados_omitidos'] ?? 0) > 0;

        $first = match ($period) {
            'hoje' => $ended
                ? 'Os horários de '.$this->when($today, $today).' já encerraram. 😕'
                : 'Não há visitação aberta para '.$this->when($today, $today).'. 😕',
            'data' => 'Não há visitação aberta para '.$this->when($date, $today).'. 😕',
            default => 'No momento não há datas de visitação abertas. 😕',
        };

        $site = is_string($site) ? rtrim($site, '/') : '';
        $next = $period === 'a_partir_de_hoje'
            ? 'Os ingressos são liberados toda semana. Vale conferir de novo em breve'.($site === '' ? '!' : ": {$site}")
            : 'Quer que eu veja os próximos dias?';

        return $first."\n\n".$next;
    }

    private function unavailable(?string $site): string
    {
        $site = is_string($site) ? rtrim($site, '/') : '';

        return 'Não consegui consultar os horários agora. 😕'
            .($site === '' ? ' Tente de novo em instantes.' : "\n\nVocê pode conferir direto no site: {$site}");
    }

    public const PERIODO_DIA = 'dia';

    public const PERIODO_PROXIMOS = 'proximos';

    public const PERIODO_AMANHA = 'amanha';

    public function reply(string $json, ?string $today = null, ?string $site = null, string $period = self::PERIODO_DIA): ?string
    {
        $data = json_decode($json, true);

        if (! is_array($data) || array_key_exists('erro', $data)) {
            return null;
        }

        $events = $this->eventsWithGrade($data);

        if ($period !== self::PERIODO_DIA && $today !== null && is_array($data['data'] ?? null)) {
            return $this->laterReply($events, $today, $site, $period);
        }

        if ($events === [] && ($data['data'] ?? null) === [] && (int) ($data['eventos_encerrados_omitidos'] ?? 0) > 0) {
            $site = is_string($site) ? rtrim($site, '/') : '';

            return 'No momento não há próximas datas de visitação abertas. 😕'
                ."\n\n".($site === ''
                    ? 'Os ingressos são liberados toda semana. Vale conferir de novo em breve!'
                    : "Os ingressos são liberados toda semana. Vale conferir de novo em breve: {$site}");
        }

        if ($events === []) {
            if (! isset($data['horarios']) || ! is_array($data['horarios'])) {
                return null;
            }

            $events = [['horarios' => $data['horarios'], 'horarios_encerrados_omitidos' => $data['horarios_encerrados_omitidos'] ?? 0]];
        }

        $blocks = [];
        $anyOpen = false;

        foreach ($events as $event) {
            $horarios = is_array($event['horarios'] ?? null) ? $event['horarios'] : [];
            $aviso = $event['horarios_aviso'] ?? null;

            if ($horarios === [] && is_string($aviso) && str_contains($aviso, 'Não foi possível')) {
                continue;
            }

            $block = $this->gradeText(
                $this->eventDay($event),
                $horarios,
                (int) ($event['horarios_encerrados_omitidos'] ?? 0),
                $today,
            );
            $blocks[] = $block['text'];
            $anyOpen = $anyOpen || $block['open'];
        }

        if ($blocks === []) {
            return null;
        }

        $blocks[] = $this->closing($anyOpen, $site);

        return implode("\n\n", $blocks);
    }

    /** @param  array<int, array<string, mixed>>  $events */
    private function laterReply(array $events, string $today, ?string $site, string $period): string
    {
        $tomorrow = date('Y-m-d', (int) strtotime($today.' 12:00:00 +1 day'));
        $wanted = [];
        $todayEvent = null;

        foreach ($events as $event) {
            $day = $this->eventDay($event);

            if ($day === $today) {
                $todayEvent = $event;

                continue;
            }

            if ($day === null || $day < $today) {
                continue;
            }

            if ($period === self::PERIODO_AMANHA && $day !== $tomorrow) {
                continue;
            }

            $wanted[] = $event;
        }

        $blocks = [];
        $anyOpen = false;

        foreach ($wanted as $event) {
            $horarios = is_array($event['horarios'] ?? null) ? $event['horarios'] : [];
            $aviso = $event['horarios_aviso'] ?? null;

            if ($horarios === [] && is_string($aviso) && str_contains($aviso, 'Não foi possível')) {
                $blocks[] = 'Não consegui consultar os horários de '.$this->when($this->eventDay($event), $today).' agora.';

                continue;
            }

            $block = $this->gradeText($this->eventDay($event), $horarios, (int) ($event['horarios_encerrados_omitidos'] ?? 0), $today);
            $blocks[] = $block['text'];
            $anyOpen = $anyOpen || $block['open'];
        }

        if ($blocks !== []) {
            $blocks[] = $this->closing($anyOpen, $site);

            return implode("\n\n", $blocks);
        }

        $lines = [$period === self::PERIODO_AMANHA
            ? 'Ainda não há visitação aberta para '.$this->when($tomorrow, $today).'. 😕'
            : 'Por enquanto não há visitação prevista para os próximos dias. 😕'];

        $todayNote = $this->todayNote($todayEvent, $today);

        if ($todayNote !== null) {
            $lines[] = $todayNote;
        }

        $site = is_string($site) ? rtrim($site, '/') : '';
        $lines[] = $site === ''
            ? 'As novas datas são liberadas toda semana, então vale conferir de novo em breve.'
            : "As novas datas são liberadas toda semana, então vale conferir de novo em breve: {$site}";

        return implode("\n\n", $lines);
    }

    /** @param  array<string, mixed>|null  $event */
    private function todayNote(?array $event, string $today): ?string
    {
        if ($event === null) {
            return null;
        }

        $open = [];

        foreach (is_array($event['horarios'] ?? null) ? $event['horarios'] : [] as $row) {
            if (is_array($row) && in_array($row['situacao'] ?? '', ['disponivel', 'em_andamento'], true)) {
                $open[] = (string) ($row['horario'] ?? '');
            }
        }

        $label = $this->when($today, $today);

        if ($open === []) {
            return 'E '.$label.' as vagas já se esgotaram.';
        }

        return ucfirst($label).' ainda tem vaga às '.$this->joinTimes($open).'. Quer aproveitar?';
    }

    private function closing(bool $anyOpen, ?string $site): string
    {
        $site = is_string($site) ? rtrim($site, '/') : '';

        if ($anyOpen) {
            return $site === ''
                ? 'A entrada é gratuita. Reserve logo, as vagas acabam rápido!'
                : "A entrada é gratuita. Garanta o seu horário: {$site}";
        }

        return $site === ''
            ? 'Que tal escolher outro dia? Os ingressos são liberados toda semana.'
            : "Que tal escolher outro dia? Os ingressos são liberados toda semana em {$site}";
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function eventsWithGrade(array $data): array
    {
        $list = $data['data'] ?? null;

        if (! is_array($list)) {
            return [];
        }

        $events = [];

        foreach ($list as $event) {
            if (is_array($event) && array_key_exists('horarios', $event)) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param  array<int, mixed>  $horarios
     * @return array{text: string, open: bool}
     */
    private function gradeText(?string $day, array $horarios, int $encerrados, ?string $today): array
    {
        $when = $this->when($day, $today);
        $open = [];
        $soldOut = [];
        $closed = [];

        foreach ($horarios as $row) {
            if (! is_array($row)) {
                continue;
            }

            $time = trim((string) ($row['horario'] ?? ''));

            if ($time === '') {
                continue;
            }

            $status = (string) ($row['situacao'] ?? '');

            if ($status === 'disponivel') {
                $open[] = '- '.$time.' — '.$this->spots((int) ($row['vagas'] ?? 0));
            } elseif ($status === 'em_andamento') {
                $open[] = '- '.$time.' — já começou, '.$this->minutes((int) ($row['minutos_restantes'] ?? 0)).' ('.$this->spots((int) ($row['vagas'] ?? 0)).')';
            } elseif ($status === 'esgotado') {
                $soldOut[] = $time;
            } elseif ($status === 'nao_liberado') {
                $closed[] = $time;
            }
        }

        if ($open === [] && $soldOut === [] && $closed === []) {
            $text = $encerrados > 0
                ? "Os horários de {$when} já encerraram."
                : "Não encontrei horários de visitação para {$when}.";

            return ['text' => $text, 'open' => false];
        }

        if ($open === []) {
            $lines = ["Poxa, não há mais vagas para {$when} 😕"];

            if ($closed === []) {
                $lines[] = 'Todos os horários já foram reservados.';
            } else {
                $lines[] = 'Os horários abertos para reserva já estão esgotados, e '.$this->closedPhrase($closed).'.';
            }

            return ['text' => implode("\n", $lines), 'open' => false];
        }

        $lines = ["Boa notícia: ainda há vagas para {$when}! 🎉"];
        array_push($lines, ...$open);

        if ($soldOut !== []) {
            $lines[] = count($soldOut) > 4
                ? 'Os demais horários já estão esgotados.'
                : 'Já esgotados: '.$this->joinTimes($soldOut).'.';
        }

        if ($closed !== []) {
            $lines[] = ucfirst($this->closedPhrase($closed)).'.';
        }

        return ['text' => implode("\n", $lines), 'open' => true];
    }

    /** @param  array<int, string>  $closed */
    private function closedPhrase(array $closed): string
    {
        $times = $this->joinTimes($closed);

        return count($closed) === 1
            ? "o horário das {$times} ainda não foi liberado para reserva"
            : "os horários das {$times} ainda não foram liberados para reserva";
    }

    /** @param  array<int, string>  $times */
    private function joinTimes(array $times): string
    {
        if (count($times) <= 1) {
            return implode('', $times);
        }

        $last = array_pop($times);

        return implode(', ', $times).' e '.$last;
    }

    private function when(?string $day, ?string $today): string
    {
        if ($day === null) {
            return 'esta data';
        }

        $short = substr(SameDayRecords::label($day), 0, 5);

        if ($day === $today) {
            return "hoje ({$short})";
        }

        $weekdays = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
        $timestamp = strtotime($day.' 12:00:00');

        return $timestamp === false ? $short : $weekdays[(int) date('w', $timestamp)].", {$short}";
    }

    private function spots(int $spots): string
    {
        return $spots === 1 ? '1 vaga' : $spots.' vagas';
    }

    private function minutes(int $minutes): string
    {
        return $minutes === 1 ? 'falta 1 minuto' : 'faltam '.$minutes.' minutos';
    }

    /**
     * @param  array<int, mixed>  $sectors
     * @return array{sectors: array<int, mixed>, horarios: array<int, array<string, int|string>>, encerrados: int, outros: array<int, array<string, int|string>>}
     */
    private function summarize(array $sectors, Carbon $now, bool $dropPast): array
    {
        $kept = [];
        $rows = [];
        $outros = [];
        $encerrados = 0;

        foreach ($sectors as $sector) {
            if (! is_array($sector)) {
                $kept[] = $sector;

                continue;
            }

            $nome = trim((string) ($sector['nome'] ?? ''));
            $clock = $this->clock($nome);
            $status = $this->status($sector);

            if ($clock === null) {
                if ($status['situacao'] === 'disponivel') {
                    $outros[] = [
                        'nome' => $nome,
                        'situacao' => 'disponivel',
                        'vagas' => $status['vagas'],
                    ];
                    $kept[] = $this->withoutPrices($this->labeled($sector, $status, null));
                }

                continue;
            }

            if ($dropPast && $this->ended($now, $clock)) {
                $encerrados++;

                continue;
            }

            $row = [
                'horario' => $nome,
                'situacao' => $status['situacao'],
            ];
            $minutos = null;

            if ($dropPast && $status['situacao'] === 'disponivel' && $this->inProgress($now, $clock)) {
                $row['situacao'] = 'em_andamento';
                $minutos = $this->remainingMinutes($now, $clock);
                $row['minutos_restantes'] = $minutos;
                $row['vagas'] = $status['vagas'];
            } elseif ($status['situacao'] === 'disponivel') {
                $row['vagas'] = $status['vagas'];
            }

            $rows[] = ['sort' => $clock[0] * 60 + $clock[1], 'row' => $row];
            $kept[] = $this->withoutPrices($this->labeled($sector, [
                'situacao' => $row['situacao'],
                'vagas' => $status['vagas'],
            ], $minutos));
        }

        usort($rows, fn (array $left, array $right): int => $left['sort'] <=> $right['sort']);

        return [
            'sectors' => $kept,
            'horarios' => array_column($rows, 'row'),
            'encerrados' => $encerrados,
            'outros' => $outros,
        ];
    }

    /**
     * @param  array<string, mixed>  $sector
     * @param  array{situacao: string, vagas: int}  $status
     * @return array<string, mixed>
     */
    private function labeled(array $sector, array $status, ?int $minutos): array
    {
        $sector['situacao'] = $status['situacao'];

        if ($status['situacao'] === 'disponivel' || $status['situacao'] === 'em_andamento') {
            unset($sector['mensagem']);
            $sector['vagas'] = $status['vagas'];
        }

        if ($minutos !== null) {
            $sector['minutos_restantes'] = $minutos;
        }

        return $sector;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function withoutFakeRange(array $event): array
    {
        unset($event['hora_inicio'], $event['hora_fim']);

        if (isset($event['estatisticas']) && is_array($event['estatisticas'])) {
            $totals = $event['estatisticas'];
            unset($totals['valor_min'], $totals['valor_max']);
            $totals['aviso'] = 'Totais do dia inteiro, não vagas de um horário. Não use ao listar turnos.';
            $event['totais_do_dia'] = $totals;
            unset($event['estatisticas']);
        }

        return $event;
    }

    /** @param  array<mixed>  $node
     * @return array<mixed>
     */
    private function withoutPrices(array $node): array
    {
        $clean = [];

        foreach ($node as $key => $value) {
            if (is_string($key) && preg_match('/^(valor(_\w+)?|preco|preço|taxas)$/iu', $key) === 1) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->withoutPrices($value) : $value;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $sector
     * @return array{situacao: string, vagas: int}
     */
    private function status(array $sector): array
    {
        $vagas = 0;
        $ingressos = $sector['ingressos'] ?? [];

        if (! is_array($ingressos)) {
            $ingressos = [];
        }

        foreach ($ingressos as $ingresso) {
            if (! is_array($ingresso) || (int) ($ingresso['mostrar_esgotado'] ?? 0) === 1) {
                continue;
            }

            $lotes = $ingresso['lotes'] ?? [];

            if (! is_array($lotes)) {
                continue;
            }

            foreach ($lotes as $lote) {
                if (! is_array($lote) || (int) ($lote['ativo'] ?? 1) !== 1) {
                    continue;
                }

                $vagas += max(0, (int) ($lote['quantidade'] ?? 0));
            }
        }

        if ($vagas > 0) {
            return ['situacao' => 'disponivel', 'vagas' => $vagas];
        }

        $mensagem = trim((string) ($sector['mensagem'] ?? ''));

        if ($mensagem !== '' || $ingressos !== []) {
            return ['situacao' => 'esgotado', 'vagas' => 0];
        }

        return ['situacao' => 'nao_liberado', 'vagas' => 0];
    }

    /** @param  array<mixed>  $payload */
    private function listKey(array $payload): ?string
    {
        if (isset($payload['data']) && is_array($payload['data']) && array_is_list($payload['data'])) {
            return 'data';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, mixed>|null
     */
    private function sectorsOf(array $payload): ?array
    {
        $listKey = $this->listKey($payload);

        if ($listKey === null || ! $this->looksLikeSectors($payload[$listKey])) {
            return null;
        }

        return $payload[$listKey];
    }

    /** @param  array<int, mixed>  $list */
    private function looksLikeSectors(array $list): bool
    {
        foreach ($list as $item) {
            if (is_array($item) && (array_key_exists('ingressos', $item) || array_key_exists('mensagem', $item))) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $event */
    private function isEvent(array $event): bool
    {
        if (! isset($event['id']) || ! is_numeric($event['id'])) {
            return false;
        }

        return isset($event['data_inicio']) || isset($event['hora_inicio']) || isset($event['data_fim']);
    }

    /** @param  array<string, mixed>  $event */
    private function eventDay(array $event): ?string
    {
        foreach (['data_inicio', 'data_fim', 'data'] as $key) {
            if (! isset($event[$key]) || ! is_string($event[$key])) {
                continue;
            }

            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $event[$key], $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /** @return array{0: int, 1: int}|null */
    private function clock(string $nome): ?array
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $nome, $match) !== 1) {
            return null;
        }

        $hour = (int) $match[1];
        $minute = (int) $match[2];

        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return [$hour, $minute];
    }

    /** @param  array{0: int, 1: int}  $clock */
    private function ended(Carbon $now, array $clock): bool
    {
        return $now->getTimestamp() >= $this->end($now, $clock)->getTimestamp();
    }

    /** @param  array{0: int, 1: int}  $clock */
    private function inProgress(Carbon $now, array $clock): bool
    {
        $start = $this->start($now, $clock)->getTimestamp();
        $end = $this->end($now, $clock)->getTimestamp();
        $instant = $now->getTimestamp();

        return $instant >= $start && $instant < $end;
    }

    /** @param  array{0: int, 1: int}  $clock */
    private function remainingMinutes(Carbon $now, array $clock): int
    {
        $seconds = $this->end($now, $clock)->getTimestamp() - $now->getTimestamp();

        return max(1, (int) ceil($seconds / 60));
    }

    /** @param  array{0: int, 1: int}  $clock */
    private function start(Carbon $now, array $clock): Carbon
    {
        return $now->copy()->setTime($clock[0], $clock[1], 0);
    }

    /** @param  array{0: int, 1: int}  $clock */
    private function end(Carbon $now, array $clock): Carbon
    {
        return $this->start($now, $clock)->addMinutes(self::PERMANENCIA_MINUTOS);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function withInstructions(array $data, array $extra): array
    {
        $payload = ['como_responder_horarios' => self::COMO];

        foreach ($extra as $key => $value) {
            $payload[$key] = $value;
        }

        foreach ($data as $key => $value) {
            if ($key === 'como_responder_horarios') {
                continue;
            }

            $payload[$key] = $value;
        }

        return $payload;
    }

    /** @param  array<string, mixed>  $payload */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? '{"erro":"Não foi possível consultar agora."}' : $json;
    }
}
