<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesOpenAI;
use Tests\TestCase;

class TenantPromptTest extends TestCase
{
    use FakesOpenAI;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openai.api_key' => 'test-key']);

        Http::fake(function ($request) {
            $system = $request->data()['messages'][0]['content'] ?? '';
            $content = str_contains($system, 'PROMPT-LOJA-A')
                ? 'Resposta exclusiva da loja A.'
                : 'Resposta exclusiva da loja B.';

            return Http::response([
                'model' => 'gpt-4o-mini',
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => $content,
                    ],
                    'finish_reason' => 'stop',
                ]],
                'usage' => [
                    'prompt_tokens' => 20,
                    'completion_tokens' => 8,
                    'total_tokens' => 28,
                ],
            ]);
        });
    }

    public function test_each_tenant_sends_its_own_prompt_instead_of_a_shared_faq(): void
    {
        $this->createTenant('loja-a', 'PROMPT-LOJA-A. Fale apenas como a loja A.');
        $this->createTenant('loja-b', 'PROMPT-LOJA-B. Fale apenas como a loja B.');

        $first = $this->postJson('/api/chat/message', [
            'message' => 'qual o prazo?',
            'tenant_slug' => 'loja-a',
        ]);

        $second = $this->postJson('/api/chat/message', [
            'message' => 'qual o prazo?',
            'tenant_slug' => 'loja-b',
        ]);

        $first->assertOk();
        $second->assertOk();

        $first->assertJsonPath('data.reply.content', 'Resposta exclusiva da loja A.');
        $second->assertJsonPath('data.reply.content', 'Resposta exclusiva da loja B.');
        $first->assertJsonPath('data.reply.model', 'gpt-4o-mini');
        $second->assertJsonPath('data.reply.model', 'gpt-4o-mini');

        $this->assertNotSame(
            $first->json('data.reply.content'),
            $second->json('data.reply.content'),
        );

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $this->assertStringStartsWith(
            'PROMPT-LOJA-A. Fale apenas como a loja A.',
            $recorded[0][0]->data()['messages'][0]['content'],
        );
        $this->assertStringContainsString('A data de hoje é', $recorded[0][0]->data()['messages'][0]['content']);
        $this->assertSame(
            'qual o prazo?',
            $recorded[0][0]->data()['messages'][1]['content'],
        );
        $this->assertStringStartsWith(
            'PROMPT-LOJA-B. Fale apenas como a loja B.',
            $recorded[1][0]->data()['messages'][0]['content'],
        );
        $this->assertSame(
            'qual o prazo?',
            $recorded[1][0]->data()['messages'][1]['content'],
        );
    }

    private function createTenant(string $slug, string $prompt): Tenant
    {
        return Tenant::query()->create([
            'name' => $slug,
            'slug' => $slug,
            'system_prompt' => $prompt,
            'is_active' => true,
            'settings' => [],
        ]);
    }
}
