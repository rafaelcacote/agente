<?php

namespace App\Support;

use Closure;

class CatalogBaseUrl
{
    /**
     * @return array<int, string|Closure>
     */
    public static function rule(): array
    {
        return ['nullable', 'string', 'max:200', function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || trim((string) $value) === '') {
                return;
            }

            if (self::normalize((string) $value) === null) {
                $fail('Informe a URL do site com https. Pode incluir a pasta, como https://amsilotti.com/amsilotti. Sem parâmetros na URL. http só em localhost e 127.0.0.1.');
            }
        }];
    }

    public static function normalize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $parts = parse_url(trim($value));

        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $loopback = in_array($host, ['localhost', '127.0.0.1'], true);

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        if ($scheme === 'http' && ! $loopback) {
            return null;
        }

        $prefix = self::pathPrefix($path);

        if ($prefix === null) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port.$prefix;
    }

    private static function pathPrefix(string $path): ?string
    {
        if ($path === '' || $path === '/') {
            return '';
        }

        $trimmed = rtrim($path, '/');

        if (! str_starts_with($trimmed, '/') || str_contains($trimmed, '//')) {
            return null;
        }

        foreach (explode('/', substr($trimmed, 1)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }

            if (preg_match('/^[A-Za-z0-9._~-]+$/', $segment) !== 1) {
                return null;
            }
        }

        return $trimmed;
    }
}
