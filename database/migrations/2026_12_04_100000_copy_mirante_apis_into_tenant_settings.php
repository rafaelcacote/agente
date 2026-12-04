<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Tenant::query()->each(function (Tenant $tenant): void {
            $settings = is_array($tenant->settings) ? $tenant->settings : [];
            $url = $settings['catalog_base_url'] ?? null;

            if (! is_string($url) || ! $this->isMirante($url) || ! empty($settings['catalog_apis'])) {
                return;
            }

            $settings['catalog_apis'] = $this->apis();
            $tenant->settings = $settings;
            $tenant->save();
        });
    }

    public function down(): void
    {
        Tenant::query()->each(function (Tenant $tenant): void {
            $settings = is_array($tenant->settings) ? $tenant->settings : [];

            if (($settings['catalog_apis'] ?? null) !== $this->apis()) {
                return;
            }

            unset($settings['catalog_apis']);
            $tenant->settings = $settings;
            $tenant->save();
        });
    }

    private function isMirante(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['miranteedileusaloz.com.br', 'www.miranteedileusaloz.com.br'], true);
    }

    /** @return array<int, array{name: string, description: string, path: string, query: array<int, string>}> */
    private function apis(): array
    {
        return [
            [
                'name' => 'listar_eventos',
                'description' => 'Lista os eventos em destaque, com data, horário, local, capacidade e preços. Capacidade e ocupação vêm em estatisticas.',
                'path' => '/api/events',
                'query' => [],
            ],
            [
                'name' => 'detalhe_evento',
                'description' => 'Endereço, cidade e mapa de um evento. Use o id retornado por listar_eventos.',
                'path' => '/api/events/{id}',
                'query' => [],
            ],
            [
                'name' => 'ingressos_evento',
                'description' => 'Horários, tipos de ingresso, valor e estoque de um evento. Horário esgotado: mensagem preenchida e sem ingressos. Valor 0 é gratuito.',
                'path' => '/api/events/{id}/tickets',
                'query' => [],
            ],
            [
                'name' => 'listar_noticias',
                'description' => 'Notícias da home: título, resumo, data, categoria e URL. Não informe e-mail de autor.',
                'path' => '/api/boavista/noticias',
                'query' => [],
            ],
        ];
    }
};
