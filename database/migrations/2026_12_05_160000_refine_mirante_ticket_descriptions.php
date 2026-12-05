<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $this->rewrite(false);
    }

    public function down(): void
    {
        $this->rewrite(true);
    }

    private function rewrite(bool $restore): void
    {
        Tenant::query()->each(function (Tenant $tenant) use ($restore): void {
            $settings = is_array($tenant->settings) ? $tenant->settings : [];
            $url = $settings['catalog_base_url'] ?? null;
            $apis = $settings['catalog_apis'] ?? null;

            if (! is_string($url) || ! $this->isMirante($url) || ! is_array($apis)) {
                return;
            }

            $changed = false;

            foreach ($apis as $index => $api) {
                if (! is_array($api)) {
                    continue;
                }

                $path = (string) ($api['path'] ?? '');
                $next = $restore ? ($this->previous()[$path] ?? null) : ($this->descriptions()[$path] ?? null);

                if ($next === null || ($api['description'] ?? '') === $next) {
                    continue;
                }

                if ($restore && ($api['description'] ?? '') !== ($this->descriptions()[$path] ?? null)) {
                    continue;
                }

                $apis[$index]['description'] = $next;
                $changed = true;
            }

            if (! $changed) {
                return;
            }

            $settings['catalog_apis'] = $apis;
            $tenant->settings = $settings;
            $tenant->save();
        });
    }

    private function isMirante(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['miranteedileusaloz.com.br', 'www.miranteedileusaloz.com.br'], true);
    }

    /** @return array<string, string> */
    private function descriptions(): array
    {
        return [
            '/api/events' => 'Lista os eventos com data e local. hora_inicio e hora_fim não são os turnos com vaga. A grade fica no campo horarios: disponível, esgotado ou não liberado.',
            '/api/events/{id}/tickets' => 'Turnos e vagas de um evento. Com mensagem e sem ingressos: esgotado. Sem mensagem e sem ingressos: não liberado. Quantidade maior que zero: disponível. Valor 0 é gratuito; não fale de preço. Turno já encerrado não entra na lista.',
        ];
    }

    /** @return array<string, string> */
    private function previous(): array
    {
        return [
            '/api/events' => 'Lista os eventos em destaque, com data, horário, local, capacidade e preços. Capacidade e ocupação vêm em estatisticas.',
            '/api/events/{id}/tickets' => 'Horários, tipos de ingresso, valor e estoque de um evento. Horário esgotado: mensagem preenchida e sem ingressos. Valor 0 é gratuito.',
        ];
    }
};
