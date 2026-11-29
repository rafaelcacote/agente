<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_health_check_reports_ok_when_database_responds(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_health_check_fails_when_database_does_not_respond(): void
    {
        config([
            'app.debug' => false,
            'database.connections.sqlite.database' => '/tmp/agente-health-missing.sqlite',
        ]);

        DB::purge('sqlite');

        $this->get('/up')->assertServerError();
    }

    public function test_embed_snippet_uses_the_public_app_url(): void
    {
        config(['app.url' => 'https://agente.exemplo.com']);

        $tenant = new Tenant([
            'slug' => 'loja',
            'settings' => [],
        ]);

        $snippet = $tenant->buildEmbedSnippet('ag_test');

        $this->assertStringContainsString(
            'src="https://agente.exemplo.com/widget/agente.js"',
            $snippet,
        );
    }
}
