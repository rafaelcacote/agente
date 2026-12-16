@php
    $catalogApiInput = old('catalog_apis', data_get($tenant->settings, 'catalog_apis', []));
    $catalogApiItems = [];

    if (is_array($catalogApiInput)) {
        foreach ($catalogApiInput as $index => $api) {
            if (! is_array($api)) {
                continue;
            }

            $query = $api['query'] ?? '';
            $item = [
                'name' => (string) ($api['name'] ?? ''),
                'description' => (string) ($api['description'] ?? ''),
                'path' => (string) ($api['path'] ?? ''),
                'query' => is_array($query) ? implode(', ', $query) : (string) $query,
                'errors' => [],
            ];

            foreach (['name', 'description', 'path', 'query'] as $field) {
                $message = $errors->first('catalog_apis.'.$index.'.'.$field);

                if (is_string($message) && $message !== '') {
                    $item['errors'][$field] = $message;
                }
            }

            $blank = trim($item['name']) === ''
                && trim($item['description']) === ''
                && trim($item['path']) === ''
                && trim($item['query']) === '';

            if ($blank && $item['errors'] === []) {
                continue;
            }

            $catalogApiItems[] = $item;
        }
    }
@endphp

<input type="hidden" name="catalog_apis_present" value="1">

<div class="form-group">
    <label for="catalog_token">Token das consultas</label>
    <input type="password" id="catalog_token" name="catalog_token" value="{{ old('catalog_token', data_get($tenant->settings, 'catalog_token', '')) }}" autocomplete="off" spellcheck="false">
    <div class="hint">Opcional. Enviado como Authorization: Bearer só para as APIs deste tenant. Em branco remove o token.</div>
    @error('catalog_token')<div class="error">{{ $message }}</div>@enderror
</div>

<div class="form-group">
    <div class="api-head">
        <div>
            <label>APIs deste tenant</label>
            <div class="hint">Cada consulta deste tenant aparece na lista. O caminho é relativo à URL acima, como <code>/api/events</code> ou <code>/api/agent/agenda/{id}</code>. Com a lista vazia, este tenant não consulta nada. A descrição é o que diz ao agente quando usar cada consulta: escreva o que ela devolve e para quais perguntas serve.</div>
            <div class="hint">Nomes com regra própria: <code>listar_eventos</code> com <code>ingressos_evento</code> liga a consulta de turnos e vagas; nome ou caminho com <code>agenda</code>, <code>compromisso</code>, <code>vistoria</code>, <code>pericia</code> ou <code>audiencia</code> liga as regras de compromissos do dia.</div>
        </div>
        <button type="button" class="btn btn-primary btn-sm" id="add-catalog-api">Adicionar API</button>
    </div>
    @error('catalog_apis')<div class="error">{{ $message }}</div>@enderror

    <p id="catalog-api-empty" class="api-empty" @if($catalogApiItems !== []) hidden @endif>Nenhuma API cadastrada.</p>
    <ul id="catalog-api-list" class="api-list" @if($catalogApiItems === []) hidden @endif></ul>
    <div id="catalog-api-fields">
        @foreach($catalogApiItems as $index => $api)
            <input type="hidden" name="catalog_apis[{{ $index }}][name]" value="{{ $api['name'] }}">
            <input type="hidden" name="catalog_apis[{{ $index }}][description]" value="{{ $api['description'] }}">
            <input type="hidden" name="catalog_apis[{{ $index }}][path]" value="{{ $api['path'] }}">
            <input type="hidden" name="catalog_apis[{{ $index }}][query]" value="{{ $api['query'] }}">
        @endforeach
    </div>
</div>

<div id="api-modal" class="modal-backdrop" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="api-modal-title">
        <h3 id="api-modal-title">Adicionar API</h3>
        <p class="modal-lead" id="api-modal-lead">O nome é a ferramenta, em minúsculas. Exemplo: <code>listar_agenda</code>.</p>
        <div class="form-row">
            <div class="form-group">
                <label for="api-modal-name">Nome</label>
                <input type="text" id="api-modal-name" maxlength="64" autocomplete="off" placeholder="listar_agenda">
                <div class="error" data-error="name" hidden></div>
            </div>
            <div class="form-group">
                <label for="api-modal-path">Caminho</label>
                <input type="text" id="api-modal-path" maxlength="200" autocomplete="off" placeholder="/api/agent/agenda">
                <div class="error" data-error="path" hidden></div>
            </div>
        </div>
        <div class="form-group">
            <label for="api-modal-description">O que devolve</label>
            <input type="text" id="api-modal-description" maxlength="300" autocomplete="off" placeholder="Lista da agenda">
            <div class="error" data-error="description" hidden></div>
        </div>
        <div class="form-group">
            <label for="api-modal-query">Filtros</label>
            <input type="text" id="api-modal-query" maxlength="500" autocomplete="off" placeholder="status, data_inicio">
            <div class="hint">Opcional. Separe por vírgula.</div>
            <div class="error" data-error="query" hidden></div>
        </div>
        <div class="modal-actions">
            <button type="button" class="btn btn-secondary" id="api-modal-cancel">Cancelar</button>
            <button type="button" class="btn btn-primary" id="api-modal-save">Adicionar</button>
        </div>
    </div>
</div>

<div id="api-delete-modal" class="modal-backdrop" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="api-delete-title">
        <h3 id="api-delete-title">Excluir esta API?</h3>
        <p class="modal-lead" id="api-delete-text"></p>
        <div class="modal-actions">
            <button type="button" class="btn btn-secondary" id="api-delete-cancel">Cancelar</button>
            <button type="button" class="btn btn-danger" id="api-delete-confirm">Excluir</button>
        </div>
    </div>
</div>

<script type="application/json" id="catalog-api-initial">@json($catalogApiItems)</script>

<script>
(function () {
    var initial = document.getElementById('catalog-api-initial');
    var list = document.getElementById('catalog-api-list');
    var empty = document.getElementById('catalog-api-empty');
    var fields = document.getElementById('catalog-api-fields');
    var addButton = document.getElementById('add-catalog-api');
    var editor = document.getElementById('api-modal');
    var remover = document.getElementById('api-delete-modal');

    if (!initial || !list || !empty || !fields || !addButton || !editor || !remover) {
        return;
    }

    var items = JSON.parse(initial.textContent || '[]');
    var editing = null;
    var deleting = null;
    var lastFocus = null;

    var nameInput = document.getElementById('api-modal-name');
    var pathInput = document.getElementById('api-modal-path');
    var descriptionInput = document.getElementById('api-modal-description');
    var queryInput = document.getElementById('api-modal-query');

    function icon(pathD) {
        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', '16');
        svg.setAttribute('height', '16');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        pathD.forEach(function (d) {
            var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', d);
            svg.appendChild(path);
        });
        return svg;
    }

    function hiddenInput(index, key, value) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'catalog_apis[' + index + '][' + key + ']';
        input.value = value;
        return input;
    }

    function render() {
        list.replaceChildren();
        fields.replaceChildren();
        empty.hidden = items.length !== 0;
        list.hidden = items.length === 0;

        items.forEach(function (item, index) {
            var row = document.createElement('li');
            row.className = 'api-row' + (Object.keys(item.errors || {}).length ? ' is-invalid' : '');

            var main = document.createElement('div');
            main.className = 'api-row-main';

            var name = document.createElement('div');
            name.className = 'api-row-name';
            name.textContent = item.name || 'API sem nome';

            var path = document.createElement('code');
            path.className = 'api-row-path';
            path.textContent = item.path || 'Sem caminho';

            var description = document.createElement('div');
            description.className = 'api-row-desc';
            description.textContent = item.description || '';

            main.append(name, path, description);

            if ((item.query || '').trim() !== '') {
                var meta = document.createElement('div');
                meta.className = 'api-row-meta';
                meta.textContent = 'Filtros: ' + item.query;
                main.appendChild(meta);
            }

            Object.keys(item.errors || {}).forEach(function (field) {
                var error = document.createElement('div');
                error.className = 'error api-row-error';
                error.textContent = item.errors[field];
                main.appendChild(error);
            });

            var actions = document.createElement('div');
            actions.className = 'api-row-actions';

            var edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'icon-btn';
            edit.dataset.editApi = String(index);
            edit.setAttribute('aria-label', 'Editar ' + (item.name || 'API'));
            edit.appendChild(icon(['M12 20h9', 'M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z']));

            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'icon-btn icon-btn-danger';
            remove.dataset.deleteApi = String(index);
            remove.setAttribute('aria-label', 'Excluir ' + (item.name || 'API'));
            remove.appendChild(icon(['M3 6h18', 'M8 6V4h8v2', 'M19 6l-1 14H6L5 6', 'M10 11v6', 'M14 11v6']));

            actions.append(edit, remove);
            row.append(main, actions);
            list.appendChild(row);

            ['name', 'description', 'path', 'query'].forEach(function (key) {
                fields.appendChild(hiddenInput(index, key, item[key] || ''));
            });
        });
    }

    function clearFieldErrors() {
        editor.querySelectorAll('[data-error]').forEach(function (element) {
            element.hidden = true;
            element.textContent = '';
        });
    }

    function showFieldErrors(errors) {
        Object.keys(errors).forEach(function (field) {
            var element = editor.querySelector('[data-error="' + field + '"]');
            if (!element) {
                return;
            }
            element.hidden = false;
            element.textContent = errors[field];
        });
    }

    function openEditor(index) {
        editing = index;
        lastFocus = document.activeElement;
        var item = index === null ? { name: '', description: '', path: '', query: '', errors: {} } : items[index];
        document.getElementById('api-modal-title').textContent = index === null ? 'Adicionar API' : 'Editar API';
        document.getElementById('api-modal-save').textContent = index === null ? 'Adicionar' : 'Salvar';
        nameInput.value = item.name || '';
        pathInput.value = item.path || '';
        descriptionInput.value = item.description || '';
        queryInput.value = item.query || '';
        clearFieldErrors();
        showFieldErrors(item.errors || {});
        editor.hidden = false;
        document.body.style.overflow = 'hidden';
        nameInput.focus();
    }

    function closeEditor() {
        editor.hidden = true;
        document.body.style.overflow = '';
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
    }

    function placeholders(path) {
        var found = path.match(/\{([a-z][a-z0-9_]*)\}/g) || [];
        return found.map(function (token) { return token.slice(1, -1); });
    }

    function validate(item, index) {
        var errors = {};
        var name = item.name.trim().toLowerCase();
        var description = item.description.trim();
        var path = item.path.trim();
        var queryText = item.query.trim();

        if (!/^[a-z][a-z0-9_]{1,63}$/.test(name)) {
            errors.name = 'O nome precisa ser minúsculo, com letras, números e _, por exemplo listar_agenda.';
        } else if (items.some(function (other, otherIndex) {
            return otherIndex !== index && other.name.trim().toLowerCase() === name;
        })) {
            errors.name = 'Este nome já está em outra API deste tenant.';
        }

        if (description === '' || description.length > 300) {
            errors.description = 'Descreva o que esta API devolve, em até 300 caracteres.';
        }

        var pathOk = path.length <= 200 && path !== '/' && path.charAt(0) === '/'
            && path.indexOf('..') === -1 && path.indexOf('//') === -1 && path.indexOf('\\') === -1
            && path.indexOf('?') === -1 && path.indexOf('#') === -1
            && /^\/(?:[A-Za-z0-9._-]+|\{[a-z][a-z0-9_]*\})(?:\/(?:[A-Za-z0-9._-]+|\{[a-z][a-z0-9_]*\}))*$/.test(path)
            && placeholders(path).length <= 4;

        if (!pathOk) {
            errors.path = 'Use um caminho que comece com /, como /api/agent/agenda/{id}.';
        }

        var filters = [];
        if (queryText !== '') {
            queryText.split(/[\s,;]+/).forEach(function (part) {
                var filter = part.trim().toLowerCase();
                if (filter !== '' && filters.indexOf(filter) === -1) {
                    filters.push(filter);
                }
            });
        }

        if (filters.length > 12 || filters.some(function (filter) { return !/^[a-z][a-z0-9_]{0,40}$/.test(filter); })) {
            errors.query = 'Filtro inválido. Use nomes como status ou data_inicio, separados por vírgula.';
        } else if (pathOk && filters.some(function (filter) { return placeholders(path).indexOf(filter) !== -1; })) {
            errors.query = 'O filtro não pode repetir um parâmetro do caminho.';
        }

        return { errors: errors, item: {
            name: name,
            description: description,
            path: path,
            query: filters.join(', '),
            errors: {}
        } };
    }

    function saveEditor() {
        var result = validate({
            name: nameInput.value,
            description: descriptionInput.value,
            path: pathInput.value,
            query: queryInput.value
        }, editing);

        if (Object.keys(result.errors).length) {
            clearFieldErrors();
            showFieldErrors(result.errors);
            return;
        }

        if (editing === null) {
            items.push(result.item);
        } else {
            items[editing] = result.item;
        }

        render();
        closeEditor();
    }

    function openDelete(index) {
        deleting = index;
        lastFocus = document.activeElement;
        var item = items[index];
        document.getElementById('api-delete-text').textContent = 'A consulta ' + (item.name || 'selecionada') + ' deixa de aparecer para este tenant. A exclusão só vale depois de salvar o cadastro.';
        remover.hidden = false;
        document.body.style.overflow = 'hidden';
        document.getElementById('api-delete-cancel').focus();
    }

    function closeDelete() {
        remover.hidden = true;
        if (editor.hidden) {
            document.body.style.overflow = '';
        }
        deleting = null;
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
    }

    addButton.addEventListener('click', function () { openEditor(null); });
    document.getElementById('api-modal-cancel').addEventListener('click', closeEditor);
    document.getElementById('api-modal-save').addEventListener('click', saveEditor);
    document.getElementById('api-delete-cancel').addEventListener('click', closeDelete);
    document.getElementById('api-delete-confirm').addEventListener('click', function () {
        if (deleting === null) {
            return;
        }
        items.splice(deleting, 1);
        deleting = null;
        render();
        closeDelete();
    });

    editor.addEventListener('click', function (event) {
        if (event.target === editor) {
            closeEditor();
        }
    });
    remover.addEventListener('click', function (event) {
        if (event.target === remover) {
            closeDelete();
        }
    });

    list.addEventListener('click', function (event) {
        var edit = event.target.closest('[data-edit-api]');
        var remove = event.target.closest('[data-delete-api]');
        if (edit) {
            openEditor(Number(edit.dataset.editApi));
        }
        if (remove) {
            openDelete(Number(remove.dataset.deleteApi));
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        if (!remover.hidden) {
            closeDelete();
        } else if (!editor.hidden) {
            closeEditor();
        }
    });

    render();

    var invalid = items.findIndex(function (item) { return Object.keys(item.errors || {}).length > 0; });
    if (invalid !== -1) {
        openEditor(invalid);
    }
})();
</script>
