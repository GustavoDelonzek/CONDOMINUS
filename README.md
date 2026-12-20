# Condominus — API

Backend do **Condominus**, sistema de gestão de condomínios com atendimento a
moradores via WhatsApp. Esta API atende o painel web (síndico / administradora,
repositório `CONDOMINUS-FRONTEND`) e o bot de WhatsApp usado pelos moradores
(ocorrências, reservas de áreas comuns e notificações).

## Stack

- **PHP 8.4** + **Laravel 12** (API REST em `/api/v1`)
- **PostgreSQL 15** (banco principal)
- **Redis** (cache e filas)
- Autenticação **JWT** (`tymon/jwt-auth`, guard `api`)
- **Evolution API** (gateway de WhatsApp, container próprio)
- Testes com **Pest**; estilo com **Laravel Pint**
- Tudo orquestrado com **Docker Compose**

## Arquitetura resumida

### Multi-tenancy por Membership + `X-Condo-Id`

- Um usuário pode pertencer a vários condomínios. O vínculo é a tabela
  `memberships` (`user_id`, `condominium_id`, `role`, `is_active`).
- Papéis (`App\Http\Enums\EnumRoleUser`): `company_admin`, `syndic`, `porter`,
  `landlord`, `resident`; além do flag `is_super_admin` no usuário.
- As rotas escopadas por condomínio (blocos, unidades, áreas comuns, reservas,
  ocorrências, WhatsApp) exigem o header **`X-Condo-Id`** com o UUID do
  condomínio. O middleware `CheckMembership` valida que o usuário tem uma
  membership ativa nele e disponibiliza `current_membership` na request;
  `RequireRole` restringe o painel a `syndic` / `company_admin` (super admins
  sempre passam).
- Os Form Requests com a trait `HasCondominiumContext` repassam a membership
  corrente aos services, que filtram/gravam pelo `condominium_id` dela.

### Bot de WhatsApp

- A integração é abstraída por `App\Contracts\WhatsAppProviderInterface`
  (enviar mensagem, criar instância, estado da conexão, QR code, webhook).
- O provider é escolhido por `WHATSAPP_PROVIDER` (`config/whatsapp.php`) e
  resolvido no `AppServiceProvider`. O padrão é `EvolutionApiProvider`
  (Evolution API); há também `ZApiProvider`.
- Cada condomínio conecta sua instância pelo painel
  (`/api/v1/whatsapp/instance`). A Evolution envia os eventos para o webhook
  público `POST /api/v1/whatsapp/webhook/{instance}`.

### Filas

- O webhook só valida e enfileira: o processamento da mensagem roda no job
  `ProcessWhatsAppMessage`, e as respostas a ocorrências são notificadas pelo
  job `SendOccurrenceResponseNotification`.
- Filas em Redis (`QUEUE_CONNECTION=redis`), consumidas pelo serviço `worker`
  (`php artisan queue:work --tries=3`). O serviço `scheduler` roda
  `php artisan schedule:work`.

### Estrutura

```
app/
  Contracts/          WhatsAppProviderInterface
  Services/WhatsApp/  providers (Evolution, Z-API) e WhatsAppService
  Jobs/               jobs de fila
  Http/Controllers/   controllers da API
  Http/Middleware/    CheckMembership, RequireRole, ResponseMiddleware
  Http/Services/      regras de negócio por módulo
  Models/ Filters/ Traits/
routes/api.php        todas as rotas (/api/v1)
tests/Feature/        testes de API (isolamento entre condomínios, papéis, etc.)
```

## Como subir (Docker Compose)

Pré-requisitos: Docker e Docker Compose. Não é preciso PHP no host — todos os
comandos rodam dentro do container `app`.

```bash
cp .env.example .env
# crie também o .env.evolution com as variáveis da Evolution API
# (a chave global deve coincidir com EVOLUTION_API_KEY do .env)

docker compose up -d --build

docker compose exec -T app composer install
docker compose exec -T app php artisan key:generate
docker compose exec -T app php artisan jwt:secret
docker compose exec -T app php artisan migrate
docker compose exec -T app php artisan db:seed   # dados de demonstração (idempotente)
```

Serviços:

| Serviço         | Função                         | Endereço no host        |
|-----------------|--------------------------------|-------------------------|
| `nginx`         | API                            | http://localhost:8000   |
| `app`           | PHP-FPM                        | —                       |
| `worker`        | consumidor de filas            | —                       |
| `scheduler`     | agendador do Laravel           | —                       |
| `db`            | PostgreSQL 15                  | 127.0.0.1:5432          |
| `redis`         | Redis                          | 127.0.0.1:6379          |
| `evolution_api` | gateway de WhatsApp            | http://localhost:8080   |

Se as portas 5432/6379 do host estiverem ocupadas, defina `DB_HOST_PORT` /
`REDIS_HOST_PORT` no `.env` (ou use um `docker-compose.override.yml` local,
não versionado). Dentro da rede do compose os serviços continuam acessíveis
como `db:5432` e `redis:6379`.

### Deploy num banco com dados antigos

A migration `2026_12_19_000009_guard_reservation_overlaps_and_lifecycle`
torna início, fim e status das reservas obrigatórios e impede reservas
sobrepostas na mesma área (`pending`, `confirmed` e `blocked`). Num banco com
reservas antigas que violem isso, o `migrate` aborta. **Antes do primeiro
`migrate` nesse banco**, faça o backup (veja "Backup do banco") e rode:

```bash
# só lista; não altera nada (sai com erro se houver problema)
docker compose exec -T app php artisan reservations:check-integrity

# resolve numa transação: em cada sobreposição a reserva mais antiga
# (created_at) fica, as outras viram `canceled` com motivo do sistema;
# reservas sem status também viram `canceled`
docker compose exec -T app php artisan reservations:check-integrity --fix

docker compose exec -T app php artisan migrate
```

Rode o check, o `--fix` e o `migrate` com a aplicação, a fila e o bot parados
(ou com `php artisan down`): uma reserva criada entre o `--fix` e o `migrate`
ainda pode abortar a migration.

Reservas com início/fim nulos, fim antes do início ou status desconhecido não
têm correção automática: o comando as lista e sai com erro até serem
corrigidas à mão. Depois de corrigir, rode `reservations:check-integrity` de
novo (com `--fix` se preciso) até ele sair sem erro, e só então o `migrate`:
uma reserva corrigida pode passar a se sobrepor a outra.

Cada cancelamento feito pelo `--fix` fica registrado no motivo da reserva e no
log da aplicação. A regra ignora o status: uma reserva já confirmada pelo
síndico é cancelada se outra mais antiga (mesmo pendente) ocupar o horário, e
o morador não é avisado. Depois do `--fix`, avise os moradores das reservas
listadas como canceladas.

### Dados de demonstração

`php artisan db:seed` cria o condomínio "Residencial Aurora" (blocos, unidades,
áreas comuns, reservas e ocorrências) e usuários de QA com senha `senha123`,
por exemplo `qa.syndic@teste.com`, `qa.company_admin@teste.com`,
`qa.resident@teste.com`, `qa.multi@teste.com` (dois condomínios) e
`qa.superadmin@teste.com`. Veja `database/seeders/DatabaseSeeder.php`.

Para as sessões com usuários há um condomínio de demonstração separado
(`php artisan db:seed --class=DemoSeeder`); o roteiro completo do ambiente de
teste está em [`TESTE-USUARIOS.md`](TESTE-USUARIOS.md).

### Documentação da API (OpenAPI)

Gerada pelo [Scramble](https://scramble.dedoc.co) a partir das rotas,
FormRequests e Resources (dependência de desenvolvimento). Só abre com
`APP_ENV=local` ou `APP_ENV=demo`; nos outros ambientes responde 403.

- `/docs/api`: interface navegável (o "Try it" aceita o token JWT e o header `X-Condo-Id`).
- `/docs/api.json`: o documento OpenAPI 3.1.

Para exportar o JSON (anexo do TCC; a pasta `docs/` não é versionada):

```bash
docker compose exec -T app php artisan scramble:export   # grava docs/api.json
```

## Testes

Os testes de Feature rodam contra PostgreSQL (banco `condominus_test`, forçado
no `phpunit.xml` para nunca tocar o banco de desenvolvimento) e Redis
(databases lógicos separados). Na primeira vez, crie o banco de testes:

```bash
docker compose exec -T db createdb -U root condominus_test
```

Rodar a suíte e o linter:

```bash
docker compose exec -T app php artisan test
docker compose exec -T app ./vendor/bin/pint --test --diff=main   # só arquivos alterados
```

A CI (`.github/workflows/ci.yml`) roda a mesma suíte com Postgres e Redis. O
Pint só verifica os arquivos alterados, porque parte do código é anterior a ele
e ainda não está toda formatada (rodar `pint` na árvore inteira reformataria
arquivos sem relação com a mudança).

Cobertura e mutation testing (métricas da monografia, fora da CI):

```bash
docker compose exec -T app composer test:coverage
docker compose exec -T app composer test:mutate
```

Os dois scripts exigem o PCOV, que não está no `Dockerfile`. Instale só no
container de dev (some quando o container for recriado):

```bash
docker compose exec -T -u root app sh -c 'apt-get update && apt-get install -y $PHPIZE_DEPS && pecl install pcov'
```

O `--min=70` do `test:mutate` vale para o score agregado das classes do
`--path`, não por classe: uma classe isolada pode ficar abaixo de 70% sem o
script falhar. Confira o score por classe na saída.

## Backup do banco

Os dumps ficam em `backup/` (ignorada pelo git). O jeito mais simples é usar
os scripts `scripts/db-backup.sh [rótulo]` e `scripts/db-restore.sh ARQUIVO`
(veja `TESTE-USUARIOS.md`). Os comandos abaixo usam os
valores padrão (`-U root -d condominus`); ajuste se `DB_USERNAME` /
`DB_DATABASE` mudarem.

```bash
# backup manual
mkdir -p backup
docker compose exec -T db pg_dump -U root -d condominus -Fc > backup/condominus_$(date +%F).dump

# restauração
docker compose exec -T db pg_restore -U root -d condominus --clean --if-exists < backup/condominus_AAAA-MM-DD.dump
```

Agendamento sugerido (crontab do host):

```cron
# backup diário às 03h
0 3 * * * cd /caminho/CONDOMINUS && docker compose exec -T db pg_dump -U root -d condominus -Fc > backup/condominus_$(date +\%F).dump
# retenção de 14 dias
30 3 * * * find /caminho/CONDOMINUS/backup -name '*.dump' -mtime +14 -delete
```
