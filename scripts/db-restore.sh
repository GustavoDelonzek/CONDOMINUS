#!/usr/bin/env bash
# Restaura um backup feito por scripts/db-backup.sh (#52).
#
#   scripts/db-restore.sh backup/condominus_AAAA-MM-DD_HHMMSS.dump [--yes]
#
# Apaga o conteúdo atual do banco e põe o do arquivo no lugar. Antes, faz um
# backup de segurança (rótulo "antes-restore") e para o worker e o scheduler,
# para nenhum job gravar no meio; no fim, sobe os dois de novo.
set -euo pipefail

file="${1:-}"
confirmed="${2:-}"

if [[ -z "$file" || ! -f "$file" ]]; then
    echo "Uso: scripts/db-restore.sh backup/ARQUIVO.dump [--yes]" >&2
    [[ -n "$file" ]] && echo "Arquivo não encontrado: $file" >&2
    exit 1
fi

# Caminho absoluto antes do cd: vale um caminho relativo a qualquer pasta.
file="$(cd "$(dirname "$file")" && pwd)/$(basename "$file")"

cd "$(dirname "$0")/.."

if [[ "$confirmed" != "--yes" ]]; then
    read -r -p "Isso substitui TODO o banco atual por $file. Continuar? [s/N] " answer
    [[ "$answer" =~ ^[sS]$ ]] || { echo "Cancelado."; exit 1; }
fi

scripts/db-backup.sh antes-restore

echo "Parando worker e scheduler..."
docker compose stop worker scheduler

restart() {
    echo "Subindo worker e scheduler..."
    docker compose start worker scheduler
}
trap restart EXIT

docker compose exec -T db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists --no-owner --single-transaction' < "$file"

# O painel guarda o resumo em cache (#32): sem isso, mostra números de antes.
docker compose exec -T app php artisan cache:clear

echo "Banco restaurado a partir de $file."
