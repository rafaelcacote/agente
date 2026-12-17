<?php

namespace App\Services\Chat;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Catalog\SameDayRecords;
use App\Services\Catalog\TenantCatalogRunner;
use App\Services\Catalog\VisitSchedule;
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
     * @param  array<int, string>  $capabilities  Ações que o widget sabe abrir no navegador
     * @param  bool|null  $customerLoggedIn  Se a pessoa está logada no site; null quando o widget não informa
     * @return array{conversation_uuid: string, tenant_slug: string|null, action: string|null, message: array, reply: array}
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
        array $capabilities = [],
        ?bool $customerLoggedIn = null,
    ): array {
        return DB::transaction(function () use (
            $userMessage, $conversationUuid, $source, $metadata, $ipAddress, $userAgent, $tenantSlug, $capabilities, $customerLoggedIn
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
                $aiResponse = $this->completeWithTools(
                    $conversation,
                    $openAIMessages,
                    in_array(CancelPurchaseAction::NAME, $capabilities, true),
                    $customerLoggedIn,
                );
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
                'action' => $aiResponse['action'],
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

    private function completeWithTools(Conversation $conversation, array $messages, bool $canCancel = false, ?bool $loggedIn = null): array
    {
        $tenant = $conversation->tenant;
        $baseUrl = $tenant?->catalogBaseUrl();
        $apis = $tenant?->catalogApis() ?? [];
        $tools = [];
        $instructions = '';
        $runner = null;
        $schedule = null;
        $timezone = (string) config('openai.timezone', 'America/Manaus');
        $now = now()->timezone($timezone);
        $today = SameDayRecords::today();
        $records = new SameDayRecords;
        $agenda = false;
        $askedToday = false;
        $sawToday = false;
        $sawOtherDay = false;
        $sawEmpty = false;
        $scheduleFallback = null;
        $action = null;
        $lastUserMessage = $this->lastUserText($messages);

        if ($baseUrl !== null && $apis !== []) {
            $runner = new TenantCatalogRunner($baseUrl, $apis, $tenant?->catalogToken(), $today);

            if (VisitSchedule::supports($runner)) {
                $schedule = new VisitSchedule($runner);
                $instructions = TenantCatalogRunner::scheduleInstructions();
                $tools = [VisitSchedule::definition($today), ...$runner->definitions(VisitSchedule::replacedTools())];
                $instructions .= ' '.VisitSchedule::instructions();
            } else {
                $agenda = $runner->hasAgenda();
                $askedToday = $agenda && $this->asksForToday($messages);
                $tools = $runner->definitions();
                $instructions = $agenda ? TenantCatalogRunner::scheduleInstructions() : TenantCatalogRunner::instructions();
            }
        }

        if ($canCancel) {
            $tools[] = CancelPurchaseAction::definition();
            $instructions = trim($instructions.' '.CancelPurchaseAction::instructions());
        }

        $systemPrompt = trim((string) $conversation->system_prompt."\n\n".$this->todayClause($today, $now->format('H:i'), $agenda));

        if ($tools !== []) {
            $systemPrompt = trim($systemPrompt."\n\n".$instructions);
        }
        $promptTokens = 0;
        $completionTokens = 0;
        $totalTokens = 0;
        $response = null;

        for ($round = 0; $round < 4; $round++) {
            $choice = $round === 0 && $agenda && $this->asksForLiveData($messages) ? 'required' : null;

            try {
                $response = $this->openAI->chat($messages, $systemPrompt, $round < 3 ? $tools : [], $choice);
            } catch (RuntimeException $e) {
                // Com os horários já consultados, ou o cancelamento já pedido, o texto pronto é melhor do que um erro.
                if (($scheduleFallback === null && $action === null) || $response === null) {
                    throw $e;
                }

                Log::warning('[Chat] Modelo não redigiu a resposta final; usando o texto pronto', [
                    'conversation_uuid' => $conversation->uuid,
                    'error' => $e->getMessage(),
                ]);

                break;
            }

            $promptTokens += $response['prompt_tokens'];
            $completionTokens += $response['completion_tokens'];
            $totalTokens += $response['total_tokens'];

            if ($round === 0 && $schedule !== null && $response['tool_calls'] === [] && $this->refusedLiveData((string) $response['content'])) {
                $response = $this->openAI->chat($messages, $systemPrompt, $tools, ['type' => 'function', 'function' => ['name' => VisitSchedule::TOOL]]);
                $promptTokens += $response['prompt_tokens'];
                $completionTokens += $response['completion_tokens'];
                $totalTokens += $response['total_tokens'];
            }

            if ($response['tool_calls'] === [] || $tools === [] || $round === 3) {
                break;
            }

            $messages[] = $response['assistant_message'];

            foreach ($response['tool_calls'] as $call) {
                if (! is_array($call)) {
                    continue;
                }

                if ($canCancel && ($call['function']['name'] ?? '') === CancelPurchaseAction::TOOL) {
                    $action = CancelPurchaseAction::NAME;
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($call['id'] ?? ''),
                        'content' => CancelPurchaseAction::result($loggedIn),
                    ];

                    continue;
                }

                if ($schedule !== null && ($call['function']['name'] ?? '') === VisitSchedule::TOOL) {
                    // O modelo recebe os turnos já calculados e escreve a resposta;
                    // o texto pronto só é usado se ele não devolver nada.
                    $result = $schedule->run($call, $now, $today, $baseUrl, $lastUserMessage);
                    $scheduleFallback = $result['texto'];
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($call['id'] ?? ''),
                        'content' => (string) json_encode($result['dados'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];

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

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($call['id'] ?? ''),
                    'content' => $content,
                ];
            }

        }

        $content = trim((string) $response['content']);

        if ($content === '' && $scheduleFallback !== null) {
            $content = $scheduleFallback;
        } elseif ($content === '' && $action !== null) {
            $content = CancelPurchaseAction::fallback($loggedIn);
        } elseif ($content === '') {
            $content = 'Não consegui consultar os dados do site agora.';
        } elseif ($scheduleFallback === null && $askedToday && ! $sawToday && ($sawOtherDay || $sawEmpty)) {
            $content = 'Não há compromissos para hoje, '.SameDayRecords::label($today).'.';
        }

        $response['content'] = $content;
        $response['action'] = $action;

        $response['prompt_tokens'] = $promptTokens;
        $response['completion_tokens'] = $completionTokens;
        $response['total_tokens'] = $totalTokens;

        return $response;
    }

    private function todayClause(string $today, string $clock, bool $withAgenda): string
    {
        $label = SameDayRecords::label($today);
        $weekdays = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
        $weekday = $weekdays[(int) date('w', (int) strtotime($today.' 12:00:00'))];

        $clause = "A data de hoje é {$weekday}, {$label} ({$today}). Agora são {$clock}. Use esta data quando a pessoa disser hoje.";

        if (! $withAgenda) {
            return $clause;
        }

        return $clause.' '
            ."Se ela pedir compromissos, agenda ou vistorias de hoje, chame a ferramenta e considere somente registros de {$today}. "
            .'Se a consulta não trouxer registro nessa data, diga que não há compromisso para hoje. '
            .'Não apresente registro de outra data como se fosse hoje. '
            .'Se uma resposta anterior fez isso, descarte essa lista e use somente a consulta atual. '
            ."Se a ferramenta tiver filtro de data, envie {$today}.";
    }

    private function refusedLiveData(string $reply): bool
    {
        $reply = mb_strtolower($reply);

        return preg_match('/n[aã]o (tenho|possuo|consegui|consigo|disponho)[^.?!]{0,60}(informa|acesso|consultar|verificar|dados)/u', $reply) === 1
            && preg_match('/evento|hor[aá]rio|vaga|data|visita/u', $reply) === 1;
    }

    /** @param  array<int, array<string, mixed>>  $messages */
    private function asksForToday(array $messages): bool
    {
        $last = $this->lastUserText($messages);

        if (preg_match('/\bhoje\b/u', $last) !== 1) {
            return false;
        }

        return preg_match('/\bamanh[aã]\b|\bsemana\b|pr[oó]xim|depois de hoje|sem ser hoje/u', $last) !== 1;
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
