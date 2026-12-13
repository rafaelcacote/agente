<?php

namespace App\Services\Catalog;

use Illuminate\Support\Carbon;

/**
 * Consulta única de vagas para sites com lista de eventos e grade de ingressos.
 * A consulta monta os turnos a partir da API; o modelo escreve a resposta com esses dados.
 */
final class VisitSchedule
{
    public const TOOL = 'consultar_eventos_e_horarios';

    private const EVENTS = 'listar_eventos';

    private const TICKETS = 'ingressos_evento';

    private const DETAIL = 'detalhe_evento';

    public function __construct(private TenantCatalogRunner $runner) {}

    public static function supports(?TenantCatalogRunner $runner): bool
    {
        return $runner !== null && $runner->has(self::EVENTS) && $runner->has(self::TICKETS);
    }

    /** @return array<int, string> */
    public static function replacedTools(): array
    {
        return [self::EVENTS, self::TICKETS, self::DETAIL];
    }

    public static function calendar(string $today): string
    {
        $weekdays = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
        $days = [];

        for ($offset = 0; $offset < 14; $offset++) {
            $timestamp = (int) strtotime($today.' 12:00:00 +'.$offset.' day');
            $suffix = match ($offset) {
                0 => ' (hoje)',
                1 => ' (amanhã)',
                default => '',
            };
            $days[] = $weekdays[(int) date('w', $timestamp)].' '.date('Y-m-d', $timestamp).$suffix;
        }

        return implode(', ', $days);
    }

    /** @return array<string, mixed> */
    public static function definition(string $today): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => self::TOOL,
                'description' => 'Única fonte de eventos, datas de visitação, horários e vagas do site. '
                    .'Os eventos deste site são as visitações. Chame sempre que a pessoa perguntar sobre eventos, próximos eventos, datas, horários, vagas, se está esgotado ou se dá para ir em algum dia. '
                    .'Nunca diga que não tem acesso a eventos ou horários sem chamar esta consulta. '
                    .'Não use para valor do ingresso, regras, crianças, animais, chuva, atraso, login, cadastro, cancelamento, troca de data ou de titular, grupos ou contatos: essas respostas estão no prompt. '
                    .'Devolve os dados; a resposta ao visitante é você quem escreve, seguindo como_responder. '
                    .'Calendário: '.self::calendar($today).'.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'periodo' => [
                            'type' => 'string',
                            'enum' => ['hoje', 'amanha', 'proximos_dias', 'data', 'a_partir_de_hoje'],
                            'description' => 'hoje: só hoje. amanha: só amanhã. '
                                .'proximos_dias: datas depois de hoje ("próximos eventos", "depois de hoje", "sem ser hoje", "semana que vem"). '
                                .'data: um dia da semana ou do mês ("sábado", "quarta", "dia 12"); informe data. '
                                .'a_partir_de_hoje: quando a pessoa não disser quando ("quais eventos temos?", "tem vaga?"). '
                                .'Em continuações curtas ("e amanhã?", "e no sábado?"), use o período da nova pergunta.',
                        ],
                        'data' => [
                            'type' => 'string',
                            'description' => 'AAAA-MM-DD, obrigatória quando periodo for data. Pegue no calendário: "sábado" é o próximo sábado da lista. '
                                .'Calendário: '.self::calendar($today).'.',
                        ],
                    ],
                    'required' => ['periodo'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public static function instructions(): string
    {
        return 'Para eventos, vagas, horários e datas, chame '.self::TOOL.' antes de responder. Ela consulta o site na hora. '
            .'Nunca diga que não tem informação sobre eventos ou horários sem chamar essa consulta. '
            .'Nunca responda vagas ou turnos com o horário de funcionamento do prompt. '
            .'Para valor, regras, crianças, animais, chuva, login, grupos e contatos, responda pelo prompt sem chamar '.self::TOOL.'. '
            .'Pergunta sobre uma reserva que a pessoa já fez (cancelar, desmarcar, trocar data ou titular, ver o ingresso) não é sobre vagas: não chame '.self::TOOL.'. '
            .'Responda pelo prompt e, se ele não tiver a resposta, passe o contato do suporte. A consulta mostra só as datas abertas no site, nunca as reservas de alguém.';
    }

    /** A mensagem fala de uma reserva que a pessoa já fez, não de vagas. */
    public static function asksAboutOwnBooking(string $message): bool
    {
        $text = mb_strtolower($message);

        return preg_match('/cancel|desmarc|remarc|reagend|trocar (a |de )?(data|dia|hor[aá]rio|titular)|mudar (a |de )?(data|dia|hor[aá]rio|titular)|alterar (a |de )?(data|dia|hor[aá]rio|titular)|titularidade|transferir (o |meu |meus )?ingresso|n[aã]o vou (poder )?(ir|comparecer)|meu (agendamento|ingresso)|minha reserva/u', $text) === 1;
    }

    /**
     * Executa a consulta. Um dia citado na última mensagem da pessoa vale mais
     * do que o período escolhido pelo modelo, que errava a conta de "domingo" ou "dia 12".
     *
     * @param  array<string, mixed>  $call
     * @return array{dados: array<string, mixed>, texto: string}
     */
    public function run(array $call, Carbon $now, string $today, ?string $site, string $lastUserMessage = ''): array
    {
        $arguments = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
        $arguments = is_array($arguments) ? $arguments : [];
        $period = is_string($arguments['periodo'] ?? null) ? $arguments['periodo'] : 'a_partir_de_hoje';
        $date = is_string($arguments['data'] ?? null) ? trim($arguments['data']) : null;
        $dates = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? [$date] : [];

        $requested = RequestedDays::resolve($lastUserMessage, $today);

        if ($requested !== null) {
            $period = $requested['periodo'];
            $dates = $requested['datas'];
        }

        $events = $this->runner->run(['function' => ['name' => self::EVENTS, 'arguments' => '{}']]);

        $result = (new VisitSlots)->consult(
            $events,
            fn (int $id): string => $this->runner->run([
                'function' => ['name' => self::TICKETS, 'arguments' => (string) json_encode(['id' => $id])],
            ]),
            $now,
            $today,
            $period,
            $dates,
            $site,
        );

        if (self::asksAboutOwnBooking($lastUserMessage)) {
            $result['dados'] = ['atencao' => 'A pessoa perguntou sobre uma reserva que já fez, não sobre vagas. '
                .'Responda essa dúvida pelo prompt; se ele não trouxer a regra, diga que não tem essa informação e passe o contato do suporte. '
                .'Não diga que ela não precisa cancelar nem que a reserva não existe: esta consulta não enxerga reservas.'] + $result['dados'];
        }

        return $result;
    }
}
