@extends('admin.layout')

@section('title', 'Editar tenant')

@section('content')
<div class="page-header">
    <h2>{{ $tenant->name }}</h2>
    <a href="{{ route('admin.tenants.index') }}" class="btn btn-secondary">Voltar</a>
</div>

@if($newApiKey)
    <div class="alert alert-warning">
        <strong>Nova API Key (copie agora):</strong><br>
        <code style="word-break:break-all">{{ $newApiKey }}</code>
    </div>
@endif

<div class="card">
    <h3>Configuração</h3>
    <form method="POST" action="{{ route('admin.tenants.update', $tenant) }}">
        @csrf
        @method('PUT')
        @include('admin.tenants._form', ['allowedOrigins' => $allowedOrigins])
        <button type="submit" class="btn btn-primary">Salvar</button>
    </form>
</div>

<div class="card">
    <h3>Acesso do cliente</h3>
    <p style="font-size:.85rem;color:#64748b;margin-bottom:1rem">
        Este login entra em <a href="{{ route('portal.login') }}">/portal/login</a> e só vê este agente. A cota mensal continua só no painel interno.
    </p>
    <form method="POST" action="{{ route('admin.tenants.portal-user', $tenant) }}">
        @csrf
        <div class="form-row">
            <div class="form-group">
                <label for="portal_name">Nome</label>
                <input type="text" id="portal_name" name="portal_name" value="{{ old('portal_name', $portalUser->name ?? $tenant->name) }}" required>
                @error('portal_name')<div class="error">{{ $message }}</div>@enderror
            </div>
            <div class="form-group">
                <label for="portal_email">E-mail</label>
                <input type="email" id="portal_email" name="portal_email" value="{{ old('portal_email', $portalUser->email ?? '') }}" required>
                @error('portal_email')<div class="error">{{ $message }}</div>@enderror
            </div>
        </div>
        <div class="form-group">
            <label for="portal_password">Senha</label>
            <input type="password" id="portal_password" name="portal_password" @unless($portalUser) required @endunless autocomplete="new-password">
            <div class="hint">{{ $portalUser ? 'Deixe em branco para manter a senha atual.' : 'Mínimo de 8 caracteres.' }}</div>
            @error('portal_password')<div class="error">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Salvar acesso</button>
    </form>
</div>

<div class="card">
    <h3>API Key</h3>
    @if($tenant->hasApiKey())
        <p style="font-size:.9rem;margin-bottom:1rem">
            Prefixo atual: <code>{{ $tenant->api_key_prefix }}…</code>
        </p>
        <div class="actions">
            <form method="POST" action="{{ route('admin.tenants.api-key', $tenant) }}" onsubmit="return confirm('Gerar nova chave? A anterior deixará de funcionar.')">
                @csrf
                <button type="submit" class="btn btn-primary btn-sm">Rotacionar chave</button>
            </form>
            <form method="POST" action="{{ route('admin.tenants.api-key.revoke', $tenant) }}" onsubmit="return confirm('Revogar a API Key? O widget parará de funcionar.')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger btn-sm">Revogar</button>
            </form>
        </div>
    @else
        <p style="font-size:.9rem;color:#64748b;margin-bottom:1rem">Nenhuma API Key configurada.</p>
        <form method="POST" action="{{ route('admin.tenants.api-key', $tenant) }}">
            @csrf
            <button type="submit" class="btn btn-primary btn-sm">Gerar API Key</button>
        </form>
    @endif
</div>

<div class="card">
    <h3>Snippet de integração</h3>
    <p style="font-size:.85rem;color:#64748b;margin-bottom:.75rem">
        Cole no HTML do site do cliente. Substitua <code>SUA_API_KEY_AQUI</code> pela chave gerada acima.
    </p>
    <pre class="snippet" id="embed-snippet">{{ $newApiKey ? $tenant->buildEmbedSnippet($newApiKey) : $embedSnippet }}</pre>
    <button type="button" class="btn btn-secondary btn-sm" style="margin-top:.75rem" onclick="navigator.clipboard.writeText(document.getElementById('embed-snippet').textContent)">Copiar snippet</button>
    <p style="font-size:.85rem;color:#64748b;margin-top:.75rem">
        O snippet sai dos campos do widget acima: cor de destaque, nome do assistente e texto do balão só entram quando preenchidos.
        @unless($tenant->widgetCancelEnabled())
            O cancelamento de compra pelo chat está desligado; marque a opção no formulário para incluir os atributos dele.
        @endunless
        Ao mudar um desses campos, cole o snippet novo no site.
    </p>
</div>

@if(!$tenant->conversations()->exists())
    <div class="card">
        <form method="POST" action="{{ route('admin.tenants.destroy', $tenant) }}" onsubmit="return confirm('Excluir este tenant permanentemente?')">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-danger btn-sm">Excluir tenant</button>
        </form>
    </div>
@endif
@endsection
