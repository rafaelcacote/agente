# Deploy

O Agente publicado fica no VPS `200.141.24.210`, na stack Docker Compose de `/opt/stack`, junto com os outros sistemas. O Postgres 18 e o Caddy dessa stack são compartilhados. Não suba outro banco e não recrie o container do Caddy.

| Endereço | Branch | Container | Imagem |
|---|---|---|---|
| https://agentedev.cassote.com | `develop` | `agente_dev` | `ghcr.io/rafaelcacote/agente:develop` |
| https://agente.cassote.com | `main` | `agente_prod` | `ghcr.io/rafaelcacote/agente:main` |

Um push em `develop` ou `main` dispara `.github/workflows/deploy.yml`. O Actions monta a imagem, envia para o GHCR e recria só o container daquela branch. Segredos do Actions: `SSH_HOST`, `SSH_USERNAME` e `SSH_PRIVATE_KEY`.

`APP_KEY`, `OPENAI_API_KEY` e a senha do banco ficam em `/opt/stack/agente-env/dev.env` e `/opt/stack/agente-env/prod.env`. Esses arquivos não entram no git. O workflow não reescreve o env e não roda migração. Depois do primeiro container:

```bash
ssh -i ~/.ssh/cerberus_deploy deploy@200.141.24.210
cd /opt/stack
docker compose exec -T agente_dev php artisan migrate --force
```

Em produção, o serviço é `agente_prod`. Se o `Caddyfile` mudar, recarregue o processo que já está no ar:

```bash
docker compose exec -T caddy caddy reload --config /etc/caddy/Caddyfile
```

Os testes automáticos continuam no SQLite. O desenvolvimento local usa o Postgres do `compose.yaml`, na porta 5433.

## Banco local

O Postgres do sistema, na porta 5432, fica de fora. Este projeto sobe o próprio na porta 5433:

```bash
podman compose up -d
```

A senha fica em `.postgres.env`, que não entra no git. O `.env` aponta `DB_CONNECTION=pgsql` para `127.0.0.1:5433`.

## O que precisa existir no servidor

- PHP 8.3 ou mais novo, com `pdo_pgsql` ou `pdo_mysql`, `mbstring`, `xml`, `curl` e `tokenizer`
- Composer
- Nginx, Caddy ou outro proxy com HTTPS
- PostgreSQL ou MySQL
- O domínio apontando para esse servidor

## Configurar o ambiente

```bash
cp .env.production.example .env
php artisan key:generate
```

Preencha no `.env` pelo menos `APP_URL` (com `https://`), `OPENAI_API_KEY` e os dados do banco. `APP_ENV` fica `production` e `APP_DEBUG` fica `false`. O administrador do painel não fica nesse arquivo.

O arquivo `.env` não entra no git.

## Banco

Crie o banco vazio e rode as migrations que já existem no projeto:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --class=TenantSeeder --force
php artisan admin:create admin@seudominio.com "sua_senha"
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

O chat responde na mesma request. A fila em `QUEUE_CONNECTION=database` só precisa de um worker quando houver job. Para o primeiro site, o widget funciona sem `queue:work`.

## HTTPS

O proxy precisa terminar TLS e encaminhar para o `public/` do Laravel. `APP_URL` tem de ser exatamente a origem pública, porque o snippet do admin monta o script a partir dela:

```html
<script src="https://agente.seudominio.com/widget/agente.js" ...>
```

Depois de alterar `APP_URL`, rode `php artisan config:cache` de novo e copie o snippet outra vez no `/admin`.

## Health check

`GET /up` responde 200 quando o banco executa `select 1`. Se o banco não responder, a rota responde 500. Use essa URL no monitor do provedor.

## Backup

Agende um dump diário fora do servidor da aplicação.

PostgreSQL:

```bash
pg_dump --format=custom --file=/var/backups/agente-$(date +%F).dump agente
```

MySQL:

```bash
mysqldump --single-transaction agente > /var/backups/agente-$(date +%F).sql
```

Guarde pelo menos os últimos 7 arquivos e teste um restore antes de considerar o site em produção.

## Primeiro site

1. No `/admin`, crie o tenant do cliente com o prompt e os domínios HTTPS do site dele.
2. Gere a API key e copie o snippet.
3. Cole o snippet no HTML do site do cliente.
4. Abra esse site e envie uma mensagem. A conversa deve aparecer no admin.
