<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $today = now()->toDateString();

        $stats = [
            'tenants_active' => Tenant::query()->active()->count(),
            'conversations_today' => Conversation::query()->whereDate('created_at', $today)->count(),
            'messages_today' => Message::query()->whereDate('created_at', $today)->count(),
            'tokens_today' => (int) Message::query()->whereDate('created_at', $today)->sum('total_tokens'),
            'conversations_active' => Conversation::query()->active()->count(),
        ];

        $recentConversations = Conversation::query()
            ->with('tenant')
            ->withCount('messages')
            ->latest()
            ->limit(10)
            ->get();

        $tenantUsage = $this->usageThisMonth();

        return view('admin.dashboard', compact('stats', 'recentConversations', 'tenantUsage'));
    }

    /**
     * @return Collection<int, array{tenant: Tenant, conversations: int, messages: int, tokens: int, quota: int|null}>
     */
    private function usageThisMonth(): Collection
    {
        $start = now()->startOfMonth();
        $end = now()->endOfMonth();

        $messages = Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->whereNull('conversations.deleted_at')
            ->whereBetween('messages.created_at', [$start, $end])
            ->groupBy('conversations.tenant_id')
            ->selectRaw('conversations.tenant_id as tenant_id, count(messages.id) as messages_count, coalesce(sum(messages.total_tokens), 0) as tokens')
            ->get()
            ->keyBy('tenant_id');

        $conversations = Conversation::query()
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, count(*) as conversations_count')
            ->pluck('conversations_count', 'tenant_id');

        return Tenant::query()
            ->orderBy('name')
            ->get()
            ->map(function (Tenant $tenant) use ($messages, $conversations) {
                $row = $messages->get($tenant->id);

                return [
                    'tenant' => $tenant,
                    'conversations' => (int) ($conversations[$tenant->id] ?? 0),
                    'messages' => (int) ($row->messages_count ?? 0),
                    'tokens' => (int) ($row->tokens ?? 0),
                    'quota' => $tenant->monthlyTokenQuota(),
                ];
            });
    }
}
