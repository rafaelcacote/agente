<?php

namespace Tests\Feature;

use App\Services\OpenAI\OpenAIService;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesOpenAI;
use Tests\TestCase;

class OpenAIPayloadTest extends TestCase
{
    use FakesOpenAI;

    public function test_the_current_setup_sends_max_completion_tokens_and_temperature(): void
    {
        config(['openai.model' => 'gpt-4o-mini', 'openai.max_tokens' => 1024, 'openai.temperature' => 0.5, 'openai.reasoning_effort' => null]);
        $this->fakeOpenAI('ok');

        (new OpenAIService)->chat([['role' => 'user', 'content' => 'oi']]);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $data['max_completion_tokens'] === 1024
                && ! array_key_exists('max_tokens', $data)
                && $data['temperature'] === 0.5
                && ! array_key_exists('reasoning_effort', $data);
        });
    }

    public function test_a_model_without_temperature_gets_reasoning_effort_instead(): void
    {
        config(['openai.model' => 'gpt-6.1-terra', 'openai.temperature' => null, 'openai.reasoning_effort' => 'none']);
        $this->fakeOpenAI('ok');

        (new OpenAIService)->chat([['role' => 'user', 'content' => 'oi']]);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $data['model'] === 'gpt-6.1-terra'
                && ! array_key_exists('temperature', $data)
                && $data['reasoning_effort'] === 'none';
        });
    }
}
