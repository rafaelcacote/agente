<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WidgetSnippetTest extends TestCase
{
    use RefreshDatabase;

    public function test_snippet_leaves_out_optional_attributes_when_empty(): void
    {
        $tenant = new Tenant(['slug' => 'loja', 'settings' => []]);

        $snippet = $tenant->buildEmbedSnippet('ag_test');

        $this->assertStringContainsString('data-tenant="loja"', $snippet);
        $this->assertStringContainsString('data-greeting="Olá! Como posso ajudar?"', $snippet);
        $this->assertStringContainsString('data-api-key="ag_test"', $snippet);
        $this->assertStringNotContainsString('data-accent-color', $snippet);
        $this->assertStringNotContainsString('data-name', $snippet);
        $this->assertStringNotContainsString('data-teaser', $snippet);
        $this->assertStringNotContainsString('data-cancelamento', $snippet);
    }

    public function test_snippet_includes_the_widget_settings(): void
    {
        $tenant = new Tenant(['slug' => 'mirante', 'settings' => [
            'widget_primary_color' => '#112233',
            'widget_accent_color' => '#D0A830',
            'widget_greeting' => 'Oi!',
            'widget_name' => 'Mirantinho',
            'widget_teaser' => 'Pergunte sobre "eventos" & vagas',
            'widget_cancel_enabled' => true,
        ]]);

        $snippet = $tenant->buildEmbedSnippet();

        $this->assertStringContainsString('data-primary-color="#112233"', $snippet);
        $this->assertStringContainsString('data-accent-color="#D0A830"', $snippet);
        $this->assertStringContainsString('data-name="Mirantinho"', $snippet);
        $this->assertStringContainsString('data-teaser="Pergunte sobre &quot;eventos&quot; &amp; vagas"', $snippet);
        $this->assertStringContainsString('data-cancelamento="true"', $snippet);
        $this->assertStringContainsString('data-site-api="/api"', $snippet);
        $this->assertStringContainsString('data-login-url="/entrar"', $snippet);
        $this->assertStringContainsString('data-api-key="SUA_API_KEY_AQUI"', $snippet);
    }

    public function test_admin_saves_and_clears_the_widget_fields(): void
    {
        User::factory()->create([
            'email' => 'admin@test.local',
            'password' => 'secret-test-password',
            'is_admin' => true,
        ]);
        $this->post('/admin/login', ['email' => 'admin@test.local', 'password' => 'secret-test-password']);

        $tenant = Tenant::create(['name' => 'Mirante', 'slug' => 'mirante', 'is_active' => true, 'settings' => []]);
        $form = ['name' => 'Mirante', 'slug' => 'mirante', 'is_active' => '1'];

        $this->put('/admin/tenants/'.$tenant->id, $form + [
            'widget_accent_color' => '#D0A830',
            'widget_name' => 'Mirantinho',
            'widget_teaser' => 'Faça sua pergunta!',
            'widget_cancel_enabled' => '1',
        ])->assertRedirect();

        $tenant->refresh();
        $this->assertSame('#D0A830', $tenant->settings['widget_accent_color']);
        $this->assertSame('Mirantinho', $tenant->settings['widget_name']);
        $this->assertSame('Faça sua pergunta!', $tenant->settings['widget_teaser']);
        $this->assertTrue($tenant->widgetCancelEnabled());

        $this->get('/admin/tenants/'.$tenant->id.'/edit')
            ->assertOk()
            ->assertSee('data-teaser=&quot;Faça sua pergunta!&quot;', false);

        // Um formulário que não manda os campos do widget não apaga o que estava salvo.
        $this->put('/admin/tenants/'.$tenant->id, $form)->assertRedirect();
        $this->assertSame('Mirantinho', $tenant->refresh()->settings['widget_name']);

        $this->put('/admin/tenants/'.$tenant->id, $form + [
            'widget_accent_color' => '',
            'widget_name' => '',
            'widget_teaser' => '',
            'widget_cancel_enabled' => '0',
        ])->assertRedirect();

        $tenant->refresh();
        $this->assertArrayNotHasKey('widget_accent_color', $tenant->settings);
        $this->assertArrayNotHasKey('widget_name', $tenant->settings);
        $this->assertArrayNotHasKey('widget_teaser', $tenant->settings);
        $this->assertFalse($tenant->widgetCancelEnabled());
    }

    public function test_portal_user_saves_the_widget_fields(): void
    {
        $tenant = Tenant::create(['name' => 'Mirante', 'slug' => 'mirante', 'is_active' => true, 'settings' => []]);
        $tenant->users()->create([
            'name' => 'Cliente',
            'email' => 'cliente@mirante.test',
            'password' => 'senha-cliente',
        ]);
        $this->post('/portal/login', ['email' => 'cliente@mirante.test', 'password' => 'senha-cliente']);

        $this->put('/portal', [
            'widget_name' => 'Mirantinho',
            'widget_teaser' => 'Faça sua pergunta!',
            'widget_accent_color' => '#D0A830',
        ])->assertRedirect(route('portal.home'));

        $tenant->refresh();
        $this->assertSame('Mirantinho', $tenant->settings['widget_name']);
        $this->assertSame('Faça sua pergunta!', $tenant->settings['widget_teaser']);
        $this->assertSame('#D0A830', $tenant->settings['widget_accent_color']);

        $this->get('/portal')->assertOk()->assertSee('data-name=&quot;Mirantinho&quot;', false);
    }
}
