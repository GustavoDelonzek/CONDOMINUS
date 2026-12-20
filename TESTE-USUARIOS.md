# Ambiente de teste com usuários (#52)

Roteiro para subir o Condominus nas sessões de avaliação do TCC (#4): o
painel do síndico, a API, o bot no chip dedicado e o que fazer antes e depois
de cada sessão. Os comandos rodam na raiz deste repositório; o PHP roda só no
container `app`.

## 1. Subir o ambiente

```bash
docker compose up -d --build        # app, nginx, worker, scheduler, db, redis, evolution_api
docker compose ps                   # todos "running"
docker compose exec -T app php artisan migrate
```

| Serviço | Para quê | Endereço no host |
|---|---|---|
| `nginx` | API (`/api/v1`) | http://localhost:8000 (ou a porta do override local) |
| `worker` | filas `bot`, `notifications`, `default` (respostas do bot, avisos ao morador) | — |
| `scheduler` | `schedule:work`: expira conversas e reservas pendentes, conclui reservas, checa a conexão do WhatsApp | — |
| `db` | PostgreSQL 15 | 127.0.0.1:5432 |
| `redis` | cache e filas | 127.0.0.1:6379 |
| `evolution_api` | gateway do WhatsApp | http://127.0.0.1:8080 |

- **Override local.** Se as portas 8000/6379 do host estão ocupadas, um
  `docker-compose.override.yml` local (não versionado) muda as portas
  publicadas, por exemplo a API em `8001`. Dentro da rede do compose nada
  muda (`nginx:80`, `db:5432`, `redis:6379`).
- **Worker e scheduler são obrigatórios.** Sem o worker o bot recebe a
  mensagem e não responde; sem o scheduler as conversas não expiram (a
  telemetria fica com conversas abertas) e o alerta de queda do WhatsApp não
  sai. Depois de mudar código ou `.env`, reinicie os dois:
  `docker compose restart worker scheduler`.
- **E-mail.** O alerta de queda da conexão (#47) vai por e-mail ao síndico.
  Com `MAIL_MAILER=log` ele só aparece em `storage/logs`; para recebê-lo de
  verdade, configure um SMTP no `.env`.
- **Frontend** (repositório `CONDOMINUS-FRONTEND`):

  ```bash
  npm ci
  VITE_API_URL=http://localhost:8000/api npm run dev   # http://localhost:5173
  ```

  Use a porta da API do override, se houver (ex.: `http://localhost:8001/api`).

## 2. Dados de demonstração

```bash
docker compose exec -T app php artisan db:seed --class=DemoSeeder
```

Cria o "Residencial Jardim das Palmeiras" (fuso `America/Sao_Paulo`): blocos
A e B com 16 unidades, Salão de Festas, Churrasqueira e Quadra com períodos
fixos, a síndica de demonstração, 10 moradores fictícios e um histórico de
ocorrências (com timeline) e reservas em todos os status, para o painel e o
resumo terem conteúdo.

- **Login do painel:** `sindico@demo.condominus.test`. A senha é aleatória e
  aparece **uma vez**, na primeira execução; anote. Para trocar depois:

  ```bash
  docker compose exec app php artisan tinker
  >>> App\Models\User::where('email', 'sindico@demo.condominus.test')->first()->update(['password' => 'NOVA_SENHA']);
  ```

- **Idempotente:** rodar de novo não duplica nada nem desfaz mudanças feitas
  no painel. As datas do histórico contam a partir da primeira execução; para
  um histórico "fresco", rode o seed num banco novo perto da data do teste.
- **Telefones fictícios** (`+55 11 90000-01xx`): esses moradores não recebem
  mensagem de verdade. O seed não cria conversas do bot nem mensagens, para
  não misturar dados inventados com a telemetria da avaliação.
- **Participantes:** cadastre cada participante como morador no painel
  (Moradores → Novo, ou importação CSV), com o telefone real dele, numa
  unidade livre. No primeiro contato o bot pede a confirmação da unidade e
  mostra o aviso de privacidade.
- `php artisan db:seed` (sem `--class`) continua criando só os dados de
  desenvolvimento e QA; os dois podem conviver no mesmo banco.

## 3. Conectar o chip na Evolution

Pré-requisitos: `.env.evolution` preenchido (a chave global igual a
`EVOLUTION_API_KEY` do `.env`), `WHATSAPP_PROVIDER=evolution` e a imagem da
Evolution fixada no `docker-compose.yml` (#22). Use o chip dedicado, já em uso
normal há algumas semanas (número novo tem mais chance de bloqueio).

1. Entre no painel como síndico do condomínio de demonstração e abra a tela
   do WhatsApp.
2. Clique em conectar: a API cria a instância na Evolution, configura o
   webhook com um segredo novo e mostra o QR code.
3. No celular do chip: WhatsApp → Dispositivos conectados → Conectar um
   dispositivo → leia o QR code.
4. Confira:

   ```bash
   docker compose exec -T app php artisan whatsapp:health   # "0 not connected"
   ```

5. De outro celular, mande "oi" para o número do chip: o bot deve responder.
   Se não responder, veja `docker compose logs -f worker` e
   `docker compose logs -f evolution_api`.

**O webhook não precisa de túnel** quando a Evolution roda neste compose: ela
chama a API pela rede interna (`APP_INTERNAL_URL`, padrão `http://nginx`).

## 4. Expor por HTTPS (só se precisar)

Precisa de túnel apenas se o painel for aberto em outra máquina (por exemplo,
o participante usa o painel no computador dele) ou se a Evolution rodar fora
deste compose (aí ela precisa de uma URL pública para o webhook, e
`APP_INTERNAL_URL` passa a ser essa URL). Opções, sem custo e sem
recomendação de serviço:

- **Túnel efêmero** (ex.: Cloudflare Quick Tunnel `cloudflared tunnel --url
  http://localhost:8000`, ou o plano gratuito do ngrok): URL nova a cada
  execução; bom para uma sessão.
- **Rede privada** (ex.: Tailscale, com ou sem Funnel): só quem está na rede
  acessa; bom quando o avaliador e o participante usam máquinas conhecidas.
- **VPS própria + `ssh -R`** com um proxy reverso e certificado (Let's
  Encrypt) na VPS: URL fixa.

Cuidados: exponha só a API (nginx) e o frontend; **nunca** a Evolution
(8080), o Postgres ou o Redis. Com a API num endereço público, gere o build
do frontend apontando para ela (`VITE_API_URL=https://…/api npm run build`) e
sirva o `dist/`, ou rode o `npm run dev` atrás do mesmo túnel. A senha do
síndico de demonstração é aleatória justamente por isso.

## 5. Backup e restauração

```bash
scripts/db-backup.sh antes-P01                         # backup/condominus_<data>_<hora>_antes-P01.dump
scripts/db-restore.sh backup/condominus_….dump         # pede confirmação; --yes para pular
```

- Os dumps ficam em `backup/` (ignorada pelo git). Copie-os para fora da
  máquina ao fim do dia.
- O restore faz antes um backup de segurança (`antes-restore`), para o worker
  e o scheduler durante a restauração, limpa o cache do painel e sobe os dois
  de novo.
- O dump cobre só o banco. As fotos das ocorrências ficam em
  `storage/app/private/condos/`; se quiser guardá-las:
  `tar czf backup/fotos_$(date +%F).tgz storage/app/private/condos`.
- Restaurar um dump antigo depois de rodar migrations novas deixa as tabelas
  novas de fora do `--clean`: rode `php artisan migrate` em seguida.

## 6. Checklist de cada sessão

**Antes**

- [ ] TCLE assinado pelo participante (#33).
- [ ] `docker compose ps`: app, nginx, worker, scheduler, db, redis e
      evolution_api rodando.
- [ ] `php artisan whatsapp:health` com o chip conectado; mensagem de teste
      respondida pelo bot.
- [ ] `scripts/db-backup.sh antes-PXX`.
- [ ] Participante cadastrado como morador e rotulado para a telemetria
      (o rótulo vai também no SUS/CUQ; o telefone não):

      ```bash
      docker compose exec -T app php artisan telemetry:label "+55 11 9XXXX-XXXX" P01 --condominium=<id do condomínio>
      ```

- [ ] Nenhuma conversa aberta sobrando de testes anteriores:
      `php artisan bot:expire-conversations`.
- [ ] Painel aberto e logado como síndico; tarefas T1–T5 e S1–S3 impressas.

**Depois**

- [ ] Esperar 30 min sem mensagens (ou o scheduler fechar as conversas) e rodar
      `php artisan bot:expire-conversations`, para nenhuma conversa ficar de
      fora do export.
- [ ] Exportar a telemetria só dos participantes rotulados (CSV anonimizado,
      sem telefone, nome nem texto livre; `TELEMETRY_EXPORT_SALT` fixo durante
      toda a avaliação):

      ```bash
      docker compose exec -T app php artisan telemetry:export --labelled --condominium=<id> --from=AAAA-MM-DD
      ```

      Os arquivos ficam em `storage/app/private/exports`.
- [ ] `scripts/db-backup.sh depois-PXX` e cópia dos dumps e exports para fora
      da máquina.
- [ ] Anotar problemas observados (falhas do bot, travamentos) para a lista de
      correções.
- [ ] Se o participante não continua no teste, desativar o vínculo dele no
      painel (Moradores → desativar).

## 7. Marco "pronto para teste com usuários" (plano de execução §7)

- [ ] Parecer do CEP ou dispensa formal, e TCLE impresso (#33)
- [ ] Protocolo curto e "Meus pedidos" (#35, #28)
- [ ] Telefone tolerante ao nono dígito e fuso correto (#38, #37)
- [ ] Reserva com datas livres e sem reserva dupla (#41, #10, #42)
- [ ] Retorno ao morador com status, ligado por padrão (#16)
- [ ] "Falar com o síndico" honesto (#12)
- [ ] Foto funcionando, ou T1 reescrita sem foto (#11)
- [ ] Confirmação de unidade e aviso de privacidade (#44, #6)
- [ ] Home sem dado inventado (FRONT #3)
- [ ] Telemetria exportando CSV (#48)
- [ ] Seed, chip dedicado, Evolution fixada, tag `v1.0-teste`
- [ ] Ensaio com 1 ou 2 pessoas feito e corrigido

O código fica pronto na S8. Depois da tag `v1.0-teste`, o ambiente roda na
tag congelada e o banco só recebe migrations novas (nada de reescrever
migrations nem `migrate:fresh` no banco da avaliação).
