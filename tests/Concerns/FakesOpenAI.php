<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Http;

trait FakesOpenAI
{
    protected function fakeOpenAI(string $content = 'Resposta simulada.'): void
    {
        config(['openai.api_key' => 'test-key']);

        Http::fake([
            '*/chat/completions' => Http::response([
                'model' => 'gpt-4o-mini',
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => $content,
                    ],
                    'finish_reason' => 'stop',
                ]],
                'usage' => [
                    'prompt_tokens' => 12,
                    'completion_tokens' => 4,
                    'total_tokens' => 16,
                ],
            ]),
        ]);
    }
}
