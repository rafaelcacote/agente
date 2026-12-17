/**
 * Agente — Widget de chat embeddable
 *
 * Uso:
 *   <script
 *     src="https://seu-dominio.com/widget/agente.js"
 *     data-tenant="minha-empresa"
 *     data-position="bottom-right"
 *     data-primary-color="#206294"
 *     data-accent-color="#D0A830"
 *     data-greeting="Olá! Como posso ajudar?"
 *     data-name="Assistente Virtual"
 *     data-teaser="Olá! Sou o assistente virtual. Faça sua pergunta!"
 *     data-api-key="ag_sua_chave_aqui"
 *     async
 *   ></script>
 *
 * data-name aparece no cabeçalho do chat. data-teaser é opcional: mostra um balão ao
 * lado do botão chamando o visitante. Quem fecha o balão ou abre o chat não o vê de
 * novo por 7 dias.
 *
 * Cancelamento de compra pelo chat (opcional, só em sites com a API da BuySystem):
 *   data-cancelamento="true"   liga o fluxo
 *   data-site-api="/api"       API do próprio site, chamada com a sessão do visitante
 *   data-login-url="/entrar"   página de login do site
 */
(function () {
    'use strict';

    var SCRIPT = document.currentScript;
    if (!SCRIPT) {
        var scripts = document.getElementsByTagName('script');
        for (var i = scripts.length - 1; i >= 0; i--) {
            if (scripts[i].src && scripts[i].src.indexOf('agente.js') !== -1) {
                SCRIPT = scripts[i];
                break;
            }
        }
    }

    if (!SCRIPT) {
        console.error('[Agente] Script tag não encontrado.');
        return;
    }

    var config = parseConfig(SCRIPT);
    if (!config.tenant) {
        console.error('[Agente] Atributo data-tenant é obrigatório.');
        return;
    }

    var storageKey = 'agente_conversation_' + config.tenant;
    var conversationUuid = localStorage.getItem(storageKey) || null;
    var isOpen = false;
    var isLoading = false;
    var historyLoaded = false;

    var host = document.createElement('div');
    host.id = 'agente-widget-host';
    host.setAttribute('aria-live', 'polite');
    document.body.appendChild(host);

    var shadow = host.attachShadow({ mode: 'open' });
    shadow.innerHTML = buildTemplate(config);

    var els = {
        launcher: shadow.getElementById('agente-launcher'),
        panel: shadow.getElementById('agente-panel'),
        closeBtn: shadow.getElementById('agente-close'),
        messages: shadow.getElementById('agente-messages'),
        emptyState: shadow.getElementById('agente-empty'),
        emptyText: shadow.getElementById('agente-empty-text'),
        input: shadow.getElementById('agente-input'),
        sendBtn: shadow.getElementById('agente-send'),
        newChatBtn: shadow.getElementById('agente-new-chat'),
        teaser: shadow.getElementById('agente-teaser'),
        teaserClose: shadow.getElementById('agente-teaser-close'),
    };

    var teaserKey = 'agente_teaser_visto_' + config.tenant;
    var TEASER_PAUSA_MS = 7 * 24 * 60 * 60 * 1000;

    bindEvents();
    updateLauncherLabel();
    scheduleTeaser();

    // -------------------------------------------------------------------------
    // Config
    // -------------------------------------------------------------------------

    function parseConfig(script) {
        var tenant = script.getAttribute('data-tenant') || '';
        var apiUrl = script.getAttribute('data-api-url') || '';
        var position = script.getAttribute('data-position') || 'bottom-right';
        var primaryColor = cssColor(script.getAttribute('data-primary-color'), '#206294', true);
        var accentColor = cssColor(script.getAttribute('data-accent-color'), '#D0A830', false);
        var greeting = script.getAttribute('data-greeting') || 'Olá! Envie uma mensagem para iniciar.';
        var apiKey = script.getAttribute('data-api-key') || '';
        var name = (script.getAttribute('data-name') || '').trim() || 'Assistente Virtual';
        var teaser = (script.getAttribute('data-teaser') || '').trim();

        if (!apiUrl) {
            try {
                var origin = new URL(script.src).origin;
                apiUrl = origin + '/api/chat/message';
            } catch (e) {
                apiUrl = '/api/chat/message';
            }
        }

        var historyUrl = apiUrl.replace(/\/message\/?$/, '');

        return {
            tenant: tenant.trim(),
            apiUrl: apiUrl,
            historyUrl: historyUrl,
            apiKey: apiKey.trim(),
            position: position === 'bottom-left' ? 'bottom-left' : 'bottom-right',
            primaryColor: primaryColor,
            accentColor: accentColor,
            greeting: greeting,
            name: name,
            teaser: teaser,
            cancelEnabled: script.getAttribute('data-cancelamento') === 'true',
            siteApi: (script.getAttribute('data-site-api') || '/api').replace(/\/$/, ''),
            loginUrl: script.getAttribute('data-login-url') || '/entrar',
        };
    }

    function cssColor(value, fallback, remapLegacy) {
        var color = (value || '').trim();
        if (!/^#([0-9a-fA-F]{3,8})$/.test(color)) {
            return fallback;
        }
        if (remapLegacy && color.toLowerCase() === '#1a1a2e') {
            return fallback;
        }
        return color;
    }

    function buildHeaders() {
        var headers = {
            'Accept': 'application/json',
            'X-Tenant-Slug': config.tenant,
        };

        if (config.apiKey) {
            headers['X-Agent-Key'] = config.apiKey;
        }

        return headers;
    }

    // -------------------------------------------------------------------------
    // Template + estilos (isolados no Shadow DOM)
    // -------------------------------------------------------------------------

    function buildTemplate(cfg) {
        var align = cfg.position === 'bottom-left' ? 'left: 20px; right: auto;' : 'right: 20px; left: auto;';
        var teaserAlign = cfg.position === 'bottom-left' ? 'left: 92px; right: auto;' : 'right: 92px; left: auto;';

        var chatIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H6l-2 2V4h16v12z"/></svg>';

        return (
            '<style>' +
            ':host, * { box-sizing: border-box; }' +
            // O widget só tem cores claras: sem isto, um site em tema escuro escurece os campos.
            ':host { color-scheme: light; }' +
            '#agente-root { font-family: "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 14px; line-height: 1.45; color: #16324f; }' +
            '#agente-launcher {' +
            '  position: fixed; bottom: 20px; ' + align +
            '  width: 60px; height: 60px; border-radius: 50%; border: none; cursor: pointer;' +
            '  background: ' + cfg.accentColor + '; color: #133f6c; box-shadow: 0 8px 22px rgba(19,63,108,.28);' +
            '  display: flex; align-items: center; justify-content: center; z-index: 2147483000;' +
            '  transition: transform .2s, box-shadow .2s;' +
            '}' +
            '#agente-launcher:hover { transform: scale(1.05); box-shadow: 0 10px 26px rgba(19,63,108,.34); }' +
            '#agente-launcher svg { width: 28px; height: 28px; fill: currentColor; }' +
            '#agente-teaser {' +
            '  position: fixed; bottom: 30px; ' + teaserAlign +
            '  max-width: 260px; background: #fff; color: #1c3348; border-radius: 16px;' +
            '  border: 1px solid #e4ebf1; box-shadow: 0 10px 28px rgba(19,63,108,.2);' +
            '  padding: 12px 34px 12px 14px; z-index: 2147483000; cursor: pointer;' +
            '  font-size: 13px; line-height: 1.45; display: none;' +
            '}' +
            '#agente-teaser.show { display: block; animation: agente-teaser-in .35s ease-out; }' +
            '#agente-teaser strong { display: block; font-size: 14px; color: ' + cfg.primaryColor + '; margin-bottom: 2px; }' +
            '#agente-teaser-close {' +
            '  position: absolute; top: 6px; right: 6px; width: 24px; height: 24px; border-radius: 999px;' +
            '  border: none; background: transparent; color: #7d8c9a; cursor: pointer; font-size: 16px; line-height: 1;' +
            '}' +
            '#agente-teaser-close:hover { background: #f3f5f7; color: #1c3348; }' +
            '#agente-teaser:focus-visible, #agente-teaser-close:focus-visible { outline: 2px solid ' + cfg.primaryColor + '; outline-offset: 2px; }' +
            '@keyframes agente-teaser-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }' +
            '@media (prefers-reduced-motion: reduce) { #agente-teaser.show { animation: none; } }' +
            '#agente-panel {' +
            '  position: fixed; bottom: 96px; ' + align +
            '  width: 380px; max-width: calc(100vw - 40px); height: 540px; max-height: calc(100vh - 130px);' +
            '  background: #fff; border-radius: 22px; border: 1px solid rgba(19,63,108,.06);' +
            '  box-shadow: 0 16px 40px rgba(19,63,108,.18);' +
            '  display: none; flex-direction: column; overflow: hidden; z-index: 2147483001;' +
            '}' +
            '#agente-panel.open { display: flex; }' +
            '#agente-header {' +
            '  background: ' + cfg.primaryColor + '; color: #fff; padding: 16px 16px 14px;' +
            '  display: flex; align-items: center; justify-content: space-between; gap: 8px;' +
            '  border-bottom: 3px solid ' + cfg.accentColor + ';' +
            '}' +
            '#agente-header h2 { margin: 0; font-size: 16px; font-weight: 700; letter-spacing: -.01em; }' +
            '#agente-header p { margin: 3px 0 0; font-size: 12px; font-weight: 500; opacity: .88; }' +
            '#agente-header-actions { display: flex; gap: 6px; }' +
            '#agente-header-actions button {' +
            '  background: rgba(255,255,255,.16); border: none; color: #fff; cursor: pointer;' +
            '  width: 32px; height: 32px; border-radius: 999px; font-size: 16px; line-height: 1;' +
            '}' +
            '#agente-header-actions button:hover { background: rgba(255,255,255,.28); }' +
            '#agente-messages { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 10px; background: #f3f5f7; }' +
            '#agente-empty { margin: auto; display: flex; flex-direction: column; align-items: center; gap: 12px; text-align: center; padding: 24px 12px; }' +
            '.agente-empty-mark {' +
            '  width: 46px; height: 46px; border-radius: 50%; background: ' + cfg.accentColor + '; color: #133f6c;' +
            '  display: flex; align-items: center; justify-content: center; box-shadow: 0 6px 16px rgba(208,168,48,.35);' +
            '}' +
            '.agente-empty-mark svg { width: 22px; height: 22px; fill: currentColor; }' +
            '#agente-empty p { margin: 0; max-width: 250px; font-size: 14px; font-weight: 600; line-height: 1.5; color: #1c3d5a; }' +
            '.agente-msg { display: flex; flex-direction: column; max-width: 85%; gap: 4px; animation: agente-fade .2s ease; }' +
            '@keyframes agente-fade { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }' +
            '.agente-msg.user { align-self: flex-end; align-items: flex-end; }' +
            '.agente-msg.assistant { align-self: flex-start; align-items: flex-start; }' +
            '.agente-bubble { padding: 10px 14px; border-radius: 18px; word-break: break-word; white-space: pre-wrap; }' +
            '.agente-msg.user .agente-bubble { background: ' + cfg.primaryColor + '; color: #fff; border-bottom-right-radius: 6px; }' +
            '.agente-msg.assistant .agente-bubble { background: #fff; color: #1c3348; border: 1px solid #e4ebf1; border-bottom-left-radius: 6px; box-shadow: 0 1px 2px rgba(19,63,108,.05); }' +
            '.agente-bubble a { color: ' + cfg.primaryColor + '; font-weight: 600; text-decoration: underline; text-underline-offset: 2px; overflow-wrap: anywhere; }' +
            '.agente-bubble a:hover { text-decoration-thickness: 2px; }' +
            '.agente-meta { font-size: 10px; color: #7d8c9a; padding: 0 6px; }' +
            '.agente-typing { align-self: flex-start; display: flex; gap: 4px; padding: 12px 14px; background: #fff; border: 1px solid #e4ebf1; border-radius: 18px; border-bottom-left-radius: 6px; }' +
            '.agente-typing span { width: 6px; height: 6px; border-radius: 50%; background: #8ea0b0; animation: agente-bounce 1.2s infinite ease-in-out; }' +
            '.agente-typing span:nth-child(2) { animation-delay: .2s; }' +
            '.agente-typing span:nth-child(3) { animation-delay: .4s; }' +
            '@keyframes agente-bounce { 0%,60%,100% { transform: translateY(0); } 30% { transform: translateY(-5px); } }' +
            '.agente-card { align-self: stretch; background: #fff; color: #1c3348; border: 1px solid #d5dee6; border-radius: 14px; padding: 14px; display: flex; flex-direction: column; gap: 10px; }' +
            '.agente-card h3 { margin: 0; font-size: 14px; font-weight: 700; }' +
            '.agente-card p { margin: 0; font-size: 13px; }' +
            '.agente-card a { color: ' + cfg.primaryColor + '; font-weight: 600; }' +
            '.agente-card label { font-size: 13px; font-weight: 600; }' +
            '.agente-card textarea { width: 100%; border: 1px solid #b9c6d1; border-radius: 10px; padding: 9px 11px; font: inherit; font-size: 14px; color: #16324f; background: #fff; resize: vertical; }' +
            '.agente-card .agente-check { display: flex; gap: 8px; align-items: flex-start; font-weight: 400; }' +
            '.agente-card .agente-check input { margin: 2px 0 0; width: 16px; height: 16px; flex-shrink: 0; }' +
            '.agente-purchase { display: block; width: 100%; text-align: left; font: inherit; color: inherit; background: #f7f9fb; border: 1px solid #d5dee6; border-radius: 10px; padding: 10px 12px; }' +
            'button.agente-purchase { cursor: pointer; }' +
            'button.agente-purchase:hover { border-color: ' + cfg.primaryColor + '; background: #fff; }' +
            '.agente-purchase strong, .agente-purchase span { display: block; }' +
            '.agente-purchase span { font-size: 12px; color: #56687a; margin-top: 2px; }' +
            '.agente-card .agente-warning { background: #fff6dd; color: #614700; border-radius: 10px; padding: 10px 12px; }' +
            '.agente-card .agente-problem { color: #9f2d2d; font-weight: 600; }' +
            '.agente-actions { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }' +
            '.agente-btn { font: inherit; font-size: 13px; font-weight: 700; border-radius: 999px; padding: 9px 16px; cursor: pointer; border: 1px solid #b9c6d1; background: #fff; color: #1c3348; }' +
            '.agente-btn.danger { background: #a52a2a; border-color: #a52a2a; color: #fff; }' +
            '.agente-btn:disabled { opacity: .5; cursor: not-allowed; }' +
            '.agente-card :focus-visible { outline: 2px solid ' + cfg.primaryColor + '; outline-offset: 2px; }' +
            '.agente-error { align-self: center; background: #fde8e8; color: #9f2d2d; border-radius: 999px; padding: 8px 14px; font-size: 12px; text-align: center; max-width: 95%; }' +
            '#agente-footer { border-top: 1px solid #e6edf2; padding: 12px; display: flex; gap: 8px; align-items: flex-end; background: #fff; }' +
            '#agente-input { flex: 1; resize: none; border: 1px solid #d5dee6; border-radius: 999px; padding: 10px 16px; font-family: inherit; font-size: 14px; color: #16324f; background: #f7f9fb; max-height: 100px; outline: none; }' +
            '#agente-input:focus { border-color: ' + cfg.primaryColor + '; background: #fff; }' +
            '#agente-input:disabled { background: #eef2f5; }' +
            '#agente-send { background: ' + cfg.accentColor + '; color: #133f6c; border: none; border-radius: 999px; padding: 10px 18px; cursor: pointer; font-size: 13px; font-weight: 700; flex-shrink: 0; }' +
            '#agente-send:hover { filter: brightness(1.05); }' +
            '#agente-send:disabled { opacity: .55; cursor: not-allowed; }' +
            '@media (max-width: 480px) {' +
            '  #agente-panel { width: calc(100vw - 24px); bottom: 88px; left: 12px !important; right: 12px !important; height: 70vh; border-radius: 18px; }' +
            '  #agente-launcher { bottom: 16px; right: 16px !important; left: auto !important; }' +
            '  #agente-teaser { bottom: 22px; right: 86px !important; left: 12px !important; max-width: none; margin-left: auto; width: fit-content; }' +
            '}' +
            '</style>' +
            '<div id="agente-root">' +
            '  <button id="agente-launcher" type="button" aria-label="Abrir chat" title="Abrir chat">' +
            chatIcon +
            '  </button>' +
            (cfg.teaser
                ? '  <div id="agente-teaser" role="button" tabindex="0" aria-label="Abrir chat: ' + escapeHtml(cfg.teaser) + '">' +
                  '    <strong>' + escapeHtml(cfg.name) + '</strong>' + escapeHtml(cfg.teaser) +
                  '    <button id="agente-teaser-close" type="button" aria-label="Fechar aviso" title="Fechar">×</button>' +
                  '  </div>'
                : '') +
            '  <div id="agente-panel" role="dialog" aria-label="Chat com assistente">' +
            '    <div id="agente-header">' +
            '      <div><h2>' + escapeHtml(cfg.name) + '</h2><p>Estamos online</p></div>' +
            '      <div id="agente-header-actions">' +
            '        <button id="agente-new-chat" type="button" title="Nova conversa" aria-label="Nova conversa">↺</button>' +
            '        <button id="agente-close" type="button" title="Fechar" aria-label="Fechar">×</button>' +
            '      </div>' +
            '    </div>' +
            '    <div id="agente-messages">' +
            '      <div id="agente-empty">' +
            '        <div class="agente-empty-mark" aria-hidden="true">' + chatIcon + '</div>' +
            '        <p id="agente-empty-text">' + escapeHtml(cfg.greeting) + '</p>' +
            '      </div>' +
            '    </div>' +
            '    <div id="agente-footer">' +
            '      <textarea id="agente-input" rows="1" placeholder="Digite sua mensagem..." maxlength="4000"></textarea>' +
            '      <button id="agente-send" type="button">Enviar</button>' +
            '    </div>' +
            '  </div>' +
            '</div>'
        );
    }

    // -------------------------------------------------------------------------
    // Eventos
    // -------------------------------------------------------------------------

    function bindEvents() {
        els.launcher.addEventListener('click', togglePanel);
        els.closeBtn.addEventListener('click', closePanel);
        els.sendBtn.addEventListener('click', sendMessage);
        els.newChatBtn.addEventListener('click', startNewConversation);

        els.input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
            }
        });

        els.input.addEventListener('input', resizeInput);

        if (els.teaser) {
            els.teaser.addEventListener('click', function () {
                if (!isOpen) togglePanel();
            });
            els.teaser.addEventListener('keydown', function (e) {
                if ((e.key === 'Enter' || e.key === ' ') && e.target === els.teaser) {
                    e.preventDefault();
                    if (!isOpen) togglePanel();
                }
            });
            els.teaserClose.addEventListener('click', function (e) {
                e.stopPropagation();
                dismissTeaser();
            });
        }
    }

    // O balão aparece alguns segundos depois de a página carregar, para não competir com o site.
    function scheduleTeaser() {
        if (!els.teaser) return;

        var vistoEm = 0;
        try {
            vistoEm = parseInt(localStorage.getItem(teaserKey) || '0', 10) || 0;
        } catch (e) {}

        if (Date.now() - vistoEm < TEASER_PAUSA_MS) return;

        setTimeout(function () {
            if (!isOpen) els.teaser.classList.add('show');
        }, 2500);
    }

    function dismissTeaser() {
        if (!els.teaser) return;
        els.teaser.classList.remove('show');
        try {
            localStorage.setItem(teaserKey, String(Date.now()));
        } catch (e) {}
    }

    function togglePanel() {
        isOpen = !isOpen;
        els.panel.classList.toggle('open', isOpen);
        updateLauncherLabel();

        if (isOpen) dismissTeaser();

        if (isOpen && !historyLoaded) {
            loadHistoryIfNeeded();
        }

        if (isOpen) {
            setTimeout(function () { els.input.focus(); }, 100);
        }
    }

    function closePanel() {
        isOpen = false;
        els.panel.classList.remove('open');
        updateLauncherLabel();
    }

    function updateLauncherLabel() {
        els.launcher.setAttribute('aria-label', isOpen ? 'Fechar chat' : 'Abrir chat');
        els.launcher.setAttribute('title', isOpen ? 'Fechar chat' : 'Abrir chat');
    }

    function startNewConversation() {
        conversationUuid = null;
        historyLoaded = true;
        localStorage.removeItem(storageKey);
        clearMessages();
        showEmptyState(config.greeting);
        els.input.focus();
    }

    // -------------------------------------------------------------------------
    // API
    // -------------------------------------------------------------------------

    async function sendMessage() {
        var text = els.input.value.trim();
        if (!text || isLoading) return;

        setLoading(true);
        hideEmptyState();
        appendMessage('user', text);
        els.input.value = '';
        resizeInput();

        var typingEl = showTyping();

        try {
            var headers = buildHeaders();
            headers['Content-Type'] = 'application/json';

            var response = await fetch(config.apiUrl, {
                method: 'POST',
                headers: headers,
                body: JSON.stringify({
                    message: text,
                    conversation_uuid: conversationUuid,
                    tenant_slug: config.tenant,
                    source: 'widget',
                    // Diz ao servidor que este site abre o cancelamento dentro do chat.
                    capabilities: config.cancelEnabled ? ['cancelar_compra'] : undefined,
                    // Só sim ou não, para o agente pedir o login antes de falar da lista de compras.
                    customer_logged_in: config.cancelEnabled ? siteCustomerId() !== null : undefined,
                }),
            });

            var data = await response.json();
            typingEl.remove();

            if (!data.success) {
                showError(data.error || 'Não foi possível enviar a mensagem.');
                return;
            }

            conversationUuid = data.data.conversation_uuid;
            localStorage.setItem(storageKey, conversationUuid);
            historyLoaded = true;
            appendMessage('assistant', data.data.reply.content);

            if (config.cancelEnabled && data.data.action === 'cancelar_compra') {
                startCancelFlow();
            }

        } catch (err) {
            typingEl.remove();
            showError('Falha na comunicação. Verifique sua conexão.');
            console.error('[Agente]', err);
        } finally {
            setLoading(false);
        }
    }

    async function loadHistoryIfNeeded() {
        if (!conversationUuid || historyLoaded) return;

        try {
            var url = config.historyUrl + '/conversation/' + conversationUuid + '/history';
            var response = await fetch(url, {
                headers: buildHeaders(),
            });

            if (!response.ok) {
                startNewConversation();
                return;
            }

            var data = await response.json();

            if (!data.success || !data.data.messages || data.data.messages.length === 0) {
                historyLoaded = true;
                return;
            }

            hideEmptyState();
            clearMessages();

            data.data.messages.forEach(function (msg) {
                if (msg.role === 'user' || msg.role === 'assistant') {
                    appendMessage(msg.role, msg.content);
                }
            });

            historyLoaded = true;
            scrollToBottom();

        } catch (err) {
            console.warn('[Agente] Não foi possível carregar histórico.', err);
            historyLoaded = true;
        }
    }

    // -------------------------------------------------------------------------
    // Cancelamento de compra
    //
    // O navegador do visitante fala direto com a API do site, com a sessão dele.
    // O modelo só abre este fluxo: quem cancela é o clique em "Confirmar
    // cancelamento", e os dados das compras não passam pelo servidor do agente.
    // -------------------------------------------------------------------------

    /** Cadastro que o site guarda no login, ou null se não houver login válido. */
    function siteCustomerId() {
        try {
            var auth = JSON.parse(localStorage.getItem('mirante_cliente_auth') || 'null');
            if (!auth || !auth.id) return null;
            if (auth.expiresAt && Date.now() >= Number(auth.expiresAt)) return null;
            return auth.id;
        } catch (e) {
            return null;
        }
    }

    async function siteRequest(path, options) {
        var response = await fetch(config.siteApi + path, Object.assign({
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
        }, options || {}));
        var body = await response.json().catch(function () { return null; });

        if (!response.ok || !body || body.success === false) {
            var error = new Error((body && body.message) || 'Erro na requisição');
            error.status = response.status;
            error.code = (body && body.code) || '';
            // Só é recusa certa quando o site respondeu com erro do pedido (4xx).
            error.refused = response.status >= 400 && response.status < 500;
            throw error;
        }

        return body.data !== undefined ? body.data : body;
    }

    /** A API devolve uma linha por ingresso; a compra reúne os de mesmo TRN. */
    function groupPurchases(rows) {
        var byTrn = {};

        rows.forEach(function (row) {
            var trn = Number(row && row.pagamento && row.pagamento.trn);
            if (!trn) return;

            var purchase = byTrn[trn] || (byTrn[trn] = {
                trn: trn,
                name: (row.evento && row.evento.nome) || 'Evento',
                cancel: row.cancelamento || {},
                sectors: [],
                count: 0,
                transferred: false,
                received: false,
            });
            var transfer = row.transferencia || {};
            var sector = row.setor && row.setor.nome;

            purchase.count++;
            if (sector && purchase.sectors.indexOf(sector) === -1) purchase.sectors.push(sector);
            if (transfer.pedido_transferido === true) purchase.transferred = true;
            if (transfer.recebido_de) purchase.received = true;
        });

        return Object.keys(byTrn).map(function (trn) { return byTrn[trn]; })
            .sort(function (a, b) { return b.trn - a.trn; });
    }

    /** Motivo de a compra não poder ser cancelada agora; vazio quando pode. */
    function cancelBlock(purchase) {
        var request = purchase.cancel.solicitacao;
        if (request) {
            if (request.situacao === 'aprovado') return 'Cancelamento já aprovado';
            if (request.situacao === 'reprovado') return 'Cancelamento recusado pela organização';
            return 'Cancelamento em análise';
        }
        if (purchase.transferred) return 'Tem ingresso transferido: fale com o suporte';
        if (purchase.received) return 'Recebido por transferência: só quem comprou pode cancelar';

        var hours = purchase.cancel.horas_restantes;
        if (hours !== null && hours !== undefined && Number(hours) <= 0) return 'Prazo de cancelamento encerrado';

        return purchase.cancel.pode_cancelar ? '' : 'Cancelamento não disponível';
    }

    function purchaseDetails(purchase) {
        var parts = [];
        if (purchase.sectors.length) parts.push(purchase.sectors.join(', '));
        parts.push(purchase.count === 1 ? '1 ingresso' : purchase.count + ' ingressos');
        parts.push('compra ' + String(purchase.trn).padStart(6, '0'));
        return parts.join(' · ');
    }

    async function startCancelFlow() {
        // Só um fluxo aberto por vez, para não sobrar formulário antigo na conversa.
        shadow.querySelectorAll('.agente-card').forEach(function (old) { old.remove(); });

        var customerId = siteCustomerId();
        if (!customerId) {
            showLoginCard('Para ver suas compras, entre na sua conta. Depois, volte aqui e peça o cancelamento de novo.');
            return;
        }

        var typingEl = showTyping();
        try {
            var data = await siteRequest('/clientes/tickets?cliente_id=' + encodeURIComponent(customerId));
            var rows = Array.isArray(data) ? data : (data && (data.tickets || data.data)) || [];
            showPurchases(groupPurchases(rows));
        } catch (err) {
            if (err.status === 401 || err.code === 'SESSAO_EXPIRADA') {
                showLoginCard('Sua sessão expirou. Entre na sua conta de novo para continuar.');
            } else {
                showError('Não foi possível carregar suas compras agora. Tente de novo em instantes.');
            }
        } finally {
            typingEl.remove();
        }
    }

    function node(tag, className, text) {
        var el = document.createElement(tag);
        if (className) el.className = className;
        if (text) el.textContent = text;
        return el;
    }

    function actionButton(label, className, onClick) {
        var button = node('button', 'agente-btn ' + (className || ''), label);
        button.type = 'button';
        if (onClick) button.addEventListener('click', onClick);
        return button;
    }

    function addCard(title) {
        var card = node('div', 'agente-card');
        card.appendChild(node('h3', '', title));
        els.messages.appendChild(card);
        return card;
    }

    function showLoginCard(text) {
        var card = addCard('Entre na sua conta');
        card.appendChild(node('p', '', text));
        var link = node('a', '', 'Entrar na conta');
        link.href = config.loginUrl;
        card.appendChild(link);
        scrollToBottom();
    }

    function showPurchases(purchases) {
        var open = purchases.filter(function (p) { return !cancelBlock(p); });
        var blocked = purchases.filter(cancelBlock);

        if (!purchases.length) {
            appendMessage('assistant', 'Não encontrei nenhuma compra na sua conta.');
            return;
        }

        var card = addCard(open.length ? 'Qual compra você quer cancelar?' : 'Nenhuma compra pode ser cancelada agora');

        open.forEach(function (purchase) {
            var button = node('button', 'agente-purchase');
            button.type = 'button';
            button.appendChild(node('strong', '', purchase.name));
            button.appendChild(node('span', '', purchaseDetails(purchase)));
            button.addEventListener('click', function () {
                card.remove();
                showCancelForm(purchase, purchases);
            });
            card.appendChild(button);
        });

        blocked.forEach(function (purchase) {
            var item = node('div', 'agente-purchase');
            item.appendChild(node('strong', '', purchase.name));
            item.appendChild(node('span', '', purchaseDetails(purchase)));
            item.appendChild(node('span', '', cancelBlock(purchase)));
            card.appendChild(item);
        });

        if (open.length) {
            var actions = node('div', 'agente-actions');
            actions.appendChild(actionButton('Não quero cancelar', '', function () {
                card.remove();
                appendMessage('assistant', 'Tudo bem, nada foi cancelado.');
            }));
            card.appendChild(actions);
        }
        scrollToBottom();
    }

    function showCancelForm(purchase, purchases) {
        var card = addCard('Cancelar ' + purchase.name);
        card.appendChild(node('p', '', purchaseDetails(purchase)));

        card.appendChild(node('p', 'agente-warning',
            (purchase.count > 1
                ? 'O cancelamento vale para a compra inteira: os ' + purchase.count + ' ingressos deixam de valer. '
                : 'O ingresso deixa de valer. ') +
            'Não dá para desfazer. ' +
            (purchase.cancel.automatico
                ? 'O cancelamento é feito na hora.'
                : 'O pedido passa por análise da organização.')));

        var label = node('label', '', 'Motivo do cancelamento');
        label.htmlFor = 'agente-cancel-reason';
        var reason = node('textarea');
        reason.id = 'agente-cancel-reason';
        reason.rows = 2;
        reason.maxLength = 500;

        var check = node('label', 'agente-check');
        var agree = node('input');
        agree.type = 'checkbox';
        check.appendChild(agree);
        check.appendChild(node('span', '', 'Entendi que a compra inteira será cancelada.'));

        var problem = node('p', 'agente-problem');
        problem.setAttribute('role', 'alert');
        problem.hidden = true;

        var actions = node('div', 'agente-actions');
        var back = actionButton('Voltar', '', function () {
            card.remove();
            showPurchases(purchases);
        });
        var confirm = actionButton('Confirmar cancelamento', 'danger');

        function refresh() {
            confirm.disabled = !agree.checked || !reason.value.trim();
        }
        reason.addEventListener('input', refresh);
        agree.addEventListener('change', refresh);
        refresh();

        confirm.addEventListener('click', async function () {
            // Trava antes de enviar: um clique duplo não pode gerar dois pedidos.
            [confirm, back, reason, agree].forEach(function (el) { el.disabled = true; });
            confirm.textContent = 'Enviando...';
            problem.hidden = true;

            try {
                var result = await siteRequest('/clientes/cancelamentos', {
                    method: 'POST',
                    body: JSON.stringify({ pagamento_id: purchase.trn, motivo: reason.value.trim() }),
                });
                card.remove();
                appendMessage('assistant', cancelResult(purchase, result));
            } catch (err) {
                if (err.status === 401 || err.code === 'SESSAO_EXPIRADA') {
                    card.remove();
                    showLoginCard('Sua sessão expirou e nada foi cancelado. Entre na sua conta de novo para continuar.');
                    return;
                }
                if (!err.refused) {
                    // Sem resposta clara, o pedido pode ter sido aceito: não oferecer reenvio.
                    card.remove();
                    appendMessage('assistant', 'Não consegui confirmar se o cancelamento foi concluído. Antes de tentar de novo, veja a situação em “Minhas compras”.');
                    return;
                }
                problem.textContent = err.message;
                problem.hidden = false;
                confirm.textContent = 'Confirmar cancelamento';
                [back, reason, agree].forEach(function (el) { el.disabled = false; });
                refresh();
                scrollToBottom();
            }
        });

        actions.appendChild(back);
        actions.appendChild(confirm);
        [label, reason, check, problem, actions].forEach(function (el) { card.appendChild(el); });
        scrollToBottom();
        reason.focus();
    }

    /** Quem distingue concluído de pendente é o status, nunca a mensagem. */
    function cancelResult(purchase, result) {
        if (!result || result.status !== 'concluido') {
            return 'Pedido de cancelamento enviado. A organização vai analisar, e você será avisado por e-mail.';
        }
        var refunded = result.estorno && result.estorno.houve_devolucao === true;
        return 'Pronto, a compra de ' + purchase.name + ' foi cancelada.' +
            (refunded ? ' O valor volta pela mesma forma de pagamento.' : '');
    }

    // -------------------------------------------------------------------------
    // UI helpers
    // -------------------------------------------------------------------------

    function appendMessage(role, content) {
        var wrapper = document.createElement('div');
        wrapper.className = 'agente-msg ' + role;

        var bubble = document.createElement('div');
        bubble.className = 'agente-bubble';
        if (role === 'assistant') {
            appendLinkedText(bubble, content);
        } else {
            bubble.textContent = content;
        }

        var meta = document.createElement('div');
        meta.className = 'agente-meta';
        meta.textContent = role === 'user' ? 'Você' : 'Assistente';

        wrapper.appendChild(bubble);
        wrapper.appendChild(meta);
        els.messages.appendChild(wrapper);
        scrollToBottom();
    }

    /**
     * Escreve o texto no elemento, transformando endereços, e-mails e telefones em links.
     * Monta os nós um a um (sem innerHTML), para a resposta nunca virar HTML na página.
     */
    function appendLinkedText(target, content) {
        var text = String(content);
        // Ordem: [texto](url), url, e-mail, telefone com DDD.
        // O telefone exige parênteses no DDD ou hífen, para não confundir com CPF e outros números.
        var pattern = new RegExp(
            '\\[([^\\]\\n]+)\\]\\((https?:\\/\\/[^\\s()]+)\\)' +
            '|((?:https?:\\/\\/|www\\.)[^\\s<>"“”]+)' +
            '|([a-z0-9._%+-]+@[a-z0-9-]+(?:\\.[a-z0-9-]+)+)' +
            '|((?:\\+?55\\s?)?(?:\\(\\d{2}\\)\\s?9?\\s?\\d{4}[-.\\s]?\\d{4}|\\d{2}\\s9?\\s?\\d{4}-\\d{4})(?!\\d))',
            'gi'
        );
        var last = 0;
        var match;

        while ((match = pattern.exec(text)) !== null) {
            var label = match[0];
            var href = null;

            if (match[2]) {
                label = match[1];
                href = match[2];
            } else if (match[3]) {
                // A pontuação do fim da frase não faz parte do endereço.
                label = match[3].replace(/[.,;:!?)\]}'’*_]+$/, '');
                href = /^www\./i.test(label) ? 'https://' + label : label;
                pattern.lastIndex = match.index + label.length;
            } else if (match[4]) {
                href = 'mailto:' + label;
            } else if (!/\d/.test(text.charAt(match.index - 1))) {
                href = phoneHref(label);
            }

            if (!href) continue;

            target.appendChild(document.createTextNode(text.slice(last, match.index)));
            target.appendChild(createLink(href, label));
            last = pattern.lastIndex;
        }

        target.appendChild(document.createTextNode(text.slice(last)));
    }

    /** Celular abre a conversa no WhatsApp; telefone fixo abre a ligação. */
    function phoneHref(phone) {
        var digits = phone.replace(/\D/g, '');
        if (digits.length > 11) digits = digits.replace(/^55/, '');

        return digits.length === 11
            ? 'https://wa.me/55' + digits
            : 'tel:+55' + digits;
    }

    function createLink(href, label) {
        var link = document.createElement('a');
        link.href = href;
        link.textContent = label;

        // Páginas abrem em outra aba, para a pessoa não perder o chat.
        if (/^https?:/i.test(href)) {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
        }

        return link;
    }

    function showTyping() {
        var el = document.createElement('div');
        el.className = 'agente-typing';
        el.innerHTML = '<span></span><span></span><span></span>';
        els.messages.appendChild(el);
        scrollToBottom();
        return el;
    }

    function showError(message) {
        var el = document.createElement('div');
        el.className = 'agente-error';
        el.textContent = message;
        els.messages.appendChild(el);
        scrollToBottom();
    }

    function setLoading(loading) {
        isLoading = loading;
        els.input.disabled = loading;
        els.sendBtn.disabled = loading;
        els.sendBtn.textContent = loading ? '...' : 'Enviar';
    }

    function hideEmptyState() {
        if (els.emptyState) els.emptyState.style.display = 'none';
    }

    function showEmptyState(text) {
        if (!els.emptyState || !els.emptyText) {
            els.emptyState = document.createElement('div');
            els.emptyState.id = 'agente-empty';
            els.emptyState.innerHTML = '<div class="agente-empty-mark" aria-hidden="true"></div><p id="agente-empty-text"></p>';
            els.messages.appendChild(els.emptyState);
            els.emptyText = els.emptyState.querySelector('#agente-empty-text');
        }
        els.emptyText.textContent = text;
        els.emptyState.style.display = 'flex';
    }

    function clearMessages() {
        var children = els.messages.children;
        for (var i = children.length - 1; i >= 0; i--) {
            if (children[i].id !== 'agente-empty') {
                els.messages.removeChild(children[i]);
            }
        }
    }

    function scrollToBottom() {
        els.messages.scrollTop = els.messages.scrollHeight;
    }

    function resizeInput() {
        els.input.style.height = 'auto';
        els.input.style.height = Math.min(els.input.scrollHeight, 100) + 'px';
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }
})();
