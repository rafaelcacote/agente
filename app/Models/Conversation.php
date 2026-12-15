<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Conversation extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'uuid',
        'source',
        'status',
        'ip_address',
        'user_agent',
        'metadata',
        'model',
        'system_prompt',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    protected static function boot(): void
    {
        parent::boot();

        // Gera UUID automaticamente ao criar nova conversa
        static::creating(function (Conversation $conversation) {
            if (empty($conversation->uuid)) {
                $conversation->uuid = (string) Str::uuid();
            }
        });
    }

    // -------------------------------------------------------------------------
    // Relacionamentos
    // -------------------------------------------------------------------------

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function messages(): HasMany
    {
        // Usa ID para garantir ordenação estável mesmo com timestamps iguais.
        return $this->hasMany(Message::class)->orderBy('id');
    }

    // -------------------------------------------------------------------------
    // Scopes
    // -------------------------------------------------------------------------

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Retorna as últimas N mensagens para compor o contexto enviado à OpenAI.
     * Exclui mensagens do tipo 'system' pois o system prompt é enviado separadamente.
     *
     * Usa query direta (sem o relacionamento messages()) para evitar conflito
     * entre orderBy('id') do relacionamento e orderByDesc necessário aqui.
     */
    public function getContextMessages(int $limit): Collection
    {
        return Message::query()
            ->where('conversation_id', $this->id)
            ->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function close(): void
    {
        $this->update(['status' => 'closed']);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
