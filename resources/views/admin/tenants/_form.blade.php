<div class="form-row">
    <div class="form-group">
        <label for="name">Nome *</label>
        <input type="text" id="name" name="name" value="{{ old('name', $tenant->name) }}" required>
        @error('name')<div class="error">{{ $message }}</div>@enderror
    </div>
    <div class="form-group">
        <label for="slug">Slug *</label>
        <input type="text" id="slug" name="slug" value="{{ old('slug', $tenant->slug) }}" required pattern="[a-zA-Z0-9_-]+">
        <div class="hint">Usado em data-tenant no widget (ex: minha-empresa)</div>
        @error('slug')<div class="error">{{ $message }}</div>@enderror
    </div>
</div>

<div class="form-group form-check">
    <input type="hidden" name="is_active" value="0">
    <input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $tenant->is_active ?? true))>
    <label for="is_active">Tenant ativo</label>
</div>

<div class="form-group">
    <label for="system_prompt">System prompt</label>
    <textarea id="system_prompt" name="system_prompt" rows="10">{{ old('system_prompt', $tenant->system_prompt) }}</textarea>
    <div class="hint">Instrução base do assistente para este cliente. Vazio usa o padrão do .env.</div>
    @error('system_prompt')<div class="error">{{ $message }}</div>@enderror
</div>

<div class="form-group">
    <label for="allowed_origins">Domínios permitidos (CORS)</label>
    <textarea id="allowed_origins" name="allowed_origins" rows="4" placeholder="https://loja.com&#10;https://www.loja.com">{{ old('allowed_origins', $allowedOrigins ?? $tenant->allowedOriginsAsText()) }}</textarea>
    <div class="hint">Uma origem por linha. Vazio = sem restrição de origem.</div>
    @error('allowed_origins')<div class="error">{{ $message }}</div>@enderror
</div>

<div class="form-group">
    <label for="catalog_base_url">URL do site para consultas</label>
    <input type="text" id="catalog_base_url" name="catalog_base_url" value="{{ old('catalog_base_url', data_get($tenant->settings, 'catalog_base_url', '')) }}" placeholder="https://www.exemplo.com.br/pasta">
    <div class="hint">Endereço de onde as APIs são consultadas. Se o sistema está numa pasta, inclua ela: https://amsilotti.com/amsilotti. Os caminhos abaixo são acrescentados depois, como /api/events. Sem ? na URL. No teste local, http://127.0.0.1:5173 ou http://localhost:5173. Vazio desliga as consultas.</div>
    @error('catalog_base_url')<div class="error">{{ $message }}</div>@enderror
</div>

@include('admin.tenants._apis')

<div class="form-group">
    <label for="monthly_token_quota">Cota mensal de tokens</label>
    <input type="number" id="monthly_token_quota" name="monthly_token_quota" min="1" step="1" value="{{ old('monthly_token_quota', $tenant->settings['monthly_token_quota'] ?? '') }}" placeholder="Sem limite">
    <div class="hint">Vazio não limita o cliente. Quando os tokens do mês chegam nesse número, a próxima mensagem não chama a OpenAI.</div>
    @error('monthly_token_quota')<div class="error">{{ $message }}</div>@enderror
</div>

<div class="form-row">
    <div class="form-group">
        <label for="widget_primary_color">Cor do widget</label>
        <input type="text" id="widget_primary_color" name="widget_primary_color" value="{{ old('widget_primary_color', $tenant->settings['widget_primary_color'] ?? '#206294') }}" placeholder="#206294">
        @error('widget_primary_color')<div class="error">{{ $message }}</div>@enderror
    </div>
    <div class="form-group">
        <label for="widget_greeting">Saudação do widget</label>
        <input type="text" id="widget_greeting" name="widget_greeting" value="{{ old('widget_greeting', $tenant->settings['widget_greeting'] ?? '') }}" placeholder="Olá! Como posso ajudar?">
        @error('widget_greeting')<div class="error">{{ $message }}</div>@enderror
    </div>
</div>

<div class="form-row">
    <div class="form-group">
        <label for="widget_accent_color">Cor de destaque</label>
        <input type="text" id="widget_accent_color" name="widget_accent_color" value="{{ old('widget_accent_color', $tenant->settings['widget_accent_color'] ?? '') }}" placeholder="#D0A830">
        <div class="hint">Cor do botão flutuante e do Enviar. Vazio usa o amarelo padrão.</div>
        @error('widget_accent_color')<div class="error">{{ $message }}</div>@enderror
    </div>
    <div class="form-group">
        <label for="widget_name">Nome do assistente</label>
        <input type="text" id="widget_name" name="widget_name" maxlength="60" value="{{ old('widget_name', $tenant->settings['widget_name'] ?? '') }}" placeholder="Assistente Virtual">
        <div class="hint">Aparece no cabeçalho do chat e no balão.</div>
        @error('widget_name')<div class="error">{{ $message }}</div>@enderror
    </div>
</div>

<div class="form-group">
    <label for="widget_teaser">Texto do balão</label>
    <input type="text" id="widget_teaser" name="widget_teaser" maxlength="200" value="{{ old('widget_teaser', $tenant->settings['widget_teaser'] ?? '') }}" placeholder="Olá! Faça qualquer pergunta que eu te ajudo.">
    <div class="hint">Balão ao lado do botão do chat. Vazio não mostra balão. Some por 7 dias quando o visitante o fecha ou abre o chat.</div>
    @error('widget_teaser')<div class="error">{{ $message }}</div>@enderror
</div>

<div class="form-group">
    <input type="hidden" name="widget_cancel_enabled" value="0">
    <label style="display:flex;align-items:center;gap:.5rem;font-weight:normal">
        <input type="checkbox" name="widget_cancel_enabled" value="1" @checked(old('widget_cancel_enabled', $tenant->settings['widget_cancel_enabled'] ?? false))>
        Cancelamento de compra pelo chat
    </label>
    <div class="hint">Só para sites com a API da BuySystem. Acrescenta ao snippet <code>data-cancelamento</code>, <code>data-site-api="/api"</code> e <code>data-login-url="/entrar"</code>; ajuste os dois caminhos se o site usar outros.</div>
    @error('widget_cancel_enabled')<div class="error">{{ $message }}</div>@enderror
</div>
