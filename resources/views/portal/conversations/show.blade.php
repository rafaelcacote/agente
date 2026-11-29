@extends('admin.layout')

@section('title', 'Conversa')

@section('sidebar')
    <h1>{{ $tenant->name }}</h1>
    <nav>
        <a href="{{ route('portal.home') }}">Agente</a>
        <a href="{{ route('portal.conversations.index') }}" class="active">Conversas</a>
    </nav>
    <form action="{{ route('portal.logout') }}" method="POST" class="logout">
        @csrf
        <button type="submit" class="btn btn-secondary btn-sm" style="width:100%">Sair</button>
    </form>
@endsection

@section('content')
<div class="page-header">
    <h2>Conversa</h2>
    <a href="{{ route('portal.conversations.index') }}" class="btn btn-secondary btn-sm">Voltar</a>
</div>

<div class="card">
    <table>
        <tr><th style="width:140px">UUID</th><td><code>{{ $conversation->uuid }}</code></td></tr>
        <tr><th>Origem</th><td>{{ $conversation->source }}</td></tr>
        <tr><th>Status</th><td>{{ $conversation->status }}</td></tr>
        <tr><th>Criada em</th><td>{{ $conversation->created_at->format('d/m/Y H:i') }}</td></tr>
    </table>
</div>

<div class="card">
    <h3>Mensagens</h3>
    @forelse($conversation->messages as $message)
        <div class="msg {{ $message->isFromUser() ? 'msg-user' : 'msg-assistant' }}">
            {{ $message->content }}
            <div class="msg-meta">{{ $message->role }} · {{ $message->created_at->format('d/m/Y H:i') }}</div>
        </div>
    @empty
        <p style="color:#64748b;font-size:.9rem">Sem mensagens.</p>
    @endforelse
</div>
@endsection
