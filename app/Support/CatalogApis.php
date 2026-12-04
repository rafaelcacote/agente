<?php

namespace App\Support;

class CatalogApis
{
    /**
     * @return array{apis: array<int, array{name: string, description: string, path: string, query: array<int, string>}>, errors: array<string, string>}
     */
    public static function inspect(mixed $rows, mixed $baseUrl): array
    {
        $errors = [];
        $apis = [];
        $names = [];

        if ($rows === null || $rows === '') {
            $rows = [];
        }

        if (! is_array($rows)) {
            return [
                'apis' => [],
                'errors' => ['catalog_apis' => 'A lista de APIs é inválida.'],
            ];
        }

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                $errors['catalog_apis.'.$index] = 'API inválida.';

                continue;
            }

            $parsed = self::parseRow($row);

            if ($parsed['empty']) {
                continue;
            }

            foreach ($parsed['errors'] as $field => $message) {
                $errors['catalog_apis.'.$index.'.'.$field] = $message;
            }

            if ($parsed['api'] === null) {
                continue;
            }

            $name = $parsed['api']['name'];

            if (isset($names[$name])) {
                $errors['catalog_apis.'.$index.'.name'] = 'Este nome já está em outra API deste tenant.';

                continue;
            }

            $names[$name] = true;
            $apis[] = $parsed['api'];
        }

        $rawBase = is_string($baseUrl) ? trim($baseUrl) : '';

        if ($apis !== [] && $rawBase === '') {
            $errors['catalog_base_url'] = 'Informe a URL do site para estas APIs.';
        }

        if ($errors !== []) {
            $apis = [];
        }

        return ['apis' => $apis, 'errors' => $errors];
    }

    /**
     * @return array<int, array{name: string, description: string, path: string, query: array<int, string>}>
     */
    public static function onlyValid(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $apis = [];
        $names = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $parsed = self::parseRow($row);

            if ($parsed['empty'] || $parsed['api'] === null || $parsed['errors'] !== []) {
                continue;
            }

            $name = $parsed['api']['name'];

            if (isset($names[$name])) {
                continue;
            }

            $names[$name] = true;
            $apis[] = $parsed['api'];
        }

        return $apis;
    }

    public static function token(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || preg_match('/^[\x21-\x7E]{1,500}$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{empty: bool, api: ?array{name: string, description: string, path: string, query: array<int, string>}, errors: array<string, string>}
     */
    private static function parseRow(array $row): array
    {
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        $description = trim((string) ($row['description'] ?? ''));
        $path = trim((string) ($row['path'] ?? ''));
        $queryRaw = $row['query'] ?? '';
        $queryText = is_array($queryRaw) ? implode(',', $queryRaw) : trim((string) $queryRaw);

        if ($name === '' && $description === '' && $path === '' && $queryText === '') {
            return ['empty' => true, 'api' => null, 'errors' => []];
        }

        $errors = [];

        if (preg_match('/^[a-z][a-z0-9_]{1,63}$/', $name) !== 1) {
            $errors['name'] = 'O nome precisa ser minúsculo, com letras, números e _, por exemplo listar_agenda.';
        }

        if ($description === '' || mb_strlen($description) > 300) {
            $errors['description'] = 'Descreva o que esta API devolve, em até 300 caracteres.';
        }

        if (! self::pathIsSafe($path)) {
            $errors['path'] = 'Use um caminho que comece com /, como /api/agent/agenda/{id}.';
        }

        $query = self::queryNames($queryRaw);

        if ($query === null) {
            $errors['query'] = 'Filtro inválido. Use nomes como status ou data_inicio, separados por vírgula.';
            $query = [];
        }

        if ($errors === [] && $query !== []) {
            foreach ($query as $filter) {
                if (in_array($filter, self::placeholders($path), true)) {
                    $errors['query'] = 'O filtro não pode repetir um parâmetro do caminho.';

                    break;
                }
            }
        }

        if ($errors !== []) {
            return ['empty' => false, 'api' => null, 'errors' => $errors];
        }

        return [
            'empty' => false,
            'api' => [
                'name' => $name,
                'description' => $description,
                'path' => $path,
                'query' => $query ?? [],
            ],
            'errors' => [],
        ];
    }

    private static function pathIsSafe(string $path): bool
    {
        if (strlen($path) > 200 || ! str_starts_with($path, '/') || $path === '/') {
            return false;
        }

        if (str_contains($path, '..') || str_contains($path, '//') || str_contains($path, '\\') || str_contains($path, '?') || str_contains($path, '#')) {
            return false;
        }

        if (preg_match('/^\/(?:[A-Za-z0-9._-]+|\{[a-z][a-z0-9_]*\})(?:\/(?:[A-Za-z0-9._-]+|\{[a-z][a-z0-9_]*\}))*$/', $path) !== 1) {
            return false;
        }

        return count(self::placeholders($path)) <= 4;
    }

    /**
     * @return array<int, string>
     */
    private static function placeholders(string $path): array
    {
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $path, $matches);

        return $matches[1];
    }

    /**
     * @return array<int, string>|null
     */
    private static function queryNames(mixed $query): ?array
    {
        if (is_array($query)) {
            $parts = $query;
        } else {
            $text = trim((string) $query);

            if ($text === '') {
                return [];
            }

            $parts = preg_split('/[\s,;]+/', $text) ?: [];
        }

        $names = [];

        foreach ($parts as $part) {
            $name = strtolower(trim((string) $part));

            if ($name === '') {
                continue;
            }

            if (preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name) !== 1) {
                return null;
            }

            $names[$name] = $name;
        }

        if (count($names) > 12) {
            return null;
        }

        return array_values($names);
    }
}
