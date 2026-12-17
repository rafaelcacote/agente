@extends('admin.layout')

@section('title', $tenant->name)

@section('sidebar')
    <h1>{{ $tenant->name }}</h1>
    <nav>
        <a href="{{ route('portal.home') }}" class="{{ request()->routeIs('portal.home') ? 'active' : '' }}">Agente</a>
        <a href="{{ route('portal.conversations.index') }}" class="{{ request()->routeIs('portal.conversations.*') ? 'active' : '' }}">Conversas</a>
    </nav>
    <form action="{{ route('portal.logout') }}" method="POST" class="logout">
        @csrf
        <button type="submit" class="btn btn-secondary btn-sm" style="width:100%">Sair</button>
    </form>
@endsection

@section('content')
<div class="page-header">
    <h2>{{ $tenant->name }}</h2>
</div>

@if($newApiKey)
    <div class="alert alert-warning">
        <strong>Nova API Key (copie agora):</strong><br>
        <code style="word-break:break-all">{{ $newApiKey }}</code>
    </div>
@endif

<div class="card">
    <h3>Agente</h3>
    <form method="POST" action="{{ route('portal.update') }}">
        @csrf
        @method('PUT')

        <div class="form-group">
            <label for="system_prompt">System prompt</label>
            <textarea id="system_prompt" name="system_prompt" rows="10">{{ old('system_prompt', $tenant->system_prompt) }}</textarea>
            @error('system_prompt')<div class="error">{{ $message }}</div>@enderror
        </div>

        <div class="form-group">
            <label for="allowed_origins">Domínios permitidos</label>
            <textarea id="allowed_origins" name="allowed_origins" rows="4">{{ old('allowed_origins', $allowedOrigins) }}</textarea>
            <div class="hint">Uma origem por linha.</div>
            @error('allowed_origins')<div class="error">{{ $message }}</div>@enderror
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="widget_primary_color">Cor do widget</label>
                <input type="text" id="widget_primary_color" name="widget_primary_color" value="{{ old('widget_primary_color', $tenant->settings['widget_primary_color'] ?? '#206294') }}">
                @error('widget_primary_color')<div class="error">{{ $message }}</div>@enderror
            </div>
            <div class="form-group">
                <label for="widget_greeting">Saudação</label>
                <input type="text" id="widget_greeting" name="widget_greeting" value="{{ old('widget_greeting', $tenant->settings['widget_greeting'] ?? '') }}">
                @error('widget_greeting')<div class="error">{{ $message }}</div>@enderror
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="widget_accent_color">Cor de destaque</label>
                <input type="text" id="widget_accent_color" name="widget_accent_color" value="{{ old('widget_accent_color', $tenant->settings['widget_accent_color'] ?? '') }}" placeholder="#D0A830">
                <div class="hint">Cor do botão flutuante e do Enviar.</div>
                @error('widget_accent_color')<div class="error">{{ $message }}</div>@enderror
            </div>
            <div class="form-group">
                <label for="widget_name">Nome do assistente</label>
                <input type="text" id="widget_name" name="widget_name" maxlength="60" value="{{ old('widget_name', $tenant->settings['widget_name'] ?? '') }}" placeholder="Assistente Virtual">
                @error('widget_name')<div class="error">{{ $message }}</div>@enderror
            </div>
        </div>

        <div class="form-group">
            <label for="widget_teaser">Texto do balão</label>
            <input type="text" id="widget_teaser" name="widget_teaser" maxlength="200" value="{{ old('widget_teaser', $tenant->settings['widget_teaser'] ?? '') }}" placeholder="Olá! Faça qualquer pergunta que eu te ajudo.">
            <div class="hint">Balão ao lado do botão do chat. Vazio não mostra balão. Depois de salvar, atualize o código do site com o snippet abaixo.</div>
            @error('widget_teaser')<div class="error">{{ $message }}</div>@enderror
        </div>

        <button type="submit" class="btn btn-primary">Salvar</button>
    </form>
</div>

<div class="card">
    <h3>API Key</h3>
    @if($tenant->hasApiKey())
        <p style="font-size:.9rem;margin-bottom:1rem">Prefixo atual: <code>{{ $tenant->api_key_prefix }}…</code></p>
    @else
        <p style="font-size:.9rem;color:#64748b;margin-bottom:1rem">Nenhuma API Key configurada.</p>
    @endif
    <form method="POST" action="{{ route('portal.api-key') }}" onsubmit="return confirm('Gerar nova chave? A anterior deixará de funcionar.')">
        @csrf
        <button type="submit" class="btn btn-primary btn-sm">Gerar nova chave</button>
    </form>
    @if($newApiKey)
        <pre class="snippet" style="margin-top:1rem">{{ $tenant->buildEmbedSnippet($newApiKey) }}</pre>
    @else
        <pre class="snippet" style="margin-top:1rem">{{ $embedSnippet }}</pre>
    @endif
</div>
@endsection
