<?php

namespace App\Services\Catalog;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SiteCatalog
{
    private ?array $events = null;

    private bool $eventsLoaded = false;

    public function __construct(private string $baseUrl) {}

    public function listEvents(): array
    {
        $events = $this->events();

        if ($events === null) {
            return ['erro' => 'Não foi possível consultar os eventos agora.'];
        }

        return ['eventos' => $events];
    }

    public function eventDetail(int $id): array
    {
        if (! $this->eventIsListed($id)) {
            return $this->missingEvent();
        }

        $payload = $this->get($this->baseUrl.'/api/events/'.$id);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : null;

        if ($payload === null || $data === null || array_is_list($data)) {
            return ['erro' => 'Não foi possível consultar o evento agora.'];
        }

        return [
            'evento' => [
                'id' => $id,
                'nome' => $this->text($data['nome'] ?? null),
                'descricao' => $this->text($data['descricao'] ?? null),
                'data_inicio' => $this->text($data['data_inicio'] ?? null),
                'data_fim' => $this->text($data['data_fim'] ?? null),
                'hora_inicio' => $this->text($data['hora_inicio'] ?? null),
                'hora_fim' => $this->text($data['hora_fim'] ?? null),
                'local' => $this->text($data['local'] ?? null),
                'endereco' => $this->text($data['endereco'] ?? null),
                'cidade' => $this->text($data['cidade'] ?? null),
                'uf' => $this->text($data['uf'] ?? null),
                'genero' => $this->text($data['genero'] ?? null),
                'limite_cpf' => $this->number($data['limite_cpf'] ?? null),
                'link_google_maps' => $this->text($data['link_google_maps'] ?? null),
            ],
        ];
    }

    public function eventTickets(int $id): array
    {
        if (! $this->eventIsListed($id)) {
            return $this->missingEvent();
        }

        $payload = $this->get($this->baseUrl.'/api/events/'.$id.'/tickets');
        $rows = is_array($payload['data'] ?? null) ? $payload['data'] : null;

        if ($payload === null || $rows === null || ! array_is_list($rows)) {
            return ['erro' => 'Não foi possível consultar os horários agora.'];
        }

        $horarios = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $horarios[] = $this->horario($row);
            }
        }

        return ['horarios' => $horarios];
    }

    public function news(): array
    {
        $payload = $this->get($this->baseUrl.'/api/boavista/noticias');
        $rows = is_array($payload['data'] ?? null) ? $payload['data'] : null;

        if ($payload === null || $rows === null || ! array_is_list($rows)) {
            return ['erro' => 'Não foi possível consultar as notícias agora.'];
        }

        $items = [];

        foreach (array_slice($rows, 0, 10) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $categoria = $row['categoria']['nome'] ?? null;

            $items[] = [
                'titulo' => $this->text($row['titulo'] ?? null),
                'resumo' => $this->text($row['resumo'] ?? null),
                'data_publicacao' => $this->text($row['data_publicacao'] ?? null),
                'categoria' => $this->text($categoria),
                'url' => $this->text($row['url'] ?? null),
            ];
        }

        return ['noticias' => $items];
    }

    private function eventIsListed(int $id): bool
    {
        $events = $this->events();

        if ($events === null) {
            return false;
        }

        foreach ($events as $event) {
            if (($event['id'] ?? null) === $id) {
                return true;
            }
        }

        return false;
    }

    private function missingEvent(): array
    {
        if ($this->events === null) {
            return ['erro' => 'Não foi possível consultar os eventos agora.'];
        }

        return ['erro' => 'Esse evento não está na lista atual.'];
    }

    /** @return array<int, array<string, mixed>>|null */
    private function events(): ?array
    {
        if ($this->eventsLoaded) {
            return $this->events;
        }

        $cacheKey = 'catalog-events:'.sha1($this->baseUrl);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $this->events = $cached;
            $this->eventsLoaded = true;

            return $this->events;
        }

        $payload = $this->get($this->baseUrl.'/api/events');
        $rows = is_array($payload['data'] ?? null) ? $payload['data'] : null;

        if ($payload === null || $rows === null || ! array_is_list($rows)) {
            $this->eventsLoaded = true;
            $this->events = null;

            return null;
        }

        $events = [];

        foreach (array_slice($rows, 0, 50) as $row) {
            if (! is_array($row) || ! $this->isId($row['id'] ?? null)) {
                continue;
            }

            $stats = is_array($row['estatisticas'] ?? null) ? $row['estatisticas'] : [];

            $events[] = [
                'id' => (int) $row['id'],
                'nome' => $this->text($row['nome'] ?? null),
                'data_inicio' => $this->text($row['data_inicio'] ?? null),
                'data_fim' => $this->text($row['data_fim'] ?? null),
                'dia_semana' => $this->text($row['dia_semana'] ?? null),
                'hora_inicio' => $this->text($row['hora_inicio'] ?? null),
                'hora_fim' => $this->text($row['hora_fim'] ?? null),
                'local' => $this->text($row['local'] ?? null),
                'genero' => $this->text($row['genero'] ?? null),
                'ativo' => (int) ($row['ativo'] ?? 0),
                'limite_cpf' => $this->number($row['limite_cpf'] ?? null),
                'estatisticas' => [
                    'capacidade_total' => $this->number($stats['capacidade_total'] ?? null),
                    'vendidos_total' => $this->number($stats['vendidos_total'] ?? null),
                    'ocupacao_percentual' => $this->number($stats['ocupacao_percentual'] ?? null),
                    'valor_min' => $this->number($stats['valor_min'] ?? null),
                    'valor_max' => $this->number($stats['valor_max'] ?? null),
                ],
            ];
        }

        Cache::put($cacheKey, $events, 60);
        $this->events = $events;
        $this->eventsLoaded = true;

        return $this->events;
    }

    /** @param  array<string, mixed>  $row */
    private function horario(array $row): array
    {
        $ingressos = is_array($row['ingressos'] ?? null) ? $row['ingressos'] : [];
        $mensagem = $this->text($row['mensagem'] ?? null);
        $items = [];

        foreach ($ingressos as $ingresso) {
            if (! is_array($ingresso)) {
                continue;
            }

            $lotes = [];

            foreach (is_array($ingresso['lotes'] ?? null) ? $ingresso['lotes'] : [] as $lote) {
                if (! is_array($lote)) {
                    continue;
                }

                $lotes[] = [
                    'nome' => $this->text($lote['nome'] ?? null),
                    'valor_total' => $this->number($lote['valor_total'] ?? null),
                    'quantidade' => $this->number($lote['quantidade'] ?? null),
                ];
            }

            $items[] = [
                'nome' => $this->text($ingresso['nome'] ?? null),
                'lotes' => $lotes,
            ];
        }

        return [
            'nome' => $this->text($row['nome'] ?? null),
            'mensagem' => $mensagem !== '' && $items === [] ? $mensagem : '',
            'esgotado' => $mensagem !== '' && $items === [],
            'ingressos' => $items,
        ];
    }

    private function get(string $url): ?array
    {
        try {
            $response = Http::acceptJson()
                ->timeout(20)
                ->withOptions(['allow_redirects' => false])
                ->get($url);
        } catch (ConnectionException) {
            return null;
        }

        if (! $response->successful() || strlen($response->body()) > 500000) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data) || (array_key_exists('success', $data) && $data['success'] !== true)) {
            return null;
        }

        return $data;
    }

    private function isId(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function number(mixed $value): int|float|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return null;
    }
}
