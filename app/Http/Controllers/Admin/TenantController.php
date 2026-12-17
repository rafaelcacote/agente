<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreTenantRequest;
use App\Http\Requests\Admin\UpdateTenantRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CatalogApis;
use App\Support\CatalogBaseUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantController extends Controller
{
    public function index(): View
    {
        $tenants = Tenant::query()
            ->withCount('conversations')
            ->orderBy('name')
            ->paginate(15);

        return view('admin.tenants.index', compact('tenants'));
    }

    public function create(): View
    {
        return view('admin.tenants.create', ['tenant' => new Tenant]);
    }

    public function store(StoreTenantRequest $request): RedirectResponse
    {
        $tenant = Tenant::create($this->tenantAttributes($request, null));

        return redirect()
            ->route('admin.tenants.edit', $tenant)
            ->with('success', 'Tenant criado com sucesso. Gere uma API Key para integrar o widget.');
    }

    public function edit(Tenant $tenant): View
    {
        return view('admin.tenants.edit', [
            'tenant' => $tenant,
            'portalUser' => $tenant->users()->first(),
            'allowedOrigins' => $tenant->allowedOriginsAsText(),
            'embedSnippet' => $tenant->buildEmbedSnippet(),
            'newApiKey' => session('new_api_key'),
        ]);
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant): RedirectResponse
    {
        $tenant->update($this->tenantAttributes($request, $tenant));

        return redirect()
            ->route('admin.tenants.edit', $tenant)
            ->with('success', 'Tenant atualizado.');
    }

    public function destroy(Tenant $tenant): RedirectResponse
    {
        if ($tenant->conversations()->exists()) {
            return back()->with('error', 'Não é possível excluir um tenant com conversas. Desative-o em vez disso.');
        }

        $tenant->delete();

        return redirect()
            ->route('admin.tenants.index')
            ->with('success', 'Tenant excluído.');
    }

    public function savePortalUser(Request $request, Tenant $tenant): RedirectResponse
    {
        $existing = $tenant->users()->first();

        $data = $request->validate([
            'portal_name' => ['required', 'string', 'max:150'],
            'portal_email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($existing?->id),
            ],
            'portal_password' => [$existing ? 'nullable' : 'required', 'string', 'min:8', 'max:255'],
        ]);

        if ($existing instanceof User) {
            $existing->name = $data['portal_name'];
            $existing->email = $data['portal_email'];

            if (filled($data['portal_password'] ?? null)) {
                $existing->password = $data['portal_password'];
            }

            $existing->save();
        } else {
            $tenant->users()->create([
                'name' => $data['portal_name'],
                'email' => $data['portal_email'],
                'password' => $data['portal_password'],
            ]);
        }

        return redirect()
            ->route('admin.tenants.edit', $tenant)
            ->with('success', 'Acesso do cliente salvo. O login fica em /portal/login.');
    }

    public function rotateApiKey(Tenant $tenant): RedirectResponse
    {
        $plainKey = $tenant->assignApiKey();

        return redirect()
            ->route('admin.tenants.edit', $tenant)
            ->with('success', 'Nova API Key gerada. Copie agora — ela não será exibida novamente.')
            ->with('new_api_key', $plainKey);
    }

    public function revokeApiKey(Tenant $tenant): RedirectResponse
    {
        $tenant->forceFill([
            'api_key_hash' => null,
            'api_key_prefix' => null,
        ])->save();

        return redirect()
            ->route('admin.tenants.edit', $tenant)
            ->with('success', 'API Key revogada.');
    }

    /** @return array<string, mixed> */
    private function tenantAttributes(StoreTenantRequest|UpdateTenantRequest $request, ?Tenant $existing): array
    {
        $settings = is_array($existing?->settings) ? $existing->settings : [];

        $settings['allowed_origins'] = Tenant::parseOriginsFromText($request->input('allowed_origins', ''));

        if ($request->filled('widget_primary_color')) {
            $settings['widget_primary_color'] = $request->input('widget_primary_color');
        }

        if ($request->filled('widget_greeting')) {
            $settings['widget_greeting'] = $request->input('widget_greeting');
        }

        // only() deixa de fora o campo que não veio, e aí a setting atual fica como está.
        $settings = Tenant::applyWidgetSettings(
            $settings,
            $request->only(['widget_accent_color', 'widget_name', 'widget_teaser']),
        );

        if ($request->exists('widget_cancel_enabled')) {
            $settings['widget_cancel_enabled'] = $request->boolean('widget_cancel_enabled');
        }

        if ($request->filled('monthly_token_quota')) {
            $settings['monthly_token_quota'] = (int) $request->input('monthly_token_quota');
        } else {
            unset($settings['monthly_token_quota']);
        }

        $catalogBaseUrl = CatalogBaseUrl::normalize($request->input('catalog_base_url'));

        if ($catalogBaseUrl === null) {
            unset($settings['catalog_base_url']);
        } else {
            $settings['catalog_base_url'] = $catalogBaseUrl;
        }

        if ($request->exists('catalog_token')) {
            $token = CatalogApis::token(is_string($request->input('catalog_token')) ? $request->input('catalog_token') : null);

            if ($token === null) {
                unset($settings['catalog_token']);
            } else {
                $settings['catalog_token'] = $token;
            }
        }

        if ($request->boolean('catalog_apis_present') || $request->exists('catalog_apis')) {
            $apis = $request->input('catalog_apis_normalized', []);

            if (! is_array($apis) || $apis === []) {
                unset($settings['catalog_apis']);
            } else {
                $settings['catalog_apis'] = array_values($apis);
            }
        }

        return [
            'name' => $request->string('name')->trim()->value(),
            'slug' => $request->string('slug')->trim()->value(),
            'is_active' => $request->boolean('is_active'),
            'system_prompt' => $request->input('system_prompt'),
            'settings' => $settings,
        ];
    }
}
