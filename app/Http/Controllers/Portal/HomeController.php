<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function home(Request $request): View
    {
        $tenant = $this->tenant($request);

        return view('portal.home', [
            'tenant' => $tenant,
            'allowedOrigins' => $tenant->allowedOriginsAsText(),
            'newApiKey' => session('new_api_key'),
            'embedSnippet' => $tenant->buildEmbedSnippet(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $tenant = $this->tenant($request);

        $data = $request->validate([
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'allowed_origins' => ['nullable', 'string', 'max:5000'],
            'widget_primary_color' => ['nullable', 'string', 'max:20', 'regex:/^#[0-9A-Fa-f]{3,8}$/'],
            'widget_greeting' => ['nullable', 'string', 'max:500'],
            'widget_accent_color' => ['nullable', 'string', 'max:20', 'regex:/^#[0-9A-Fa-f]{3,8}$/'],
            'widget_name' => ['nullable', 'string', 'max:60'],
            'widget_teaser' => ['nullable', 'string', 'max:200'],
        ]);

        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $settings['allowed_origins'] = Tenant::parseOriginsFromText($data['allowed_origins'] ?? '');
        $color = $data['widget_primary_color'] ?? '';
        $settings['widget_primary_color'] = $color !== '' ? $color : ($settings['widget_primary_color'] ?? '#206294');
        $settings['widget_greeting'] = $data['widget_greeting'] ?? ($settings['widget_greeting'] ?? '');
        $settings = Tenant::applyWidgetSettings($settings, $data);

        $tenant->update([
            'system_prompt' => $data['system_prompt'] ?? null,
            'settings' => $settings,
        ]);

        return redirect()
            ->route('portal.home')
            ->with('success', 'Agente atualizado.');
    }

    public function conversations(Request $request): View
    {
        $tenant = $this->tenant($request);

        $conversations = $tenant->conversations()
            ->withCount('messages')
            ->latest()
            ->paginate(20);

        return view('portal.conversations.index', compact('tenant', 'conversations'));
    }

    public function showConversation(Request $request, string $uuid): View
    {
        $tenant = $this->tenant($request);

        $conversation = Conversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('uuid', $uuid)
            ->with('messages')
            ->firstOrFail();

        return view('portal.conversations.show', compact('tenant', 'conversation'));
    }

    public function rotateApiKey(Request $request): RedirectResponse
    {
        $plainKey = $this->tenant($request)->assignApiKey();

        return redirect()
            ->route('portal.home')
            ->with('success', 'Nova API Key gerada. Copie agora — ela não será exibida novamente.')
            ->with('new_api_key', $plainKey);
    }

    private function tenant(Request $request): Tenant
    {
        /** @var User $user */
        $user = $request->attributes->get('portalUser');

        return $user->tenant;
    }
}
