# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Projeto

Agente de chat multi-tenant em Laravel 13 / PHP 8.3, que usa a API Chat Completions da OpenAI via HTTP direto, sem SDK. Cada tenant (site cliente) embute `public/widget/agente.js` com uma tag `<script>`, e o widget chama `/api/chat/message`. Comentários de código, documentação, textos exibidos ao usuário e mensagens de commit são escritos em português (pt-BR). O restante do contexto está em `README.md`, `ROADMAP.md` (plano de fases e status) e `DEPLOY.md`.

## Comandos

```bash
composer test                                   # config:clear + php artisan test
php artisan test --filter=VisitSlotsTest        # uma classe de teste
php artisan test --filter=test_method_name      # um método de teste
php artisan test tests/Feature/SiteCatalogTest.php
vendor/bin/pint                                 # estilo de código (Laravel Pint, preset padrão)
composer dev                                    # serve + queue + pail + vite
php artisan admin:create email "senha"          # cria usuário do /admin (users.is_admin, tenant_id NULL)
php artisan tenant:api-key {slug} --rotate      # gera/rotaciona a API key do widget de um tenant
podman compose up -d                            # Postgres local em 127.0.0.1:5433 (senha em .postgres.env)
```

Os testes rodam em SQLite em memória, com as variáveis de ambiente definidas no `phpunit.xml`. O desenvolvimento local usa Postgres (`compose.yaml`). O PHP CLI precisa da extensão `pdo_sqlite` para rodar os testes. O CI (`.github/workflows/tests.yml`) roda `php artisan test` a cada push.

## Arquitetura

**Caminho de uma requisição de chat** (`routes/api.php`): middleware global `MergeChatCorsOrigins` → o grupo `api` acrescenta `tenant.origin` (ValidateTenantOrigin) e `chat.security` → middlewares da rota: `throttle:chat` (por IP/minuto), `throttle:chat-tenant` (por tenant/dia; os limiters ficam no `AppServiceProvider`) e `tenant.api-key` (`X-Agent-Key`, obrigatório em produção independentemente de `CHAT_REQUIRE_API_KEY`; ver `config/chat.php`) → `ChatController` → `ChatService`. Os aliases são registrados em `bootstrap/app.php`, que também carrega `routes/admin.php` e `routes/portal.php`.

**Resolução do tenant**: `Services/Cors/TenantOriginResolver` encontra o tenant pelo slug (header `X-Tenant-Slug` ou campo `tenant_slug`) ou pelo `conversation_uuid`. A configuração de cada tenant fica na coluna JSON `tenants.settings` e é lida pelos accessors de `Models/Tenant` (`allowed_origins`, `catalog_base_url`, `catalog_apis`, `catalog_token`, `monthly_token_quota`, cor e saudação do widget). As API keys são guardadas como hash. Sem slug, o tenant usado é `config('openai.default_tenant_slug')`.

**ChatService** (`app/Services/Chat/ChatService.php`) faz tudo dentro de uma transação, com `lockForUpdate` na conversa. Ele encontra ou cria a conversa, verifica a cota mensal de tokens (lança exceção antes de chamar a OpenAI), grava a mensagem do usuário, monta o contexto (últimas N mensagens, `openai.context_messages_limit`) e chama `completeWithTools`. Toda chamada à OpenAI passa por `Services/OpenAI/OpenAIService::chat()`, que monta o payload, registra os logs e converte erros da API em exceções com mensagem amigável. O system prompt vem de `tenants.system_prompt`, com `config/openai.php` como fallback. Não há FAQ nem resposta pronta no código: só o prompt do tenant define a resposta.

**Tools de catálogo** (`app/Services/Catalog/`): quando o tenant tem `catalog_base_url` + `catalog_apis`, cada API configurada vira uma function tool da OpenAI.
- `TenantCatalogRunner` monta as definições das tools a partir dos placeholders do path e dos query params, e executa o GET no site do tenant.
- `VisitSchedule`: quando o tenant expõe `listar_eventos` + `ingressos_evento`, substitui essas tools (e `detalhe_evento`) por uma única, `consultar_eventos_e_horarios`, que junta os dados de eventos e ingressos no servidor.
- `VisitSlots` transforma as grades brutas de ingressos em turnos com status (`disponivel`, `em_andamento`, `esgotado`). Descarta os horários não liberados, que o site não mostra, e os turnos que já passaram, considerando permanência de 20 minutos por turno.
- As regras acima não valem para qualquer tenant. Há três casos: visitação com turnos (`VisitSchedule::supports`), agenda (`TenantCatalogRunner::hasAgenda`, pelo nome ou caminho das APIs) e os demais, que recebem só textos neutros (`TenantCatalogRunner::instructions()`). Regra de um assunto específico vai no prompt do tenant ou na descrição da API, nunca no texto neutro.
- `SameDayRecords` trata perguntas sobre "hoje" nos tenants de agenda, já que o modelo não sabe a data atual. O fuso é `openai.timezone`, por padrão America/Manaus.

`completeWithTools` faz até 4 chamadas à OpenAI: as 3 primeiras oferecem as tools e a 4ª vai sem tools, o que força uma resposta final em texto. O `tool_choice` é forçado quando o usuário de um tenant de agenda pede dados ao vivo ou quando o modelo se recusa a consultar. A maior parte do trabalho recente está nessa área. O comportamento do modelo é guiado por textos longos de instrução em pt-BR nessas classes (`instructions()`, `VisitSlots::COMO`): mudar a redação ali muda o comportamento.

`app/Support/CatalogApis` + `CatalogBaseUrl` validam e normalizam a configuração de catálogo informada no formulário do admin (`Requests/Admin/ValidatesCatalogApis`). Algumas migrations são migrations de dados que reescrevem as settings dos tenants, por exemplo `copy_mirante_apis_into_tenant_settings`.

**Três áreas web, cada uma com autenticação própria por sessão** (sem guards do Laravel):
- `/admin` (`AdminAuthenticate`, chave de sessão `config('admin.session_key')`): usuários com `is_admin = true` e `tenant_id IS NULL`. Cobre CRUD de tenants, API keys, conversas e uso.
- `/portal` (`PortalAuthenticate`, `config('portal.session_key')`): usuários com `tenant_id`. Veem apenas o agente e as conversas do próprio tenant.
- `/chat/test` e `/widget/demo` (middleware `dev.only`): bloqueadas quando `APP_ENV=production`.

As views são Blade puro (sem SPA). O widget é um script independente com Shadow DOM, que guarda o `conversation_uuid` de cada tenant no `localStorage`.

## Testes

Os testes de feature simulam a OpenAI com `Tests\Concerns\FakesOpenAI` (`Http::fake` em `*/chat/completions`). Os testes de catálogo também simulam os endpoints HTTP do site do tenant. Código novo que chame a OpenAI ou APIs de tenant deve usar `Http`, para que os testes consigam simulá-lo.

## Deploy

Push na `develop` publica em https://agentedev.cassote.com e push na `main` publica em https://agente.cassote.com. O `.github/workflows/deploy.yml` gera a imagem no GHCR e recria só o container daquela branch na stack Docker Compose compartilhada em `/opt/stack`, na VPS. O workflow **não** roda migrations: rode-as manualmente com `docker compose exec -T agente_dev|agente_prod php artisan migrate --force`. Os arquivos de env do servidor ficam em `/opt/stack/agente-env/` e não estão no git. `GET /up` é o health check e também verifica o banco.
