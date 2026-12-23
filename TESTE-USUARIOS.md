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
| `scheduler` | `schedule:work`: expira conversas e reservas pendentes, conclui reservas, lembra reservas na véspera, checa a conexão do WhatsApp | — |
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
  sai. Depois de mudar código, `.env` ou o `docker-compose.yml`, recrie os
  containers com `docker compose up -d` (de novo, com `--build` se o
  `Dockerfile` mudou). **Não use `docker compose restart`**: ele reinicia o
  container antigo e não aplica mudança de `command`, de variáveis nem de
  imagem — no teste manual o worker continuou ouvindo só a fila `default` e
  o bot não respondia (as respostas vão pela fila `bot`). Para recriar só os
  dois: `docker compose up -d --force-recreate worker scheduler`.
- **Confira o command do worker** depois de subir:

  ```bash
  docker inspect condominus-worker --format '{{join .Config.Cmd " "}}'
  # deve conter: --queue=bot,notifications,default
  ```

  Se aparecer outra lista de filas, o container é antigo: rode
  `docker compose up -d --force-recreate worker`.
- **Atualizou o código (git pull, merge)? Reinicie o worker.** O código
  da aplicação é montado no container, então `up -d` não recria nada se só
  o código mudou, e o worker é um processo longo que mantém o código antigo
  em memória. No teste manual, depois de um merge, a confirmação de reserva
  falhou com "Call to undefined method" e a reserva não foi gravada. Rode:

  ```bash
  docker compose exec app php artisan queue:restart
  ```

  O worker termina o job atual e volta com o código novo (o container sobe
  de novo sozinho). O scheduler roda cada comando num processo novo e não
  precisa disso.
- **E-mail.** O alerta de queda da conexão (#47) vai por e-mail ao síndico.
  Com `MAIL_MAILER=log` ele só aparece em `storage/logs`; para recebê-lo de
  verdade, configure um SMTP no `.env`.
- **Frontend** (repositório `CONDOMINUS-FRONTEND`):

  ```bash
  npm ci
  VITE_API_URL=http://localhost:8000/api npm run dev   # http://localhost:5173
  ```

  Use a porta da API do override, se houver (ex.: `http://localhost:8001/api`).
  O painel também pode estar em outra porta: se a 5173 estiver ocupada, o
  Vite sobe na próxima livre (5174, …) e o endereço certo é o que o
  `npm run dev` imprime. Confira as portas publicadas com `docker compose ps`.

## 2. Dados de demonstração

```bash
docker compose exec -T app php artisan db:seed --class=DemoSeeder
```

Cria o "Residencial Jardim das Palmeiras" (fuso `America/Sao_Paulo`): blocos
A e B com 16 unidades, Salão de Festas, Churrasqueira e Quadra com períodos
fixos, a síndica de demonstração, 10 moradores fictícios, 1 porteiro fictício
(Rogério, `+55 11 90000-0111`, sem login no painel) e um histórico de
ocorrências (com timeline) e reservas em todos os status, para o painel e o
resumo terem conteúdo.

- **Login do painel:** `sindico@demo.condominus.test`. A senha é aleatória e
  aparece **uma vez**, na primeira execução; anote. Para trocar depois:

  ```bash
  docker compose exec app php artisan tinker
  >>> App\Models\User::where('email', 'sindico@demo.condominus.test')->first()->update(['password' => 'NOVA_SENHA']);
  ```

- **Idempotente:** rodar de novo não duplica o histórico nem desfaz mudanças
  feitas no painel (quem foi removido no painel não volta). As datas do
  histórico contam a partir da primeira execução.
- **Reservas futuras se renovam a cada execução.** O scheduler expira um
  pedido pendente 48h depois de feito, então a fila de aprovação do seed
  (2 pedidos do Salão) some em até dois dias. **Rode o seed de novo antes de
  cada sessão**: ele recria os pedidos pendentes e as reservas confirmadas
  futuras que não estão mais de pé, com datas contadas a partir de agora (num
  dia livre, se um participante já ocupou o período).
- **Telefones fictícios** (`+55 11 90000-01xx`): esses moradores não recebem
  mensagem de verdade. O seed não cria conversas do bot nem mensagens, para
  não misturar dados inventados com a telemetria da avaliação. Mas qualquer
  aviso a eles tenta sair pelo chip: quando o scheduler expira um pedido do
  seed, ou quando o síndico responde ou muda o status de um item do seed com
  o aviso ao morador ligado, fica uma tentativa de envio falha (e
  `notification_failed` na timeline). Nas tarefas S1/S2, use itens criados
  pelo participante ou desmarque o aviso ao morador. O export `--labelled`
  não inclui esses números.
- **Síndica sem aviso de ocorrência nova:** o telefone dela também é
  fictício, então o seed deixa "avisar novas ocorrências" desligado. Para
  receber os avisos, troque o telefone da síndica pelo seu e ligue a opção.
- **Participantes:** cadastre cada participante como morador no painel
  (Moradores → Novo, ou importação CSV), com o telefone real dele, numa
  unidade livre. No primeiro contato o bot pede a confirmação da unidade e
  mostra o aviso de privacidade.
- **Escopo do porteiro (#90):** usa só o bot, sem unidade e sem painel.
  Pode registrar ocorrência (de portaria ou área comum; no painel aparece
  "Portaria" no lugar da unidade e o síndico é avisado como nas demais), ver
  as próprias ocorrências em "Meus pedidos" e falar com o síndico. Não faz
  reserva: o menu dele não mostra a opção, e pedir uma responde "A reserva é
  feita pelos moradores". Quem é morador e porteiro no mesmo condomínio fala
  com o bot como morador da unidade.
- **Passo opcional "Porteiro":** se um participante fizer o papel de
  porteiro, cadastre-o no painel (Moradores → Novo, papel Porteiro, sem
  unidade) com o telefone real dele. No primeiro contato o bot confirma o
  cadastro como "Portaria" e mostra o aviso de privacidade; depois o menu
  tem 1 Ocorrência, 2 Meus pedidos e 3 Falar com o síndico. Rotule-o para a
  telemetria como os demais. O porteiro do seed tem telefone fictício e não
  recebe mensagens.
- **Lembrete na véspera (#89):** de hora em hora o scheduler manda ao
  morador um lembrete de cada reserva confirmada que começa entre 20h e 28h
  à frente, uma vez só, entre 08:00 e 21:00 no fuso do condomínio (a das
  08:00 também pega as reservas cuja janela caiu de madrugada). O texto traz
  o protocolo, a área, o dia e o horário e, se ainda der para cancelar pela
  regra da área, até quando e como ("menu" e 3 - Meus Pedidos). Para ver no
  ensaio sem esperar a hora cheia, com uma reserva confirmada para amanhã:

  ```bash
  docker compose exec -T app php artisan reservations:remind
  ```

  As reservas confirmadas do seed também são lembradas: como os telefones são
  fictícios, fica uma tentativa de envio falha, como nos outros avisos.
- **AVISO — comunicados (#17): nunca dispare um comunicado em massa no chip
  do teste.** Um comunicado vai para todos os moradores ativos do condomínio
  (ou do bloco), um por vez, de 20 a 45 s entre um e outro, entre 08:00 e
  20:00 e até 50 por dia por condomínio (`ANNOUNCEMENTS_DAILY_MESSAGES`). É o
  maior risco de banimento do número, e o chip do teste não pode cair no meio
  das sessões. Comunicados não fazem parte das tarefas da avaliação; se for
  demonstrar, use um segundo chip, num condomínio com só um ou dois
  telefones reais. Os moradores do seed têm telefones fictícios: um
  comunicado para "todos" ainda tentaria sair pelo chip para cada um deles.
  A resposta "1" (leitura) e "PARAR" (parar de receber) não entram na
  telemetria.
- `php artisan db:seed` (sem `--class`) continua criando só os dados de
  desenvolvimento e QA; os dois podem conviver no mesmo banco.

## 3. Conectar o chip na Evolution

Pré-requisitos: `.env.evolution` preenchido (a chave global igual a
`EVOLUTION_API_KEY` do `.env`), `WHATSAPP_PROVIDER=evolution` e a imagem da
Evolution fixada no `docker-compose.yml` (#22). Use o chip dedicado, já em uso
normal há algumas semanas (número novo tem mais chance de bloqueio).

0. **Remova instâncias antigas da Evolution.** Cada condomínio usa uma
   instância `condo-<id do condomínio>`. Uma instância de um teste anterior
   (outro condomínio, banco recriado) que ainda tenha o mesmo chip conectado
   disputa a sessão com a nova: o log da Evolution mostra
   `conflict: replaced` e as mensagens chegam à instância errada (ou a
   nenhuma). Antes de conectar, liste as instâncias e as do banco (precisa
   do `jq` no host):

   ```bash
   # instâncias na Evolution (nome, estado e número conectado)
   curl -s http://127.0.0.1:8080/instance/fetchInstances \
     -H "apikey: $(grep '^AUTHENTICATION_API_KEY=' .env.evolution | cut -d= -f2-)" \
     | jq -r '.[] | [.name, .connectionStatus, (.ownerJid // "-")] | @tsv'

   # instâncias que o banco conhece (a do condomínio do teste deve estar aqui)
   docker compose exec -T app php artisan tinker --execute \
     'App\Models\WhatsappInstance::all(["condominium_id","instance_id","status"])->each(fn ($i) => print("$i->condominium_id $i->instance_id $i->status\n"));'
   ```

   A terceira coluna da Evolution é o número real do chip: não cole essa
   saída em issues nem a deixe aparecer em prints ou gravações do ensaio.

   Remova da Evolution toda instância que **não** é a do condomínio do
   teste (troque `condo-<id>` pelo nome listado; o id é um UUID):

   ```bash
   KEY="$(grep '^AUTHENTICATION_API_KEY=' .env.evolution | cut -d= -f2-)"
   curl -s -X DELETE http://127.0.0.1:8080/instance/logout/condo-<id> -H "apikey: $KEY"  # se não estiver conectada, devolve erro: ignore e siga para o delete
   curl -s -X DELETE http://127.0.0.1:8080/instance/delete/condo-<id> -H "apikey: $KEY"
   ```

   Instância criada antes da #97 ainda recebe mensagens de grupos. Antes de
   conectar o chip, ligue o filtro nela (as novas já nascem com ele):

   ```bash
   curl -s -X POST http://127.0.0.1:8080/settings/set/condo-<id> \
     -H "apikey: $KEY" -H 'Content-Type: application/json' \
     -d '{"rejectCall":false,"groupsIgnore":true,"alwaysOnline":false,"readMessages":false,"readStatus":false,"syncFullHistory":false}'
   ```

   A linha de outro condomínio no banco pode ficar: ela não atrapalha o
   teste. Só não espere que aquele condomínio reconecte pelo painel, porque
   o painel não recria na Evolution uma instância que o banco já conhece. O
   estado que vale para decidir é o da Evolution; o `status` do banco pode
   estar defasado (ex.: `connecting` na Evolution e `close` no banco).

   No celular do chip, confira em Dispositivos conectados que sobrou no
   máximo um aparelho "Evolution"/navegador; desconecte os demais.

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

- Os dumps ficam em `backup/` (ignorada pelo git), legíveis só pelo seu
  usuário. Copie-os para fora da máquina ao fim do dia.
- **Os dumps têm dados pessoais** (telefone e nome dos participantes, textos
  livres; LGPD): guarde-os só em armazenamento privado ou criptografado e
  nunca os envie junto com os dados do TCC (esses são só os exports
  anonimizados).
- O restore faz antes um backup de segurança (`antes-restore`), para o worker
  e o scheduler durante a restauração, limpa o cache do painel e sobe os dois
  de novo.
- O dump cobre só o banco. As fotos das ocorrências ficam em
  `storage/app/private/condos/`; se quiser guardá-las:
  `tar czf backup/fotos_$(date +%F).tgz storage/app/private/condos`.
- Restaure com as filas vazias: jobs que já estavam no Redis voltam a rodar
  quando o worker sobe e podem apontar para linhas que o dump não tem. Se
  houver jobs pendentes, limpe-os antes (uma fila por vez):

  ```bash
  for q in bot notifications default; do
      docker compose exec -T app php artisan queue:clear redis --queue=$q --force
  done
  ```
- Restaure na mesma versão do código em que o dump foi feito (a tag
  `v1.0-teste`). Com migrations mais novas, o restore pode falhar (uma tabela
  nova com chave estrangeira para uma tabela do dump) e desfazer tudo, sem
  estragar o banco atual, porque roda numa única transação.

## 6. Checklist de cada sessão

**Antes**

- [ ] TCLE assinado pelo participante (#33).
- [ ] `docker compose ps`: app, nginx, worker, scheduler, db, redis e
      evolution_api rodando.
- [ ] Containers recriados com `docker compose up -d` (não `restart`) e o
      command do worker com `--queue=bot,notifications,default` (seção 1).
- [ ] `php artisan queue:restart` depois da última atualização do código
      (seção 1).
- [ ] Só a instância `condo-<id>` do condomínio do teste na Evolution
      (seção 3, passo 0).
- [ ] `php artisan whatsapp:health` com o chip conectado; mensagem de teste
      respondida pelo bot.
- [ ] `scripts/db-backup.sh antes-PXX`.
- [ ] `php artisan db:seed --class=DemoSeeder`, para a fila de aprovação e as
      reservas futuras do seed estarem de pé (pedidos pendentes expiram em 48h).
- [ ] Participante cadastrado como morador e rotulado para a telemetria
      (o rótulo vai também no SUS/CUQ; o telefone não):

      ```bash
      docker compose exec -T app php artisan telemetry:label "+55 11 9XXXX-XXXX" P01 --condominium=<id do condomínio>
      ```

- [ ] Nenhum comunicado pendente no condomínio do teste (seção 2):
      `GET /v1/announcements` sem `counts.pending` acima de zero.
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

      Como ler as medidas (#98, #99):

      | Coluna | O que mede |
      |---|---|
      | `started_at` | momento em que a tarefa foi escolhida (no menu ou com *síndico*) |
      | `duration_seconds` | da escolha até o fim da tarefa; no abandono, inclui os 30 min de espera |
      | `active_seconds` | da escolha até a última mensagem da tarefa |
      | `resident_messages`, `invalid_inputs` | mensagens e erros a partir da escolha, inclusive ela |
      | `seconds_before_task` | da abertura da conversa até a escolha: menu, primeiro acesso ou pausa desde a tarefa anterior |

      Em "Meus pedidos", ver o status já conta como `completed`, e o tempo e as
      mensagens vão até ele aparecer. Só seguem adiante quando o participante
      conclui outra ação (informação adicionada, reserva cancelada) ou ela é
      recusada; começar uma e desistir não conta.
      Se *síndico* for digitado no meio de uma tarefa, essa mensagem conta na
      tarefa deixada, não na nova. Em `rating` (a pergunta parte do bot), o tempo
      até a primeira resposta está em `seconds_before_task`.
      Tarefas feitas antes desta medição saem com as medidas em branco e ficam
      fora das médias.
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
