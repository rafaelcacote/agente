<?php

namespace App\Services\Catalog;

class CatalogToolRunner
{
    private SiteCatalog $catalog;

    public function __construct(private string $baseUrl)
    {
        $this->catalog = new SiteCatalog($baseUrl);
    }

    public static function instructions(): string
    {
        return 'Você pode consultar o site com as ferramentas disponíveis. Use-as para eventos, horários, estoque, preços e notícias. Não invente esses dados. A capacidade e a ocupação vêm da lista de eventos, no campo estatisticas. Um horário está esgotado quando esgotado é true. Valor 0 é ingresso gratuito. Não informe e-mail de autor. Se a ferramenta devolver erro, diga que não conseguiu consultar agora.';
    }

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            self::tool('listar_eventos', 'Lista os eventos em destaque, com data, horário, local, capacidade e preços.', []),
            self::tool('detalhe_evento', 'Endereço, cidade e mapa de um evento que está na lista.', [
                'evento_id' => ['type' => 'integer', 'description' => 'Id do evento retornado por listar_eventos.'],
            ], ['evento_id']),
            self::tool('ingressos_evento', 'Horários, tipos de ingresso, valor e quantidade em estoque de um evento da lista.', [
                'evento_id' => ['type' => 'integer', 'description' => 'Id do evento retornado por listar_eventos.'],
            ], ['evento_id']),
            self::tool('listar_noticias', 'Notícias exibidas na home: título, resumo, data, categoria e URL.', []),
        ];
    }

    /** @param  array<string, mixed>  $call */
    public function run(array $call): string
    {
        $name = (string) ($call['function']['name'] ?? '');
        $arguments = (string) ($call['function']['arguments'] ?? '{}');

        if (strlen($arguments) > 2000) {
            return $this->encode(['erro' => 'Consulta não disponível.']);
        }

        $decoded = json_decode($arguments, true);
        $args = is_array($decoded) ? $decoded : [];
        $eventId = $this->eventId($args['evento_id'] ?? null);

        $result = match ($name) {
            'listar_eventos' => $this->catalog->listEvents(),
            'listar_noticias' => $this->catalog->news(),
            'detalhe_evento' => $eventId === null
                ? ['erro' => 'Consulta não disponível.']
                : $this->catalog->eventDetail($eventId),
            'ingressos_evento' => $eventId === null
                ? ['erro' => 'Consulta não disponível.']
                : $this->catalog->eventTickets($eventId),
            default => ['erro' => 'Consulta não disponível.'],
        };

        return $this->encode($result);
    }

    /** @param  array<string, mixed>  $properties */
    private static function tool(string $name, string $description, array $properties, array $required = []): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => [
                    'type' => 'object',
                    'properties' => $properties === [] ? new \stdClass : $properties,
                    'required' => $required,
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    private function eventId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? '{"erro":"Não foi possível consultar agora."}' : $json;
    }
}
