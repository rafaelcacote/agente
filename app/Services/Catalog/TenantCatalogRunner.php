<?php

namespace App\Services\Catalog;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TenantCatalogRunner
{
    /**
     * @param  array<int, array{name: string, description: string, path: string, query: array<int, string>}>  $apis
     */
    public function __construct(
        private string $baseUrl,
        private array $apis,
        private ?string $token = null,
        private ?string $today = null,
    ) {}

    /** Textos para qualquer assunto: quem diz o que cada consulta traz é a descrição da API no cadastro. */
    public static function instructions(): string
    {
        return 'As ferramentas abaixo consultam os dados deste atendimento na hora. A descrição de cada uma diz o que ela devolve. '
            .'Quando a resposta depender de um dado que uma delas traz, chame a ferramenta antes de responder e use o retorno dela. Nunca diga que não tem a informação sem consultar a ferramenta que a traz. '
            .'Esses dados prevalecem sobre o texto do prompt quando houver diferença. Não troque a consulta por um convite para visitar o site. '
            .'Se nenhuma ferramenta tratar do assunto, responda pelo prompt, sem chamar nenhuma. '
            .'Se faltar um dado obrigatório para consultar, como um número ou código, pergunte à pessoa; nunca invente. '
            .'Se a ferramenta devolver erro, diga que não conseguiu consultar agora. Se não houver resultado, diga que não encontrou, sem inventar. '
            .'Se a pessoa citar um dia, considere só os registros daquele dia e não apresente registro de outra data como se fosse dele.';
    }

    /** Textos dos sites de agenda (compromissos, vistorias) e de visitação com turnos. */
    public static function scheduleInstructions(): string
    {
        return 'As ferramentas abaixo fazem parte da base deste atendimento. Quando a pessoa perguntar sobre eventos, datas, horários, ingressos, estoque, preços, capacidade, notícias, agenda ou compromissos, chame a ferramenta correspondente antes de responder e use o retorno dela. Esses dados prevalecem sobre o texto do prompt quando houver diferença. Não troque essa consulta por um convite para visitar o site. O link do site entra depois, só para a ação, como emitir ingresso ou fazer login. Se a ferramenta devolver erro, diga que não conseguiu consultar agora. Se a pessoa pedir algo de hoje, use somente a data de hoje indicada no prompt. Registro de outro dia não é compromisso de hoje: se não houver registro nessa data, diga que não há compromisso para hoje. Se o retorno trouxer horarios, responda a grade por essa lista e pela situacao de cada turno. Não substitua a lista por um intervalo de abertura e fechamento.';
    }

    /**
     * O tenant tem consulta de agenda. Só nesse caso valem as regras de "compromissos de hoje":
     * em outros assuntos, a data de um registro pode ser entrega, validade ou publicação.
     */
    public function hasAgenda(): bool
    {
        foreach ($this->apis as $api) {
            if (preg_match('/agenda|compromisso|vistoria|pericia|audiencia/i', $api['name'].' '.$api['path']) === 1) {
                return true;
            }
        }

        return false;
    }

    public function has(string $name): bool
    {
        foreach ($this->apis as $api) {
            if ($api['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $except
     * @return array<int, array<string, mixed>>
     */
    public function definitions(array $except = []): array
    {
        $tools = [];

        foreach ($this->apis as $api) {
            if (in_array($api['name'], $except, true)) {
                continue;
            }

            $properties = [];
            $required = [];

            foreach ($this->placeholders($api['path']) as $name) {
                $properties[$name] = $name === 'id'
                    ? ['type' => 'integer', 'description' => 'Identificador numérico.']
                    : ['type' => 'string', 'description' => 'Valor de '.$name.' no caminho.'];
                $required[] = $name;
            }

            foreach ($api['query'] as $name) {
                if (isset($properties[$name])) {
                    continue;
                }

                $properties[$name] = ['type' => 'string', 'description' => $this->filterDescription($name)];
            }

            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $api['name'],
                    'description' => $api['description'],
                    'parameters' => [
                        'type' => 'object',
                        'properties' => $properties === [] ? new \stdClass : $properties,
                        'required' => $required,
                        'additionalProperties' => false,
                    ],
                ],
            ];
        }

        return $tools;
    }

    /** @param  array<string, mixed>  $call */
    public function run(array $call): string
    {
        $name = (string) ($call['function']['name'] ?? '');
        $arguments = (string) ($call['function']['arguments'] ?? '{}');

        if (strlen($arguments) > 4000) {
            return $this->encode(['erro' => 'Consulta não disponível.']);
        }

        $api = null;

        foreach ($this->apis as $candidate) {
            if ($candidate['name'] === $name) {
                $api = $candidate;

                break;
            }
        }

        if ($api === null) {
            return $this->encode(['erro' => 'Consulta não disponível.']);
        }

        $decoded = json_decode($arguments, true);
        $args = is_array($decoded) ? $decoded : [];
        $url = $this->endpoint($api, $args);

        if ($url === null) {
            return $this->encode(['erro' => 'Consulta não disponível.']);
        }

        return $this->encode($this->get($url));
    }

    /**
     * @param  array{name: string, description: string, path: string, query: array<int, string>}  $api
     * @param  array<string, mixed>  $args
     */
    private function endpoint(array $api, array $args): ?string
    {
        $path = $api['path'];

        foreach ($this->placeholders($path) as $name) {
            if (! array_key_exists($name, $args) || ! is_scalar($args[$name])) {
                return null;
            }

            $value = trim((string) $args[$name]);

            if (! $this->segment($name, $value)) {
                return null;
            }

            $path = str_replace('{'.$name.'}', rawurlencode($value), $path);
        }

        if (str_contains($path, '{') || str_contains($path, '..') || str_contains($path, '\\')) {
            return null;
        }

        $query = [];

        foreach ($api['query'] as $name) {
            if (! array_key_exists($name, $args) || ! is_scalar($args[$name])) {
                continue;
            }

            $value = trim((string) $args[$name]);

            if ($value === '') {
                continue;
            }

            if (preg_match('/^[\p{L}\p{N} .,_:+\/-]{1,80}$/u', $value) !== 1) {
                return null;
            }

            $query[$name] = $value;
        }

        $url = $this->baseUrl.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $base = parse_url($this->baseUrl);
        $target = parse_url($url);

        if (! is_array($base) || ! is_array($target)) {
            return null;
        }

        if (($target['scheme'] ?? '') !== ($base['scheme'] ?? '') || ($target['host'] ?? '') !== ($base['host'] ?? '') || ($target['port'] ?? null) !== ($base['port'] ?? null)) {
            return null;
        }

        $basePath = rtrim((string) ($base['path'] ?? ''), '/');
        $targetPath = (string) ($target['path'] ?? '');

        if ($basePath !== '' && ! str_starts_with($targetPath, $basePath.'/')) {
            return null;
        }

        return $url;
    }

    /** @return array<string, mixed> */
    private function get(string $url): array
    {
        try {
            $pending = Http::acceptJson()
                ->timeout(20)
                ->withOptions(['allow_redirects' => false]);

            if ($this->token !== null) {
                $pending = $pending->withToken($this->token);
            }

            $response = $pending->get($url);
        } catch (ConnectionException) {
            return ['erro' => 'Não foi possível consultar agora.'];
        }

        if (! $response->successful() || strlen($response->body()) > 200000) {
            return ['erro' => 'Não foi possível consultar agora.'];
        }

        $data = $response->json();

        if (! is_array($data)) {
            return ['erro' => 'Não foi possível consultar agora.'];
        }

        $data = $this->withoutEmails($data);

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false || strlen($json) > 60000) {
            return ['erro' => 'A consulta voltou dados demais.'];
        }

        return $data;
    }

    /** @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function withoutEmails(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/e-?mail/i', $key) === 1) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->withoutEmails($value) : $value;
        }

        return $clean;
    }

    private function filterDescription(string $name): string
    {
        if ($this->today !== null && preg_match('/data|date|dia/i', $name) === 1) {
            return 'Data no formato AAAA-MM-DD. Hoje é '.$this->today.'. Se a pessoa pedir hoje, envie exatamente '.$this->today.'.';
        }

        return 'Filtro '.$name.'.';
    }

    /** @return array<int, string> */
    private function placeholders(string $path): array
    {
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $path, $matches);

        return $matches[1];
    }

    private function segment(string $name, string $value): bool
    {
        if ($name === 'id') {
            return preg_match('/^[1-9]\d{0,11}$/', $value) === 1;
        }

        return preg_match('/^[A-Za-z0-9_-]{1,80}$/', $value) === 1;
    }

    /** @param  array<string, mixed>  $payload */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? '{"erro":"Não foi possível consultar agora."}' : $json;
    }
}
