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
 *     data-api-key="ag_sua_chave_aqui"
 *     async
 *   ></script>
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
    };

    bindEvents();
    updateLauncherLabel();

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

        var chatIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H6l-2 2V4h16v12z"/></svg>';

        return (
            '<style>' +
            ':host, * { box-sizing: border-box; }' +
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
            '}' +
            '</style>' +
            '<div id="agente-root">' +
            '  <button id="agente-launcher" type="button" aria-label="Abrir chat" title="Abrir chat">' +
            chatIcon +
            '  </button>' +
            '  <div id="agente-panel" role="dialog" aria-label="Chat com assistente">' +
            '    <div id="agente-header">' +
            '      <div><h2>Assistente Virtual</h2><p>Estamos online</p></div>' +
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
    }

    function togglePanel() {
        isOpen = !isOpen;
        els.panel.classList.toggle('open', isOpen);
        updateLauncherLabel();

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
