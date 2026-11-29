@extends('admin.layout')

@section('title', 'Conversas')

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
    <h2>Conversas</h2>
</div>

<div class="card">
    @if($conversations->isEmpty())
        <p style="color:#64748b;font-size:.9rem">Nenhuma conversa registrada ainda.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>Origem</th>
                    <th>Status</th>
                    <th>Mensagens</th>
                    <th>Data</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach($conversations as $conversation)
                    <tr>
                        <td>{{ $conversation->source }}</td>
                        <td>{{ $conversation->status }}</td>
                        <td>{{ $conversation->messages_count }}</td>
                        <td>{{ $conversation->created_at->format('d/m/Y H:i') }}</td>
                        <td><a href="{{ route('portal.conversations.show', $conversation->uuid) }}">Ver</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div style="margin-top:1rem">{{ $conversations->links() }}</div>
    @endif
</div>
@endsection
