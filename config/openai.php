<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OpenAI API Key
    |--------------------------------------------------------------------------
    | Chave de autenticação para a OpenAI API. Nunca exponha esta chave
    | em código-fonte ou logs. Use sempre variáveis de ambiente.
    */
    'api_key' => env('OPENAI_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Modelo padrão
    |--------------------------------------------------------------------------
    | Modelo utilizado nas chamadas ao Chat Completions (ex.: gpt-4o-mini,
    | gpt-6.1-terra). Confira em OPENAI_TEMPERATURE e OPENAI_REASONING_EFFORT
    | o que o modelo escolhido aceita.
    */
    'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),

    /*
    |--------------------------------------------------------------------------
    | Fuso usado para interpretar "hoje"
    |--------------------------------------------------------------------------
    | A data de calendário enviada ao modelo. Não altera o fuso do banco.
    | America/Manaus não tem horário de verão.
    */
    'timezone' => env('OPENAI_TIMEZONE', 'America/Manaus'),

    /*
    |--------------------------------------------------------------------------
    | Base URL
    |--------------------------------------------------------------------------
    | URL base da API. Permite apontar para proxies ou ambientes alternativos
    | sem alterar o código da aplicação.
    */
    'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),

    /*
    |--------------------------------------------------------------------------
    | Timeout das requisições (segundos)
    |--------------------------------------------------------------------------
    */
    'timeout' => (int) env('OPENAI_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Número máximo de tokens na resposta
    |--------------------------------------------------------------------------
    | Enviado como max_completion_tokens.
    */
    'max_tokens' => (int) env('OPENAI_MAX_TOKENS', 1024),

    /*
    |--------------------------------------------------------------------------
    | Temperatura (criatividade) — 0.0 a 2.0
    |--------------------------------------------------------------------------
    | Valores menores tornam as respostas mais deterministas e objetivas.
    | Para atendimento empresarial, valores entre 0.3 e 0.7 são adequados.
    | Deixe vazio (OPENAI_TEMPERATURE=) para não enviar: modelos como o
    | gpt-6.1-terra só aceitam a temperatura padrão.
    */
    'temperature' => is_numeric(env('OPENAI_TEMPERATURE', 0.5)) ? (float) env('OPENAI_TEMPERATURE', 0.5) : null,

    /*
    |--------------------------------------------------------------------------
    | Esforço de raciocínio (reasoning_effort)
    |--------------------------------------------------------------------------
    | Só para modelos de raciocínio. Vazio: não é enviado. No gpt-6.1-terra,
    | o Chat Completions só aceita ferramentas com reasoning_effort=none, e o
    | agente usa ferramentas para consultar o site: use none.
    */
    'reasoning_effort' => env('OPENAI_REASONING_EFFORT'),

    /*
    |--------------------------------------------------------------------------
    | Limite de mensagens de contexto enviadas por requisição
    |--------------------------------------------------------------------------
    | Controla quantas mensagens anteriores da conversa são enviadas como
    | contexto. Aumentar melhora a coerência, mas consome mais tokens.
    */
    'context_messages_limit' => (int) env('OPENAI_CONTEXT_LIMIT', 20),

    /*
    |--------------------------------------------------------------------------
    | Tenant padrão (multi-empresa)
    |--------------------------------------------------------------------------
    | Slug do tenant usado quando a API não envia `tenant_slug` (ex.: widget genérico).
    | Cada empresa costuma ter um slug único; o cliente envia em cada nova conversa.
    */
    'default_tenant_slug' => env('DEFAULT_TENANT_SLUG', 'default'),

    /*
    |--------------------------------------------------------------------------
    | System Prompt padrão do agente
    |--------------------------------------------------------------------------
    | Instrução base que define o comportamento do assistente.
    | Fallback quando o tenant não define `system_prompt` no banco.
    */
    'system_prompt' => env('OPENAI_SYSTEM_PROMPT', <<<'PROMPT'
Você é um assistente virtual profissional de atendimento ao cliente.

Suas diretrizes de comportamento:
- Responda sempre de forma profissional, clara, objetiva e cordial.
- Nunca invente informações que não lhe foram fornecidas.
- Caso não saiba ou não tenha a informação solicitada, informe isso claramente ao cliente, sem tentar adivinhar.
- Quando a situação exigir atendimento especializado ou estiver fora do seu escopo, sugira educadamente o encaminhamento para um atendente humano.
- Mantenha um tom comercial e empático em todas as interações.
- Seja conciso: prefira respostas curtas e diretas, expandindo apenas quando necessário.
- Não repita a pergunta do usuário antes de responder.
- Responda sempre à ÚLTIMA mensagem do usuário na conversa; não repita respostas de perguntas anteriores.
- Use somente as informações do prompt deste atendimento. Não reutilize respostas de outra empresa.
PROMPT),

];
