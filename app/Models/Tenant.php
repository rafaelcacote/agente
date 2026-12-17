<?php

namespace App\Models;

use App\Services\Cors\AllowedOriginRegistry;
use App\Support\AllowedOrigin;
use App\Support\CatalogApis;
use App\Support\CatalogBaseUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'system_prompt',
        'settings',
        'api_key_hash',
        'api_key_prefix',
        'is_active',
    ];

    protected $hidden = [
        'api_key_hash',
    ];

    protected $casts = [
        'settings' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Tenant $tenant) {
            if (empty($tenant->uuid)) {
                $tenant->uuid = (string) Str::uuid();
            }
        });

        static::saved(fn () => app(AllowedOriginRegistry::class)->flush());
        static::deleted(fn () => app(AllowedOriginRegistry::class)->flush());
    }

    /**
     * Domínios autorizados a consumir a API deste tenant (widget cross-origin).
     *
     * @return array<int, string>
     */
    public function getAllowedOrigins(): array
    {
        $origins = $this->settings['allowed_origins'] ?? [];

        if (! is_array($origins)) {
            return [];
        }

        return AllowedOrigin::normalizeList($origins);
    }

    public function hasApiKey(): bool
    {
        return filled($this->api_key_hash);
    }

    public function catalogBaseUrl(): ?string
    {
        $url = $this->settings['catalog_base_url'] ?? null;

        return is_string($url) ? CatalogBaseUrl::normalize($url) : null;
    }

    /**
     * Consultas cadastradas neste tenant. Lista vazia desliga as consultas.
     *
     * @return array<int, array{name: string, description: string, path: string, query: array<int, string>}>
     */
    public function catalogApis(): array
    {
        return CatalogApis::onlyValid($this->settings['catalog_apis'] ?? null);
    }

    public function catalogToken(): ?string
    {
        $token = $this->settings['catalog_token'] ?? null;

        return is_string($token) ? CatalogApis::token($token) : null;
    }

    public function monthlyTokenQuota(): ?int
    {
        $quota = $this->settings['monthly_token_quota'] ?? null;

        if ($quota === null || $quota === '') {
            return null;
        }

        return (int) $quota;
    }

    public function tokensUsedThisMonth(): int
    {
        $start = now()->startOfMonth();
        $end = now()->endOfMonth();

        return (int) Message::query()
            ->whereBetween('created_at', [$start, $end])
            ->whereHas('conversation', function ($query) {
                $query->where('tenant_id', $this->id);
            })
            ->sum('total_tokens');
    }

    public function verifyApiKey(string $plainKey): bool
    {
        if (! $this->hasApiKey()) {
            return false;
        }

        return Hash::check($plainKey, $this->api_key_hash);
    }

    /**
     * Gera e persiste uma nova API Key. Retorna o valor em texto plano (única exibição).
     */
    public function assignApiKey(): string
    {
        $plainKey = 'ag_'.Str::lower(Str::random(40));

        $this->forceFill([
            'api_key_hash' => Hash::make($plainKey),
            'api_key_prefix' => substr($plainKey, 0, 12),
        ])->save();

        return $plainKey;
    }

    public function setApiKeyFromPlain(string $plainKey): void
    {
        $this->forceFill([
            'api_key_hash' => Hash::make($plainKey),
            'api_key_prefix' => substr($plainKey, 0, 12),
        ])->save();
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Converte texto (uma origem por linha) em array normalizado.
     *
     * @return array<int, string>
     */
    public static function parseOriginsFromText(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        return AllowedOrigin::normalizeList(array_map('trim', $lines));
    }

    public function allowedOriginsAsText(): string
    {
        return implode("\n", $this->getAllowedOrigins());
    }

    /**
     * Grava nas settings os campos opcionais do widget. Campo vazio sai das settings,
     * e o atributo correspondente some do snippet.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function applyWidgetSettings(array $settings, array $input): array
    {
        foreach (['widget_accent_color', 'widget_name', 'widget_teaser'] as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            $value = is_string($input[$key]) ? trim($input[$key]) : '';

            if ($value === '') {
                unset($settings[$key]);
            } else {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }

    public function widgetCancelEnabled(): bool
    {
        return (bool) ($this->settings['widget_cancel_enabled'] ?? false);
    }

    public function buildEmbedSnippet(?string $apiKey = null): string
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $settings = is_array($this->settings) ? $this->settings : [];
        $color = $settings['widget_primary_color'] ?? '#206294';
        $greeting = ($settings['widget_greeting'] ?? '') ?: 'Olá! Como posso ajudar?';

        $lines = [
            '<script',
            '  src="'.$baseUrl.'/widget/agente.js"',
            '  data-tenant="'.e($this->slug).'"',
            '  data-position="bottom-right"',
            '  data-primary-color="'.e($color).'"',
        ];

        if (! empty($settings['widget_accent_color'])) {
            $lines[] = '  data-accent-color="'.e($settings['widget_accent_color']).'"';
        }

        $lines[] = '  data-greeting="'.e($greeting).'"';

        if (! empty($settings['widget_name'])) {
            $lines[] = '  data-name="'.e($settings['widget_name']).'"';
        }

        if (! empty($settings['widget_teaser'])) {
            $lines[] = '  data-teaser="'.e($settings['widget_teaser']).'"';
        }

        if ($this->widgetCancelEnabled()) {
            $lines[] = '  data-cancelamento="true"';
            $lines[] = '  data-site-api="/api"';
            $lines[] = '  data-login-url="/entrar"';
        }

        if ($apiKey !== null && $apiKey !== '') {
            $lines[] = '  data-api-key="'.$apiKey.'"';
        } else {
            $lines[] = '  data-api-key="SUA_API_KEY_AQUI"';
        }

        $lines[] = '  async';
        $lines[] = '></script>';

        return implode("\n", $lines);
    }
}
