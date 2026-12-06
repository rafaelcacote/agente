<?php

namespace App\Services\Chat;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Catalog\SameDayRecords;
use App\Services\Catalog\TenantCatalogRunner;
use App\Services\Catalog\VisitSlots;
use App\Services\OpenAI\OpenAIService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Orquestra o fluxo completo de uma interação de chat:
 *   1. Localiza ou cria a conversa
 *   2. Persiste a mensagem do usuário
 *   3. Monta o contexto e chama a OpenAI via OpenAIService
 *   4. Persiste a resposta do assistente
 *   5. Retorna os dados formatados para o Controller
 *
 * Este serviço é o único ponto de contato entre Controller e OpenAIService.
 *
 * EXTENSÃO FUTURA — Jobs assíncronos:
 *   Mover a chamada à OpenAI para um Job (ProcessChatMessage) usando queue,
 *   retornando um job_id ao frontend que faz polling ou usa WebSocket.
 */
class ChatService
{
    private int $contextLimit;

    public function __construct(private OpenAIService $openAI)
    {
        $this->contextLimit = config('openai.context_messages_limit', 20);
    }

    /**
     * Processa o envio de uma mensagem e retorna a resposta do assistente.
     *
     * @param  string  $userMessage  Texto enviado pelo usuário
     * @param  string|null  $conversationUuid  UUID de conversa existente ou null para nova
     * @param  string  $source  Canal de origem (web, api, whatsapp...)
     * @param  array  $metadata  Dados adicionais (nome, email, página...)
     * @param  string  $ipAddress  IP do cliente
     * @param  string|null  $userAgent  User-agent do cliente
     * @param  string|null  $tenantSlug  Slug da empresa (omitir na continuação da mesma conversa)
     * @return array{conversation_uuid: string, tenant_slug: string|null, message: array, reply: array}
     *
     * @throws RuntimeException
     */
    public function sendMessage(
        string $userMessage,
        ?string $conversationUuid,
        string $source = 'web',
        array $metadata = [],
        string $ipAddress = '',
        ?string $userAgent = null,
        ?string $tenantSlug = null,
    ): array {
        return DB::transaction(function () use (
            $userMessage, $conversationUuid, $source, $metadata, $ipAddress, $userAgent, $tenantSlug
        ) {
            $conversation = $this->resolveConversation(
                $conversationUuid, $tenantSlug, $source, $metadata, $ipAddress, $userAgent
            );

            $conversation->loadMissing('tenant');

            $this->ensureMonthlyQuota($conversation->tenant);

            $userMsg = $this->persistUserMessage($conversation, $userMessage);

            $contextMessages = $conversation->getContextMessages($this->contextLimit);
            $openAIMessages = $contextMessages->map->toOpenAIFormat()->values()->all();

            Log::info('[Chat] Enviando para OpenAI', [
                'conversation_uuid' => $conversation->uuid,
                'context_count' => count($openAIMessages),
            ]);

            try {
                $aiResponse = $this->completeWithTools($conversation, $openAIMessages);
            } catch (Throwable $e) {
                Log::error('[Chat] Falha ao chamar OpenAI', [
                    'conversation_uuid' => $conversation->uuid,
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }

            $assistantMsg = $this->persistAssistantMessage($conversation, $aiResponse);

            return [
                'conversation_uuid' => $conversation->uuid,
                'tenant_slug' => $conversation->tenant?->slug,
                'message' => [
                    'id' => $userMsg->id,
                    'role' => $userMsg->role,
                    'content' => $userMsg->content,
                    'created_at' => $userMsg->created_at->toIso8601String(),
                ],
                'reply' => [
                    'id' => $assistantMsg->id,
                    'role' => $assistantMsg->role,
                    'content' => $assistantMsg->content,
                    'model' => $assistantMsg->model,
                    'tokens' => [
                        'prompt' => $assistantMsg->prompt_tokens,
                        'completion' => $assistantMsg->completion_tokens,
                        'total' => $assistantMsg->total_tokens,
                    ],
                    'created_at' => $assistantMsg->created_at->toIso8601String(),
                ],
            ];
        });
    }

    // -------------------------------------------------------------------------
    // Métodos privados
    // -------------------------------------------------------------------------

    private function resolveConversation(
        ?string $uuid,
        ?string $requestedTenantSlug,
        string $source,
        array $metadata,
        string $ipAddress,
        ?string $userAgent,
    ): Conversation {
        if ($uuid) {
            $conversation = Conversation::query()
                ->where('uuid', $uuid)
                ->active()
                ->lockForUpdate()
                ->with('tenant')
                ->firstOrFail();

            if ($requestedTenantSlug !== null && $requestedTenantSlug !== '') {
                $conversation->loadMissing('tenant');
                if ($conversation->tenant && $conversation->tenant->slug !== $requestedTenantSlug) {
                    throw new RuntimeException('Esta conversa não pertence ao tenant indicado.');
                }
            }

            Log::info('[Chat] Conversa existente localizada', [
                'uuid' => $conversation->uuid,
                'tenant_id' => $conversation->tenant_id,
            ]);

            return $conversation;
        }

        $tenant = $this->resolveTenant($requestedTenantSlug);

        $systemPrompt = $tenant->system_prompt ?: config('openai.system_prompt');

        $conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'source' => $source,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'metadata' => $metadata ?: null,
            'model' => config('openai.model'),
            'system_prompt' => $systemPrompt,
        ]);

        Log::info('[Chat] Nova conversa criada', [
            'uuid' => $conversation->uuid,
            'tenant_id' => $tenant->id,
            'tenant_slug' => $tenant->slug,
        ]);

        return $conversation;
    }

    private function resolveTenant(?string $slug): Tenant
    {
        $slug = ($slug !== null && $slug !== '')
            ? $slug
            : (string) config('openai.default_tenant_slug', 'default');

        $tenant = Tenant::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (! $tenant) {
            throw new RuntimeException('Tenant não encontrado ou inativo.');
        }

        return $tenant;
    }

    private function ensureMonthlyQuota(?Tenant $tenant): void
    {
        if ($tenant === null) {
            return;
        }

        $quota = $tenant->monthlyTokenQuota();

        if ($quota === null) {
            return;
        }

        if ($tenant->tokensUsedThisMonth() >= $quota) {
            throw new RuntimeException('A cota mensal de tokens deste agente foi atingida.');
        }
    }

    private function completeWithTools(Conversation $conversation, array $messages): array
    {
        $tenant = $conversation->tenant;
        $baseUrl = $tenant?->catalogBaseUrl();
        $apis = $tenant?->catalogApis() ?? [];
        $tools = [];
        $instructions = '';
        $runner = null;
        $today = SameDayRecords::today();
        $records = new SameDayRecords;
        $askedToday = $this->asksForToday($messages);
        $sawToday = false;
        $sawOtherDay = false;
        $sawEmpty = false;

        if ($baseUrl !== null && $apis !== []) {
            $runner = new TenantCatalogRunner($baseUrl, $apis, $tenant?->catalogToken(), $today);
            $tools = $runner->definitions();
            $instructions = TenantCatalogRunner::instructions();
        }

        $systemPrompt = trim((string) $conversation->system_prompt."\n\n".$this->todayClause($today));

        if ($tools !== []) {
            $systemPrompt = trim($systemPrompt."\n\n".$instructions);
        }
        $promptTokens = 0;
        $completionTokens = 0;
        $totalTokens = 0;
        $response = null;

        for ($round = 0; $round < 4; $round++) {
            $choice = $tools !== [] ? $this->toolChoice($runner, $messages, $round) : null;
            $response = $this->openAI->chat($messages, $systemPrompt, $round < 3 ? $tools : [], $choice);
            $promptTokens += $response['prompt_tokens'];
            $completionTokens += $response['completion_tokens'];
            $totalTokens += $response['total_tokens'];

            if ($response['tool_calls'] === [] || $baseUrl === null || $round === 3) {
                break;
            }

            $messages[] = $response['assistant_message'];

            foreach ($response['tool_calls'] as $call) {
                if (! is_array($call)) {
                    continue;
                }

                $content = $runner !== null ? $runner->run($call) : '{"erro":"Consulta não disponível."}';

                if ($askedToday && $records->hasDates($content)) {
                    if ($records->containsDay($content, $today)) {
                        $sawToday = true;
                    } else {
                        $sawOtherDay = true;
                    }

                    $content = $records->restrict($content, $today);
                } elseif ($askedToday && $records->isEmptySchedule($content)) {
                    $sawEmpty = true;
                }

                $content = $this->withVisitSlots(
                    $runner,
                    (string) ($call['function']['name'] ?? ''),
                    $content,
                    $askedToday,
                    $today,
                );

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($call['id'] ?? ''),
                    'content' => $content,
                ];
            }
        }

        $response['content'] = $response['content'] ?: 'Não consegui consultar os dados do site agora.';

        $eventCatalog = $runner !== null && $runner->has('listar_eventos') && $this->asksForEventCatalog($messages);
        $grade = $eventCatalog ? $this->visitGrade($messages, $today, $baseUrl) : null;

        if (is_string($grade)) {
            $response['content'] = $grade;
        } elseif ($askedToday && ! $sawToday && ($sawOtherDay || $sawEmpty) && ! $this->asksAboutSomethingElse($this->lastUserText($messages))) {
            $response['content'] = $eventCatalog
                ? 'Não há visitação com horários para hoje, '.SameDayRecords::label($today).'.'
                : 'Não há compromissos para hoje, '.SameDayRecords::label($today).'.';
        }
        $response['prompt_tokens'] = $promptTokens;
        $response['completion_tokens'] = $completionTokens;
        $response['total_tokens'] = $totalTokens;

        return $response;
    }

    private function todayClause(string $today): string
    {
        $label = SameDayRecords::label($today);
        $clock = now()->timezone((string) config('openai.timezone', 'America/Manaus'))->format('H:i');

        return "A data de hoje é {$label} ({$today}). Agora são {$clock}. Use esta data quando a pessoa disser hoje. "
            ."Se ela pedir compromissos, agenda ou vistorias de hoje, chame a ferramenta e considere somente registros de {$today}. "
            .'Se a consulta não trouxer registro nessa data, diga que não há compromisso para hoje. '
            .'Não apresente registro de outra data como se fosse hoje. '
            .'Se uma resposta anterior fez isso, descarte essa lista e use somente a consulta atual. '
            ."Se a ferramenta tiver filtro de data, envie {$today}. "
            .'Se o retorno tiver horarios, essa lista é a única grade de turnos que pode ser citada. '
            .'Não use hora_inicio, hora_fim, capacidade nem vendidos no lugar dela. '
            .'Não cite turno ausente de horarios, inclusive os que já encerraram. '
            .'disponivel e em_andamento ainda têm vaga; esgotado não tem; nao_liberado ainda não abriu. '
            .'Se não houver turno com vaga, diga isso e, se a lista trouxer, quais estão esgotados ou não liberados.';
    }

    private function withVisitSlots(
        ?TenantCatalogRunner $runner,
        string $tool,
        string $content,
        bool $askedToday,
        string $today,
    ): string {
        if ($runner === null || ! $runner->has('ingressos_evento')) {
            return $content;
        }

        $slots = new VisitSlots;
        $now = now()->timezone((string) config('openai.timezone', 'America/Manaus'));

        if ($tool === 'listar_eventos') {
            return $slots->attachToEvents($content, function (int $id) use ($runner): string {
                return $runner->run([
                    'function' => [
                        'name' => 'ingressos_evento',
                        'arguments' => json_encode(['id' => $id]),
                    ],
                ]);
            }, $now, $today);
        }

        if ($tool === 'ingressos_evento') {
            return $slots->annotate($content, $now, $askedToday);
        }

        return $content;
    }

    /** @return string|array<string, mixed>|null */
    private function toolChoice(?TenantCatalogRunner $runner, array $messages, int $round): string|array|null
    {
        if ($round !== 0 || $runner === null || ! $this->asksForLiveData($messages) || $this->asksAboutSomethingElse($this->lastUserText($messages))) {
            return null;
        }

        if ($this->asksForEventCatalog($messages) && $runner->has('listar_eventos')) {
            return ['type' => 'function', 'function' => ['name' => 'listar_eventos']];
        }

        return 'required';
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function visitGrade(array $messages, string $today, ?string $site): ?string
    {
        $slots = new VisitSlots;
        $grade = null;

        foreach ($messages as $message) {
            if (($message['role'] ?? '') !== 'tool') {
                continue;
            }

            $formatted = $slots->reply((string) ($message['content'] ?? ''), $today, $site, $this->askedPeriod($messages));

            if ($formatted !== null) {
                $grade = $formatted;
            }
        }

        return $grade;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function asksForEventCatalog(array $messages): bool
    {
        $last = $this->lastUserText($messages);

        if ($this->asksAboutSomethingElse($last)) {
            return false;
        }

        if (preg_match('/evento|hor[aá]rio|dispon[ií]v|esgotad|\bvagas?\b|turno|datas?\b|pr[oó]xim|amanh[aã]|semana que vem|depois de hoje|sem ser hoje/u', $last) === 1) {
            return true;
        }

        if (preg_match('/ingresso|visita/u', $last) === 1 && preg_match('/\b(tem|temos|h[aá]|ainda|quando|quais?|consigo|libera)\b/u', $last) === 1) {
            return true;
        }

        if (preg_match('/\bhoje\b/u', $last) !== 1) {
            return false;
        }

        if (preg_match('/\bquais\b|\btemos\b|\bo que\b|\bque temos\b/u', $last) === 1) {
            return true;
        }

        return $this->recentlyAboutEvents($messages, $last);
    }

    private function asksAboutSomethingElse(string $text): bool
    {
        return preg_match('/valor|pre[cç]o|custa|quanto (é|e|sai|fica)|pag(a|ar|o|ei)\b|gr[aá]tis|gratuit|cobra|crian[cç]a|beb[eê]|idade|anos\b|cachorro|animal|pet\b|comer|beber|comida|chuva|chover|atras|falt(ar|ei|a)\b|bloquead|login|entrar na conta|senha|cadastr|cpf|grupo|escola|excurs|endere[cç]o|onde fica|localiza|estacion|acessib|cadeirante|elevador|altura|metros|hist[oó]ria|nome do mirante|whatsapp|telefone|e-?mail|suporte|cancel|troc(a|ar)\b|remarc/u', $text) === 1;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function recentlyAboutEvents(array $messages, string $last): bool
    {
        foreach ($messages as $message) {
            $role = $message['role'] ?? '';

            if ($role !== 'user' && $role !== 'assistant') {
                continue;
            }

            $text = mb_strtolower((string) ($message['content'] ?? ''));

            if ($text === '' || $text === $last) {
                continue;
            }

            if (preg_match('/evento|visita|ingresso|hor[aá]rio|mirante|esgotad|vaga/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function askedPeriod(array $messages): string
    {
        $last = $this->lastUserText($messages);

        if (preg_match('/\bamanh[aã]\b/u', $last) === 1 && preg_match('/depois de amanh[aã]/u', $last) !== 1) {
            return VisitSlots::PERIODO_AMANHA;
        }

        if ($this->asksForLaterDays($last)) {
            return VisitSlots::PERIODO_PROXIMOS;
        }

        return VisitSlots::PERIODO_DIA;
    }

    private function asksForLaterDays(string $text): bool
    {
        return preg_match('/pr[oó]xim|depois de (hoje|amanh[aã])|sem ser (o de )?hoje|al[eé]m de hoje|fora (o de )?hoje|exceto hoje|menos hoje|tirando hoje|a partir de amanh[aã]|semana que vem|outros dias|outro dia|futur|\bamanh[aã]\b/u', $text) === 1;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function asksForToday(array $messages): bool
    {
        $last = $this->lastUserText($messages);

        if (preg_match('/\bhoje\b/u', $last) !== 1) {
            return false;
        }

        return ! $this->asksForLaterDays($last) && preg_match('/\bsemana\b/u', $last) !== 1;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function asksForLiveData(array $messages): bool
    {
        $last = $this->lastUserText($messages);

        return preg_match('/evento|ingresso|hor[aá]rio|not[ií]cia|pre[cç]o|estoque|capacidade|visita|lote|esgotad|agenda|compromisso|vistoria|per[ií]cia|\bhoje\b/u', $last) === 1;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function lastUserText(array $messages): string
    {
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if (($messages[$index]['role'] ?? '') === 'user') {
                return mb_strtolower((string) ($messages[$index]['content'] ?? ''));
            }
        }

        return '';
    }

    private function persistUserMessage(Conversation $conversation, string $content): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => $content,
        ]);
    }

    private function persistAssistantMessage(Conversation $conversation, array $aiResponse): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => $aiResponse['content'],
            'model' => $aiResponse['model'],
            'prompt_tokens' => $aiResponse['prompt_tokens'],
            'completion_tokens' => $aiResponse['completion_tokens'],
            'total_tokens' => $aiResponse['total_tokens'],
            'raw_response' => $aiResponse['raw'],
        ]);
    }
}
