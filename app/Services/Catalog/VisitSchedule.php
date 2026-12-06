<?php

namespace App\Services\Catalog;

use Illuminate\Support\Carbon;

/**
 * Consulta única de vagas para sites com lista de eventos e grade de ingressos.
 * O modelo escolhe o período; a resposta ao visitante é montada aqui, a partir da API.
 */
final class VisitSchedule
{
    public const TOOL = 'consultar_horarios';

    private const EVENTS = 'listar_eventos';

    private const TICKETS = 'ingressos_evento';

    public function __construct(private TenantCatalogRunner $runner) {}

    public static function supports(?TenantCatalogRunner $runner): bool
    {
        return $runner !== null && $runner->has(self::EVENTS) && $runner->has(self::TICKETS);
    }

    /** @return array<int, string> */
    public static function replacedTools(): array
    {
        return [self::EVENTS, self::TICKETS];
    }

    /** @return array<string, mixed> */
    public static function definition(string $today): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => self::TOOL,
                'description' => 'Consulta no site as datas de visitação, os turnos e as vagas de cada turno. '
                    .'Use sempre que a pessoa quiser saber se há vaga, quais horários ou dias estão abertos, se está esgotado, ou quais eventos e visitações estão previstos. '
                    .'Não use para valor do ingresso, regras, crianças, animais, chuva, atraso, login, grupos ou contatos: essas respostas estão no prompt.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'periodo' => [
                            'type' => 'string',
                            'enum' => ['hoje', 'amanha', 'proximos_dias', 'data', 'a_partir_de_hoje'],
                            'description' => 'hoje: só hoje. amanha: só amanhã. '
                                .'proximos_dias: só datas depois de hoje ("próximos", "depois de hoje", "sem ser hoje", "semana que vem"). '
                                .'data: um dia específico, como "sábado" ou "dia 12"; informe data. '
                                .'a_partir_de_hoje: hoje e os dias seguintes, quando a pessoa não disser quando. '
                                .'Em perguntas curtas de continuação ("e amanhã?", "e no sábado?"), use o período dessa nova pergunta.',
                        ],
                        'data' => [
                            'type' => 'string',
                            'description' => 'AAAA-MM-DD. Obrigatória quando periodo for data. Hoje é '.$today.'.',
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
        return 'Para vagas, horários, datas e eventos previstos, chame '.self::TOOL.' antes de responder. '
            .'Nunca responda vagas ou turnos com o horário de funcionamento do prompt. '
            .'Para valor, regras, crianças, animais, chuva, login, grupos e contatos, responda pelo prompt sem chamar '.self::TOOL.'.';
    }

    /** @param  array<string, mixed>  $call */
    public function run(array $call, Carbon $now, string $today, ?string $site): string
    {
        $arguments = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
        $arguments = is_array($arguments) ? $arguments : [];
        $period = is_string($arguments['periodo'] ?? null) ? $arguments['periodo'] : 'a_partir_de_hoje';
        $date = is_string($arguments['data'] ?? null) ? trim($arguments['data']) : null;

        if ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            $date = null;
        }

        $events = $this->runner->run(['function' => ['name' => self::EVENTS, 'arguments' => '{}']]);

        return (new VisitSlots)->answer(
            $events,
            fn (int $id): string => $this->runner->run([
                'function' => ['name' => self::TICKETS, 'arguments' => (string) json_encode(['id' => $id])],
            ]),
            $now,
            $today,
            $period,
            $date,
            $site,
        );
    }
}
