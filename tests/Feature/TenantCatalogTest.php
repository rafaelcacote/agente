<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TenantCatalogTest extends TestCase
{
    use RefreshDatabase;

    private string $site = 'http://127.0.0.1:5173';

    public function test_admin_saves_each_tenants_apis_and_a_local_url(): void
    {
        $tenant = $this->tenant();
        $this->login();

        $this->get('/admin/tenants/create')->assertOk()->assertSee('APIs deste tenant');

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, [
            'catalog_base_url' => 'http://localhost:5173/',
            'catalog_token' => 'token-teste-123',
            'catalog_apis_present' => '1',
            'catalog_apis' => [
                [
                    'name' => 'listar_agenda',
                    'description' => 'Lista da agenda',
                    'path' => '/api/agent/agenda',
                    'query' => 'status, data_inicio',
                ],
                [
                    'name' => 'detalhe_agenda',
                    'description' => 'Um compromisso',
                    'path' => '/api/agent/agenda/{id}',
                    'query' => '',
                ],
                [
                    'name' => '',
                    'description' => '',
                    'path' => '',
                    'query' => '',
                ],
            ],
        ]))->assertRedirect();

        $tenant->refresh();

        $this->assertSame('http://localhost:5173', $tenant->catalogBaseUrl());
        $this->assertSame('token-teste-123', $tenant->catalogToken());
        $this->assertSame([
            [
                'name' => 'listar_agenda',
                'description' => 'Lista da agenda',
                'path' => '/api/agent/agenda',
                'query' => ['status', 'data_inicio'],
            ],
            [
                'name' => 'detalhe_agenda',
                'description' => 'Um compromisso',
                'path' => '/api/agent/agenda/{id}',
                'query' => [],
            ],
        ], $tenant->catalogApis());

        $this->get('/admin/tenants/'.$tenant->id.'/edit')
            ->assertOk()
            ->assertSee('Adicionar API')
            ->assertSee('Excluir esta API?')
            ->assertSee('value="listar_agenda"', false)
            ->assertSee('value="/api/agent/agenda/{id}"', false)
            ->assertDontSee('data-remove-api', false);

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, [
            'catalog_base_url' => $this->site,
            'catalog_apis_present' => '1',
            'catalog_token' => '',
        ]))->assertRedirect();

        $tenant->refresh();
        $this->assertSame($this->site, $tenant->catalogBaseUrl());
        $this->assertSame([], $tenant->catalogApis());
        $this->assertNull($tenant->catalogToken());
    }

    public function test_admin_saves_a_site_that_lives_in_a_folder(): void
    {
        $tenant = $this->tenant();
        $this->login();

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, [
            'catalog_base_url' => 'https://amsilotti.com/amsilotti/',
            'catalog_apis_present' => '1',
            'catalog_apis' => [[
                'name' => 'listar_agenda',
                'description' => 'Lista da agenda',
                'path' => '/api/agent/agenda',
                'query' => '',
            ]],
        ]))->assertRedirect();

        $tenant->refresh();
        $this->assertSame('https://amsilotti.com/amsilotti', $tenant->catalogBaseUrl());

        foreach ([
            'https://amsilotti.com/amsilotti/../outro',
            'https://amsilotti.com/amsilotti?token=1',
            'https://amsilotti.com/amsilotti#topo',
            'http://amsilotti.com/amsilotti',
        ] as $rejected) {
            $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, [
                'catalog_base_url' => $rejected,
            ]))->assertSessionHasErrors('catalog_base_url');
        }

        $tenant->refresh();
        $this->assertSame('https://amsilotti.com/amsilotti', $tenant->catalogBaseUrl());
    }

    public function test_admin_rejects_a_path_outside_the_site_and_a_repeated_name(): void
    {
        $tenant = $this->tenant();
        $this->login();

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, [
            'catalog_base_url' => 'http://inseguro.test',
            'catalog_apis_present' => '1',
            'catalog_apis' => [[
                'name' => 'listar_agenda',
                'description' => 'Lista da agenda',
                'path' => '/api/agent/../.env',
                'query' => '',
            ]],
        ]))->assertSessionHasErrors(['catalog_base_url', 'catalog_apis.0.path']);

        $this->put('/admin/tenants/'.$tenant->id, $this->form($tenant, [
            'catalog_base_url' => $this->site,
            'catalog_apis_present' => '1',
            'catalog_apis' => [
                [
                    'name' => 'listar_agenda',
                    'description' => 'Lista da agenda',
                    'path' => '/api/agent/agenda',
                    'query' => '',
                ],
                [
                    'name' => 'listar_agenda',
                    'description' => 'Outra lista',
                    'path' => '/api/agent/tarefas',
                    'query' => '',
                ],
            ],
        ]))->assertSessionHasErrors('catalog_apis.1.name');

        $tenant->refresh();
        $this->assertSame([], $tenant->catalogApis());
    }

    public function test_a_partial_update_keeps_the_api_list(): void
    {
        $tenant = $this->tenant();
        $tenant->update([
            'settings' => [
                'catalog_base_url' => $this->site,
                'catalog_token' => 'token-teste-123',
                'catalog_apis' => [[
                    'name' => 'resumo',
                    'description' => 'Totais do dia',
                    'path' => '/api/agent/resumo',
                    'query' => [],
                ]],
            ],
        ]);

        $this->login();

        $this->put('/admin/tenants/'.$tenant->id, [
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'is_active' => '1',
            'system_prompt' => 'Prompt',
            'catalog_base_url' => $this->site,
        ])->assertRedirect();

        $tenant->refresh();
        $this->assertSame('resumo', $tenant->catalogApis()[0]['name']);
        $this->assertSame('token-teste-123', $tenant->catalogToken());
    }

    public function test_the_portal_cannot_replace_the_tenant_apis(): void
    {
        $tenant = $this->tenant();
        $tenant->update([
            'settings' => [
                'catalog_base_url' => $this->site,
                'catalog_apis' => [[
                    'name' => 'listar_tarefas',
                    'description' => 'Lista de tarefas',
                    'path' => '/api/agent/tarefas',
                    'query' => [],
                ]],
            ],
        ]);

        $tenant->users()->create([
            'name' => 'Cliente',
            'email' => 'cliente@escritorio.test',
            'password' => 'senha-cliente',
        ]);

        $this->post('/portal/login', [
            'email' => 'cliente@escritorio.test',
            'password' => 'senha-cliente',
        ]);

        $this->put('/portal', [
            'system_prompt' => 'Prompt do cliente',
            'catalog_base_url' => 'https://outro.test',
            'catalog_apis_present' => '1',
            'catalog_apis' => [[
                'name' => 'listar_eventos',
                'description' => 'Não deve gravar',
                'path' => '/api/events',
                'query' => '',
            ]],
        ])->assertRedirect();

        $tenant->refresh();
        $this->assertSame($this->site, $tenant->catalogBaseUrl());
        $this->assertSame('listar_tarefas', $tenant->catalogApis()[0]['name']);
        $this->assertSame('Prompt do cliente', $tenant->system_prompt);
    }

    public function test_the_agent_calls_only_the_apis_of_that_tenant(): void
    {
        config(['openai.api_key' => 'test-key']);

        Tenant::query()->create([
            'name' => 'Escritório',
            'slug' => 'escritorio',
            'system_prompt' => 'Você atende o escritório.',
            'is_active' => true,
            'settings' => [
                'catalog_base_url' => $this->site,
                'catalog_token' => 'token-teste-123',
                'catalog_apis' => [
                    [
                        'name' => 'listar_agenda',
                        'description' => 'Lista da agenda',
                        'path' => '/api/agent/agenda',
                        'query' => ['status'],
                    ],
                    [
                        'name' => 'detalhe_agenda',
                        'description' => 'Um compromisso',
                        'path' => '/api/agent/agenda/{id}',
                        'query' => [],
                    ],
                ],
            ],
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'chat/completions')) {
                $alreadyConsulted = collect($request->data()['messages'] ?? [])
                    ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                $names = collect($request->data()['tools'] ?? [])
                    ->map(fn (array $tool) => $tool['function']['name'] ?? null)
                    ->filter()
                    ->values()
                    ->all();

                if ($names !== []) {
                    $this->assertSame(['listar_agenda', 'detalhe_agenda'], $names);
                }

                if (! $alreadyConsulted) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_agenda',
                            'type' => 'function',
                            'function' => [
                                'name' => 'listar_agenda',
                                'arguments' => '{"status":"aberta","outro":"ignorado"}',
                            ],
                        ]],
                    ]);
                }

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => 'Há uma audiência aberta.',
                ]);
            }

            if ($request->url() === $this->site.'/api/agent/agenda?status=aberta' && $request->hasHeader('Authorization', 'Bearer token-teste-123')) {
                return Http::response(['itens' => [['id' => 4, 'titulo' => 'Audiência']]]);
            }

            return Http::response('inesperado', 500);
        });

        $this->postJson('/api/chat/message', [
            'message' => 'O que tem na agenda?',
            'tenant_slug' => 'escritorio',
        ])->assertOk()
            ->assertJsonPath('data.reply.content', 'Há uma audiência aberta.');

        Http::assertSent(fn ($request) => $request->url() === $this->site.'/api/agent/agenda?status=aberta');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/events'));
    }

    public function test_a_question_about_today_does_not_list_appointments_from_another_day(): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-04 08:00:00', 'America/Manaus'));

        try {
            Tenant::query()->create([
                'name' => 'Escritório',
                'slug' => 'escritorio',
                'system_prompt' => 'Você atende o escritório.',
                'is_active' => true,
                'settings' => [
                    'catalog_base_url' => $this->site,
                    'catalog_apis' => [[
                        'name' => 'listar_agenda',
                        'description' => 'Lista da agenda',
                        'path' => '/api/agent/agenda',
                        'query' => ['data'],
                    ]],
                ],
            ]);

            Http::fake(function ($request) {
                if (str_contains($request->url(), 'chat/completions')) {
                    $alreadyConsulted = collect($request->data()['messages'] ?? [])
                        ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                    if (! $alreadyConsulted) {
                        $system = collect($request->data()['messages'] ?? [])
                            ->first(fn (array $message) => ($message['role'] ?? '') === 'system');
                        $this->assertStringContainsString('04/12/2026', (string) ($system['content'] ?? ''));
                        $this->assertStringContainsString('2026-12-04', (string) ($system['content'] ?? ''));
                        $this->assertSame('required', $request->data()['tool_choice'] ?? null);

                        $dataFilter = collect($request->data()['tools'] ?? [])
                            ->first(fn (array $tool) => ($tool['function']['name'] ?? '') === 'listar_agenda');
                        $this->assertStringContainsString(
                            '2026-12-04',
                            (string) ($dataFilter['function']['parameters']['properties']['data']['description'] ?? '')
                        );

                        return $this->openAI([
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_agenda',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'listar_agenda',
                                    'arguments' => '{}',
                                ],
                            ]],
                        ]);
                    }

                    $tool = collect($request->data()['messages'] ?? [])
                        ->first(fn (array $message) => ($message['role'] ?? '') === 'tool');
                    $this->assertStringContainsString('Nenhum compromisso em 04/12/2026', (string) ($tool['content'] ?? ''));
                    $this->assertStringNotContainsString('0228076', (string) ($tool['content'] ?? ''));

                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => 'Você tem compromissos para hoje, 28/01/2027.',
                    ]);
                }

                if ($request->url() === $this->site.'/api/agent/agenda') {
                    return Http::response([
                        'itens' => [[
                            'tipo' => 'Vistoria',
                            'processo' => '0228076-64.2026.8.04.1000',
                            'data' => '28/01/2027',
                            'hora' => '11:30',
                        ]],
                    ]);
                }

                return Http::response('inesperado', 500);
            });

            $this->postJson('/api/chat/message', [
                'message' => 'tenho algum compromisso para hoje?',
                'tenant_slug' => 'escritorio',
            ])->assertOk()
                ->assertJsonPath('data.reply.content', 'Não há compromissos para hoje, 04/12/2026.');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_upcoming_appointments_are_not_cut_down_to_today(): void
    {
        config([
            'openai.api_key' => 'test-key',
            'openai.timezone' => 'America/Manaus',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-04 08:00:00', 'America/Manaus'));

        try {
            Tenant::query()->create([
                'name' => 'Escritório',
                'slug' => 'escritorio',
                'system_prompt' => 'Você atende o escritório.',
                'is_active' => true,
                'settings' => [
                    'catalog_base_url' => $this->site,
                    'catalog_apis' => [[
                        'name' => 'listar_agenda',
                        'description' => 'Lista da agenda',
                        'path' => '/api/agent/agenda',
                        'query' => [],
                    ]],
                ],
            ]);

            Http::fake(function ($request) {
                if (str_contains($request->url(), 'chat/completions')) {
                    $alreadyConsulted = collect($request->data()['messages'] ?? [])
                        ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                    if (! $alreadyConsulted) {
                        return $this->openAI([
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_agenda',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'listar_agenda',
                                    'arguments' => '{}',
                                ],
                            ]],
                        ]);
                    }

                    $tool = collect($request->data()['messages'] ?? [])
                        ->first(fn (array $message) => ($message['role'] ?? '') === 'tool');
                    $this->assertStringContainsString('28/01/2027', (string) ($tool['content'] ?? ''));

                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => 'A próxima vistoria é em 28/01/2027.',
                    ]);
                }

                if ($request->url() === $this->site.'/api/agent/agenda') {
                    return Http::response([
                        'itens' => [[
                            'tipo' => 'Vistoria',
                            'data' => '28/01/2027',
                        ]],
                    ]);
                }

                return Http::response('inesperado', 500);
            });

            $this->postJson('/api/chat/message', [
                'message' => 'quais os próximos compromissos?',
                'tenant_slug' => 'escritorio',
            ])->assertOk()
                ->assertJsonPath('data.reply.content', 'A próxima vistoria é em 28/01/2027.');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_tool_cannot_leave_the_registered_path(): void
    {
        config(['openai.api_key' => 'test-key']);

        Tenant::query()->create([
            'name' => 'Escritório',
            'slug' => 'escritorio',
            'system_prompt' => 'Você atende o escritório.',
            'is_active' => true,
            'settings' => [
                'catalog_base_url' => $this->site,
                'catalog_apis' => [[
                    'name' => 'detalhe_agenda',
                    'description' => 'Um compromisso',
                    'path' => '/api/agent/agenda/{id}',
                    'query' => [],
                ]],
            ],
        ]);

        Http::fake(function ($request) {
            if (! str_contains($request->url(), 'chat/completions')) {
                return Http::response('nao deveria consultar', 500);
            }

            $alreadyConsulted = collect($request->data()['messages'] ?? [])
                ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

            if (! $alreadyConsulted) {
                return $this->openAI([
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_ruim',
                        'type' => 'function',
                        'function' => [
                            'name' => 'detalhe_agenda',
                            'arguments' => '{"id":"10/../pericias/1"}',
                        ],
                    ]],
                ]);
            }

            return $this->openAI([
                'role' => 'assistant',
                'content' => 'Não consegui consultar agora.',
            ]);
        });

        $this->postJson('/api/chat/message', [
            'message' => 'Abre o compromisso 10',
            'tenant_slug' => 'escritorio',
        ])->assertOk();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/agent'));
    }

    public function test_the_agent_calls_the_api_under_the_site_folder(): void
    {
        config(['openai.api_key' => 'test-key']);

        $base = 'https://amsilotti.com/amsilotti';

        Tenant::query()->create([
            'name' => 'Amsilotti',
            'slug' => 'amsilotti',
            'system_prompt' => 'Você atende a Amsilotti.',
            'is_active' => true,
            'settings' => [
                'catalog_base_url' => $base,
                'catalog_apis' => [[
                    'name' => 'listar_agenda',
                    'description' => 'Lista da agenda',
                    'path' => '/api/agent/agenda',
                    'query' => [],
                ]],
            ],
        ]);

        Http::fake(function ($request) use ($base) {
            if (str_contains($request->url(), 'chat/completions')) {
                $alreadyConsulted = collect($request->data()['messages'] ?? [])
                    ->contains(fn (array $message) => ($message['role'] ?? '') === 'tool');

                if (! $alreadyConsulted) {
                    return $this->openAI([
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_agenda',
                            'type' => 'function',
                            'function' => [
                                'name' => 'listar_agenda',
                                'arguments' => '{}',
                            ],
                        ]],
                    ]);
                }

                return $this->openAI([
                    'role' => 'assistant',
                    'content' => 'Agenda consultada na pasta.',
                ]);
            }

            if ($request->url() === $base.'/api/agent/agenda') {
                return Http::response(['itens' => []]);
            }

            return Http::response('inesperado', 500);
        });

        $this->postJson('/api/chat/message', [
            'message' => 'O que tem na agenda?',
            'tenant_slug' => 'amsilotti',
        ])->assertOk()
            ->assertJsonPath('data.reply.content', 'Agenda consultada na pasta.');

        Http::assertSent(fn ($request) => $request->url() === $base.'/api/agent/agenda');
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->create([
            'name' => 'Escritório',
            'slug' => 'escritorio',
            'system_prompt' => 'Você atende o escritório.',
            'is_active' => true,
            'settings' => [],
        ]);
    }

    private function login(): void
    {
        User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
            'is_admin' => true,
        ]);

        $this->post('/admin/login', [
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function form(Tenant $tenant, array $extra = []): array
    {
        return array_merge([
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'is_active' => '1',
            'system_prompt' => 'Prompt',
        ], $extra);
    }

    /** @param  array<string, mixed>  $message */
    private function openAI(array $message)
    {
        return Http::response([
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => $message,
                'finish_reason' => isset($message['tool_calls']) ? 'tool_calls' : 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 5,
                'total_tokens' => 15,
            ],
        ]);
    }
}
