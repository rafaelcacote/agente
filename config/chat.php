<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Exigir API Key em todas as requisições do chat
    |--------------------------------------------------------------------------
    | Com APP_ENV=production a chave é sempre obrigatória.
    | Fora de produção, CHAT_REQUIRE_API_KEY controla o padrão.
    | Tenants com api_key_hash também exigem chave quando esta opção está false.
    */
    'require_api_key' => env('APP_ENV') === 'production'
        ? true
        : filter_var(env('CHAT_REQUIRE_API_KEY', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    */
    'rate_limit' => [
        'per_minute' => (int) env('CHAT_RATE_LIMIT_PER_MINUTE', 30),
        'per_day' => (int) env('CHAT_RATE_LIMIT_PER_DAY', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metadados da mensagem
    |--------------------------------------------------------------------------
    */
    'metadata' => [
        'max_keys' => (int) env('CHAT_METADATA_MAX_KEYS', 10),
        'max_value_length' => (int) env('CHAT_METADATA_MAX_VALUE_LENGTH', 255),
    ],

];
