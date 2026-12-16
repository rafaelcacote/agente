<?php

namespace App\Services\Catalog;

use Illuminate\Support\Carbon;

/**
 * Transforma a grade bruta de ingressos em turnos com situação.
 * Horário já encerrado no dia de hoje sai da lista: a permanência de cada turno é 20 minutos.
 *
 * O saldo de cada horário vem de quantidade_restante. lotes[].quantidade é a capacidade
 * do turno e não baixa com as reservas: só serve para saber se há vaga quando o saldo
 * não vem, e nunca vai para o modelo. O saldo só é informado em turno com ingresso à
 * venda: a API também traz saldo em horário não liberado e em setor que não é visita.
 */
final class VisitSlots
{
    private const PERMANENCIA_MINUTOS = 20;

    /** @var array<int, string> */
    private array $upcomingDays = [];

    public const COMO = 'Liste somente os itens de horarios. Cada um tem horario e situacao: disponivel (há vaga; vagas é o saldo do horário, quando vier), em_andamento (o turno começou e ainda há vaga; informe minutos_restantes), esgotado (sem vaga) ou nao_liberado (ainda não abriu para reserva). Comece pelos que têm vaga. Se houver, diga em seguida quais estão esgotados e quais não foram liberados. Não cite horário ausente dessa lista, nem os que já encerraram. Só cite número de vagas que esteja em vagas daquele horário; sem esse campo, diga só que há vaga. Não some as vagas dos horários. Não descreva a visitação como um intervalo único e não use totais do dia como vagas de um turno. Não fale de preço. Se horarios vier vazio, diga que não há turno com vaga nesse período.';

    /** Como o modelo deve transformar o resultado de consult() em resposta ao visitante. */
    public const COMO_RESPOSTA = 'Escreva a resposta ao visitante com estes dados, no tom do atendimento. '
        .'Responda primeiro exatamente o que a pessoa perguntou: se ela citou um dia ou um horário, fale dele antes de tudo. '
        .'Se a mensagem também tiver outra dúvida (cancelamento, troca de data, regras, crianças), responda essa parte pelo prompt, na mesma mensagem. '
        .'Se a pessoa disse que você errou, reconheça em poucas palavras e responda certo. '
        .'Com até 4 turnos com vaga, cite cada horário com o número de vagas, por exemplo "15h30 (9 vagas)". Com mais, resuma em faixas (por exemplo, "das 15h às 16h30 e das 18h30 às 20h30") e ofereça a lista completa. '
        .'vagas_por_horario traz quantas vagas restam agora em cada turno com vaga. Se perguntarem quantas vagas há, liste cada horário com o número dele, mesmo que sejam muitos. Se perguntarem de um horário, diga o número dele. '
        .'Use só os números desta consulta, nunca um número dito antes nesta conversa. Não some os horários nem informe total do dia. '
        .'Turno com vaga que não esteja em vagas_por_horario: diga só que há vaga e que a quantidade não aparece na consulta; nunca calcule nem estime. '
        .'Se a pessoa vai em grupo e disse quantas pessoas são, indique os horários com vagas suficientes e avise que o número muda conforme as reservas. '
        .'Esgotados e ainda não liberados: mencione em uma frase curta, só quando ajudar (por exemplo, quando a pessoa perguntou por um deles ou quando não há vaga). '
        .'turnos_em_andamento_com_vaga já começaram: diga quantos minutos restam. '
        .'Estes dados mostram só as datas abertas no site, nunca as reservas da pessoa: não conclua nada sobre o agendamento dela a partir deles (por exemplo, que não precisa cancelar). Dúvida sobre reserva já feita se responde pelo prompt ou com o contato do suporte. '
        .'situacao_de_hoje aparece quando a pessoa pediu os próximos dias: se não houver datas, ou se hoje ainda tiver vaga, mencione hoje em uma frase. '
        .'Se um dia pedido estiver em datas_pedidas_sem_visitacao, diga que ainda não há visitação aberta nele e ofereça as outras_datas_com_visitacao. Se não houver outras, diga que os ingressos são liberados toda semana no site. '
        .'turnos_ainda_nao_liberados ainda não abriram para reserva: não invente quando abrem. '
        .'Use link_reserva só quando houver vaga e a pessoa puder reservar, e não repita o link se ele já foi enviado nesta conversa. '
        .'Não cite horário, vaga ou data que não esteja nestes dados. Não fale de preço. Texto simples, sem negrito nem títulos.';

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
    /**
     * Consulta os dias pedidos e devolve os dados para o modelo redigir a resposta,
     * mais um texto pronto que só é usado se o modelo não responder.
     *
     * @param  callable(int): string  $ticketsFor
     * @param  array<int, string>  $dates  dias pedidos, quando periodo for data
     * @return array{dados: array<string, mixed>, texto: string}
     */
    public function consult(string $eventsJson, callable $ticketsFor, Carbon $now, string $today, string $period, array $dates, ?string $site): array
    {
        $tomorrow = date('Y-m-d', (int) strtotime($today.' 12:00:00 +1 day'));
        $dates = array_values(array_unique(array_filter($dates, fn (mixed $day): bool => is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1)));
        sort($dates);
        $passed = [];
        $passedOnly = null;

        if ($period === 'data') {
            $passed = array_values(array_filter($dates, fn (string $day): bool => $day < $today));
            $dates = array_values(array_filter($dates, fn (string $day): bool => $day >= $today));

            if ($dates === [] && $passed === []) {
                $period = 'a_partir_de_hoje';
            } elseif ($dates === []) {
                $passedOnly = 'O dia '.substr(SameDayRecords::label($passed[0]), 0, 5).' já passou. Quer que eu veja os próximos dias?';
            } elseif ($dates === [$today]) {
                $period = 'hoje';
            } elseif ($dates === [$tomorrow]) {
                $period = 'amanha';
            }
        }

        $wanted = match ($period) {
            'hoje' => [$today],
            'amanha' => [$tomorrow],
            'data' => $dates,
            default => null,
        };

        $data = json_decode($eventsJson, true);

        if (! is_array($data) || array_key_exists('erro', $data) || ! is_array($data['data'] ?? null)) {
            return [
                'dados' => $this->withGuidance(['erro' => 'Não foi possível consultar os horários agora.'], $site),
                'texto' => $this->unavailable($site),
            ];
        }

        if ($passedOnly !== null) {
            $this->collectUpcomingDays($data['data'], $today);

            return [
                'dados' => $this->withGuidance([
                    'hoje' => $this->when($today, $today),
                    'datas_que_ja_passaram' => array_map(fn (string $day): string => $this->when($day, $today), $passed),
                    'datas' => [],
                    'outras_datas_com_visitacao' => $this->otherDayLabels([], $today),
                ], $site),
                'texto' => $passedOnly,
            ];
        }

        $attached = null;
        $texto = $this->answerText($data, $ticketsFor, $now, $today, $period, $dates, $site, $attached);
        $decoded = json_decode($attached, true);

        return [
            'dados' => $this->facts(is_array($decoded) ? $decoded : [], $now, $today, $period, $wanted, $passed, $site),
            'texto' => $texto,
        ];
    }

    /**
     * Texto pronto da consulta. Mantido como reserva quando o modelo não devolve texto.
     *
     * @param  callable(int): string  $ticketsFor
     */
    public function answer(string $eventsJson, callable $ticketsFor, Carbon $now, string $today, string $period, ?string $date, ?string $site): string
    {
        return $this->consult($eventsJson, $ticketsFor, $now, $today, $period, $date === null ? [] : [$date], $site)['texto'];
    }

    /** @param  array<int, mixed>  $events */
    private function collectUpcomingDays(array $events, string $today): void
    {
        $this->upcomingDays = [];

        foreach ($events as $event) {
            $day = is_array($event) ? $this->eventDay($event) : null;

            if ($day !== null && $day >= $today) {
                $this->upcomingDays[$day] = $day;
            }
        }

        ksort($this->upcomingDays);
        $this->upcomingDays = array_values($this->upcomingDays);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  callable(int): string  $ticketsFor
     * @param  array<int, string>  $dates
     */
    private function answerText(array $data, callable $ticketsFor, Carbon $now, string $today, string $period, array $dates, ?string $site, ?string &$attached): string
    {
        $tomorrow = date('Y-m-d', (int) strtotime($today.' 12:00:00 +1 day'));
        $date = $dates[0] ?? null;

        $this->collectUpcomingDays($data['data'], $today);

        $data['data'] = array_values(array_filter($data['data'], function (mixed $event) use ($period, $dates, $today, $tomorrow): bool {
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
                'data' => in_array($day, $dates, true),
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

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<int, string>|null  $wanted  dias pedidos; null quando a pergunta não citou um dia
     * @param  array<int, string>  $passed
     * @return array<string, mixed>
     */
    private function facts(array $decoded, Carbon $now, string $today, string $period, ?array $wanted, array $passed, ?string $site): array
    {
        $days = [];

        foreach (is_array($decoded['data'] ?? null) ? $decoded['data'] : [] as $event) {
            $day = is_array($event) ? $this->eventDay($event) : null;

            if ($day === null || $day < $today) {
                continue;
            }

            if ($wanted !== null && ! in_array($day, $wanted, true)) {
                continue;
            }

            if ($period === 'proximos_dias' && $day === $today) {
                $todayFacts = $this->dayFacts($event, $day, $today);

                continue;
            }

            $days[] = $this->dayFacts($event, $day, $today);
        }

        $weekdays = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
        $facts = [
            'hoje' => $weekdays[(int) date('w', (int) strtotime($today.' 12:00:00'))].', '.SameDayRecords::label($today),
            'agora' => $now->format('H:i'),
            'pedido' => match ($period) {
                'proximos_dias' => 'próximos dias, sem contar hoje',
                'a_partir_de_hoje' => 'qualquer data a partir de hoje',
                default => implode(' e ', array_map(fn (string $day): string => $this->when($day, $today), $wanted ?? [])),
            },
            'datas' => $days,
        ];

        if (isset($todayFacts)) {
            $facts['situacao_de_hoje'] = $todayFacts;
        }

        if ($wanted !== null) {
            $missing = array_values(array_diff($wanted, array_column($days, 'data')));

            if ($missing !== []) {
                $facts['datas_pedidas_sem_visitacao'] = array_map(fn (string $day): string => $this->when($day, $today), $missing);
            }

            if (in_array($today, $missing, true) && (int) ($decoded['eventos_encerrados_omitidos'] ?? 0) > 0) {
                $facts['observacao'] = 'Os turnos de hoje já encerraram.';
            }

            $others = $this->otherDayLabels(array_merge($wanted, $passed), $today);

            if ($others !== []) {
                $facts['outras_datas_com_visitacao'] = $others;
            }
        }

        if ($passed !== []) {
            $facts['datas_que_ja_passaram'] = array_map(fn (string $day): string => $this->when($day, $today), $passed);
        }

        return $this->withGuidance($facts, $site);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function dayFacts(array $event, string $day, string $today): array
    {
        $facts = ['data' => $day, 'dia' => $this->when($day, $today)];
        $open = [];
        $running = [];
        $soldOut = [];
        $closed = [];
        $places = [];

        foreach (is_array($event['horarios'] ?? null) ? $event['horarios'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $time = trim((string) ($row['horario'] ?? ''));

            if (isset($row['vagas'])) {
                $places[$time] = (int) $row['vagas'];
            }

            match ((string) ($row['situacao'] ?? '')) {
                'disponivel' => $open[] = $time,
                'em_andamento' => $running[] = ['horario' => $time, 'minutos_restantes' => (int) ($row['minutos_restantes'] ?? 0)],
                'esgotado' => $soldOut[] = $time,
                'nao_liberado' => $closed[] = $time,
                default => null,
            };
        }

        $facts['turnos_com_vaga'] = $open;

        if ($running !== []) {
            $facts['turnos_em_andamento_com_vaga'] = $running;
        }

        if ($places !== []) {
            $facts['vagas_por_horario'] = $places;
        }

        $facts['turnos_esgotados'] = $soldOut;
        $facts['turnos_ainda_nao_liberados'] = $closed;

        if ((int) ($event['horarios_encerrados_omitidos'] ?? 0) > 0) {
            $facts['turnos_que_ja_encerraram_hoje'] = (int) $event['horarios_encerrados_omitidos'];
        }

        if (is_string($event['horarios_aviso'] ?? null)) {
            $facts['aviso'] = $event['horarios_aviso'];
        }

        return $facts;
    }

    /**
     * @param  array<int, string>  $exclude
     * @return array<int, string>
     */
    private function otherDayLabels(array $exclude, string $today): array
    {
        $days = array_values(array_filter($this->upcomingDays, fn (string $day): bool => ! in_array($day, $exclude, true)));

        return array_map(fn (string $day): string => $this->shortWhen($day, $today), array_slice($days, 0, 6));
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function withGuidance(array $facts, ?string $site): array
    {
        $site = is_string($site) ? rtrim($site, '/') : '';

        if ($site !== '') {
            $facts['link_reserva'] = $site;
        }

        $facts['como_responder'] = self::COMO_RESPOSTA;

        return $facts;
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
        $others = $period === 'a_partir_de_hoje' ? null : $this->otherDatesNote(array_filter([$today, $date]), $today);
        $next = $others ?? 'Os ingressos são liberados toda semana. Vale conferir de novo em breve'.($site === '' ? '!' : ": {$site}");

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

        $events = array_values(array_filter($events, fn (array $event): bool => ! $this->failed($event)));

        return $events === [] ? null : $this->renderDays($events, $today, $site);
    }

    /** @param  array<int, array<string, mixed>>  $events */
    private function renderDays(array $events, ?string $today, ?string $site): string
    {
        if (count($events) === 1) {
            $event = $events[0];

            if ($this->failed($event)) {
                return 'Não consegui consultar os horários de '.$this->when($this->eventDay($event), $today).' agora.';
            }

            $block = $this->gradeText(
                $this->eventDay($event),
                is_array($event['horarios'] ?? null) ? $event['horarios'] : [],
                (int) ($event['horarios_encerrados_omitidos'] ?? 0),
                $today,
            );

            return $block['text']."\n\n".$this->closing($block['open'], $site);
        }

        $lines = ['Estas são as próximas datas de visitação: 🗓️'];
        $anyOpen = false;

        foreach ($events as $event) {
            $summary = $this->daySummary($event, $today);

            if ($summary === null) {
                continue;
            }

            $lines[] = $summary['text'];
            $anyOpen = $anyOpen || $summary['open'];
        }

        $text = implode("\n", $lines);

        if ($anyOpen) {
            $text .= "\n\nQuer ver todos os horários de algum desses dias?";
        }

        return $text."\n\n".$this->closing($anyOpen, $site);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{text: string, open: bool}|null
     */
    private function daySummary(array $event, ?string $today): ?array
    {
        $label = '- '.ucfirst($this->shortWhen($this->eventDay($event), $today)).': ';

        if ($this->failed($event)) {
            return ['text' => $label.'não consegui consultar agora', 'open' => false];
        }

        $open = [];
        $soldOut = 0;
        $closed = 0;

        foreach (is_array($event['horarios'] ?? null) ? $event['horarios'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $status = (string) ($row['situacao'] ?? '');

            if ($status === 'disponivel' || $status === 'em_andamento') {
                $open[] = (string) ($row['horario'] ?? '');
            } elseif ($status === 'esgotado') {
                $soldOut++;
            } elseif ($status === 'nao_liberado') {
                $closed++;
            }
        }

        if ($open !== []) {
            $text = match (true) {
                count($open) === 1 => 'vaga só às '.$open[0],
                count($open) <= 3 => 'vaga às '.$this->joinTimes($open),
                default => 'vaga em '.count($open).' horários, das '.$open[0].' às '.$open[count($open) - 1],
            };

            return ['text' => $label.$text, 'open' => true];
        }

        if ($soldOut > 0) {
            return ['text' => $label.'esgotado', 'open' => false];
        }

        if ($closed > 0) {
            return ['text' => $label.'ainda não liberado para reserva', 'open' => false];
        }

        return null;
    }

    /** @param  array<string, mixed>  $event */
    private function failed(array $event): bool
    {
        $aviso = $event['horarios_aviso'] ?? null;

        return ($event['horarios'] ?? []) === [] && is_string($aviso) && str_contains($aviso, 'Não foi possível');
    }

    /** @param  array<int, string>  $exclude */
    private function otherDatesNote(array $exclude, string $today): ?string
    {
        $days = array_values(array_filter($this->upcomingDays, fn (string $day): bool => ! in_array($day, $exclude, true)));

        if ($days === []) {
            return null;
        }

        $labels = array_map(fn (string $day): string => $this->shortWhen($day, $today), array_slice($days, 0, 5));

        return count($labels) === 1
            ? 'Há visitação prevista para '.$labels[0].'. Quer ver os horários?'
            : 'Há visitação prevista para '.$this->joinTimes($labels).'. Quer ver os horários de algum desses dias?';
    }

    private function shortWhen(?string $day, ?string $today): string
    {
        if ($day === null) {
            return 'esta data';
        }

        $short = substr(SameDayRecords::label($day), 0, 5);

        if ($day === $today) {
            return "hoje ({$short})";
        }

        $weekdays = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
        $timestamp = strtotime($day.' 12:00:00');

        return $timestamp === false ? $short : $weekdays[(int) date('w', $timestamp)]." ({$short})";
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

        if ($wanted !== []) {
            return $this->renderDays($wanted, $today, $site);
        }

        $lines = [$period === self::PERIODO_AMANHA
            ? 'Ainda não há visitação aberta para '.$this->when($tomorrow, $today).'. 😕'
            : 'Por enquanto não há visitação prevista para os próximos dias. 😕'];

        $todayNote = $this->todayNote($todayEvent, $today);

        if ($todayNote !== null) {
            $lines[] = $todayNote;
        }

        $others = $this->otherDatesNote([$today, $tomorrow], $today);

        if ($others !== null) {
            $lines[] = $others;
        } else {
            $site = is_string($site) ? rtrim($site, '/') : '';
            $lines[] = $site === ''
                ? 'As novas datas são liberadas toda semana, então vale conferir de novo em breve.'
                : "As novas datas são liberadas toda semana, então vale conferir de novo em breve: {$site}";
        }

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
                $open[] = '- '.$time.(isset($row['vagas']) ? ' — '.$this->places((int) $row['vagas']) : '');
            } elseif ($status === 'em_andamento') {
                $open[] = '- '.$time.' — '.(isset($row['vagas']) ? $this->places((int) $row['vagas']).', ' : '').'já começou, '.$this->minutes((int) ($row['minutos_restantes'] ?? 0));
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

    private function places(int $places): string
    {
        return $places === 1 ? '1 vaga' : $places.' vagas';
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
            $situacao = $this->status($sector);

            if ($clock === null) {
                if ($situacao === 'disponivel') {
                    $outros[] = [
                        'nome' => $nome,
                        'situacao' => 'disponivel',
                    ];
                    $kept[] = $this->withoutPricesAndCapacity($this->labeled($sector, $situacao, null));
                }

                continue;
            }

            if ($dropPast && $this->ended($now, $clock)) {
                $encerrados++;

                continue;
            }

            $row = [
                'horario' => $nome,
                'situacao' => $situacao,
            ];
            $minutos = null;
            $vagas = $situacao === 'disponivel' ? $this->stock($sector)['saldo'] : null;

            if ($vagas !== null) {
                $row['vagas'] = $vagas;
            }

            if ($dropPast && $situacao === 'disponivel' && $this->inProgress($now, $clock)) {
                $row['situacao'] = 'em_andamento';
                $minutos = $this->remainingMinutes($now, $clock);
                $row['minutos_restantes'] = $minutos;
            }

            $rows[] = ['sort' => $clock[0] * 60 + $clock[1], 'row' => $row];
            $kept[] = $this->withoutPricesAndCapacity($this->labeled($sector, $row['situacao'], $minutos));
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
     * @return array<string, mixed>
     */
    private function labeled(array $sector, string $situacao, ?int $minutos): array
    {
        $sector['situacao'] = $situacao;

        if ($situacao === 'disponivel' || $situacao === 'em_andamento') {
            unset($sector['mensagem']);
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
    private function withoutPricesAndCapacity(array $node): array
    {
        $clean = [];

        foreach ($node as $key => $value) {
            if (is_string($key) && preg_match('/^(valor(_\w+)?|preco|preço|taxas|quantidade(_\w+)?|vendidos)$/iu', $key) === 1) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->withoutPricesAndCapacity($value) : $value;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $sector
     */
    private function status(array $sector): string
    {
        if ($this->stock($sector)['aberto']) {
            return 'disponivel';
        }

        $mensagem = trim((string) ($sector['mensagem'] ?? ''));

        if ($mensagem !== '' || (is_array($sector['ingressos'] ?? null) && $sector['ingressos'] !== [])) {
            return 'esgotado';
        }

        return 'nao_liberado';
    }

    /**
     * Vagas dos lotes à venda. O saldo é null quando o site não informa
     * quantidade_restante em todos eles: aí só dá para dizer que há vaga.
     *
     * @param  array<string, mixed>  $sector
     * @return array{aberto: bool, saldo: int|null}
     */
    private function stock(array $sector): array
    {
        $aberto = false;
        $saldo = 0;
        $informado = true;
        $ingressos = is_array($sector['ingressos'] ?? null) ? $sector['ingressos'] : [];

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

                if (is_numeric($lote['quantidade_restante'] ?? null)) {
                    $restante = max(0, (int) $lote['quantidade_restante']);
                    $saldo += $restante;
                    $aberto = $aberto || $restante > 0;
                } elseif ((int) ($lote['quantidade'] ?? 0) > 0) {
                    $informado = false;
                    $aberto = true;
                }
            }
        }

        // O limite do horário vale mais do que a soma dos lotes.
        if (is_numeric($sector['quantidade_restante'] ?? null)) {
            $limite = max(0, (int) $sector['quantidade_restante']);
            $saldo = min($saldo, $limite);
            $aberto = $aberto && $limite > 0;
        }

        return ['aberto' => $aberto, 'saldo' => $aberto && $informado ? $saldo : null];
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
