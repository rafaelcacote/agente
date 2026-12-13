<?php

namespace App\Services\OpenAI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Responsável exclusivamente pela comunicação com a OpenAI API.
 *
 * Mantém-se agnóstico à lógica de negócio: recebe o payload formatado
 * e retorna a resposta estruturada. Toda persistência e orquestração
 * ficam no ChatService.
 *
 * EXTENSÃO FUTURA — File Search / Assistants API:
 *   Criar um método `sendToAssistant()` que usa o endpoint /threads e /runs
 *   em vez de /chat/completions.
 */
class OpenAIService
{
    private string $apiKey;

    private string $baseUrl;

    private string $model;

    private int $timeout;

    private int $maxTokens;

    private ?float $temperature;

    private ?string $reasoningEffort;

    public function __construct()
    {
        $this->apiKey = (string) config('openai.api_key');
        $this->baseUrl = rtrim((string) config('openai.base_url'), '/');
        $this->model = (string) config('openai.model');
        $this->timeout = (int) config('openai.timeout');
        $this->maxTokens = (int) config('openai.max_tokens');
        $temperature = config('openai.temperature');
        $this->temperature = is_numeric($temperature) ? (float) $temperature : null;
        $effort = trim((string) config('openai.reasoning_effort'));
        $this->reasoningEffort = $effort === '' ? null : $effort;
    }

    /**
     * Envia uma lista de mensagens para a OpenAI e retorna a resposta estruturada.
     *
     * @param  array  $messages  Array no formato [['role' => '...', 'content' => '...']]
     * @param  string|null  $systemPrompt  Instrução de sistema (sobrescreve o padrão da config)
     * @param  array<int, array<string, mixed>>  $tools
     * @param  string|array<string, mixed>|null  $toolChoice
     * @return array{content: ?string, tool_calls: array, assistant_message: array, model: string, prompt_tokens: int, completion_tokens: int, total_tokens: int, raw: array}
     *
     * @throws RuntimeException em caso de falha na API
     */
    public function chat(array $messages, ?string $systemPrompt = null, array $tools = [], string|array|null $toolChoice = null): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY não configurada no .env');
        }

        $payload = $this->buildPayload($messages, $systemPrompt, $tools, $toolChoice);

        $this->logRequest($payload);

        try {
            $response = Http::withToken($this->apiKey)
                ->baseUrl($this->baseUrl)
                ->timeout($this->timeout)
                ->acceptJson()
                ->post('/chat/completions', $payload);

            $response->throw();

            $data = $response->json();

            $this->logResponse($data);

            return $this->parseResponse($data);

        } catch (ConnectionException $e) {
            Log::error('[OpenAI] Falha de conexão', ['error' => $e->getMessage()]);
            throw new RuntimeException('Não foi possível conectar à OpenAI. Tente novamente em instantes.');
        } catch (RequestException $e) {
            $status = $e->response->status();
            $body = $e->response->json();

            Log::error('[OpenAI] Erro na requisição', [
                'status' => $status,
                'error' => $body['error']['message'] ?? 'Erro desconhecido',
            ]);

            $this->throwFriendlyException($status, $body);
        }
    }

    // -------------------------------------------------------------------------
    // Métodos privados
    // -------------------------------------------------------------------------

    /**
     * @param  string|array<string, mixed>|null  $toolChoice
     * @return array<string, mixed>
     */
    private function buildPayload(array $messages, ?string $systemPrompt, array $tools, string|array|null $toolChoice = null): array
    {
        $systemInstruction = $systemPrompt ?? config('openai.system_prompt');

        $fullMessages = array_merge(
            [['role' => 'system', 'content' => $systemInstruction]],
            $messages
        );

        $payload = [
            'model' => $this->model,
            'messages' => $fullMessages,
            // max_completion_tokens substitui max_tokens, que os modelos novos recusam.
            'max_completion_tokens' => $this->maxTokens,
        ];

        // Alguns modelos só aceitam a temperatura padrão: sem valor no env, ela não é enviada.
        if ($this->temperature !== null) {
            $payload['temperature'] = $this->temperature;
        }

        if ($this->reasoningEffort !== null) {
            $payload['reasoning_effort'] = $this->reasoningEffort;
        }

        if ($tools !== []) {
            $payload['tools'] = $tools;

            if ($toolChoice !== null) {
                $payload['tool_choice'] = $toolChoice;
            }
        }

        return $payload;
    }

    private function parseResponse(array $data): array
    {
        $choice = $data['choices'][0] ?? null;
        $usage = $data['usage'] ?? [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : null;
        $toolCalls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
        $content = is_string($message['content'] ?? null) ? trim($message['content']) : '';

        if ($message === null || ($content === '' && $toolCalls === [])) {
            Log::error('[OpenAI] Resposta sem conteúdo válido', ['data' => $data]);
            throw new RuntimeException('A IA retornou uma resposta inválida. Tente novamente.');
        }

        $assistantMessage = [
            'role' => 'assistant',
            'content' => $content === '' ? null : $content,
        ];

        if ($toolCalls !== []) {
            $assistantMessage['tool_calls'] = $toolCalls;
        }

        return [
            'content' => $content === '' ? null : $content,
            'tool_calls' => $toolCalls,
            'assistant_message' => $assistantMessage,
            'model' => $data['model'] ?? $this->model,
            'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
            'total_tokens' => $usage['total_tokens'] ?? 0,
            'raw' => $data,
        ];
    }

    /**
     * Loga o payload sem expor a API key ou conteúdos sensíveis em produção.
     */
    private function logRequest(array $payload): void
    {
        Log::info('[OpenAI] Enviando requisição', [
            'model' => $payload['model'],
            'message_count' => count($payload['messages']),
            'max_completion_tokens' => $payload['max_completion_tokens'],
            'temperature' => $payload['temperature'] ?? null,
            'reasoning_effort' => $payload['reasoning_effort'] ?? null,
        ]);
    }

    private function logResponse(array $data): void
    {
        Log::info('[OpenAI] Resposta recebida', [
            'model' => $data['model'] ?? null,
            'prompt_tokens' => $data['usage']['prompt_tokens'] ?? null,
            'completion_tokens' => $data['usage']['completion_tokens'] ?? null,
            'total_tokens' => $data['usage']['total_tokens'] ?? null,
            'finish_reason' => $data['choices'][0]['finish_reason'] ?? null,
        ]);
    }

    private function throwFriendlyException(int $status, array $body): never
    {
        $message = match ($status) {
            401 => 'Chave de API inválida. Verifique as configurações.',
            429 => 'Limite de requisições atingido. Aguarde um momento.',
            500, 503 => 'O serviço de IA está temporariamente indisponível.',
            default => 'Erro na comunicação com a IA: '.($body['error']['message'] ?? "status $status"),
        };

        throw new RuntimeException($message);
    }
}
