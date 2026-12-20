#!/usr/bin/env bash
# Backup do banco do Condominus (#52), em formato custom do pg_dump.
#
#   scripts/db-backup.sh            -> backup/condominus_AAAA-MM-DD_HHMMSS.dump
#   scripts/db-backup.sh antes-P01  -> backup/condominus_AAAA-MM-DD_HHMMSS_antes-P01.dump
#
# Roda o pg_dump dentro do container db, com o usuário e o banco do próprio
# container (POSTGRES_USER / POSTGRES_DB): nenhuma senha passa por aqui.
# A pasta backup/ é ignorada pelo git. As fotos das ocorrências ficam em
# storage/app/private e não entram no dump.
#
# O dump tem dados pessoais dos participantes (telefone, nome, textos): os
# arquivos são criados legíveis só pelo dono.
set -euo pipefail
umask 077

cd "$(dirname "$0")/.."

label="${1:-}"
if [[ -n "$label" && ! "$label" =~ ^[A-Za-z0-9_-]+$ ]]; then
    echo "Rótulo inválido: use só letras, números, - e _." >&2
    exit 1
fi

mkdir -p backup
file="backup/condominus_$(date +%F_%H%M%S)${label:+_$label}.dump"
tmp="$file.partial"

# Grava num arquivo temporário: um dump interrompido não fica com cara de bom.
if ! docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$tmp"; then
    rm -f "$tmp"
    echo "Falha no pg_dump. O container db está rodando? (docker compose ps db)" >&2
    exit 1
fi

mv "$tmp" "$file"
echo "Backup salvo em $file ($(du -h "$file" | cut -f1))."
