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
                $fail('Informe a origem do site, sem caminho. Use https, ou http só em localhost e 127.0.0.1.');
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

        if ($path !== '' && $path !== '/') {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }
}
