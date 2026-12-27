#!/usr/bin/env bash
# Proves that a backup can be used: restores it into a new, separate database, counts, and removes that database.
#   deploy/restore-check.sh /etc/portal/backup.conf [backup file]
# It never touches the database of the portal. See docs/backup-and-recovery.md.
set -euo pipefail
umask 077
. "${1:?Give the settings file}"
: "${BACKUP_DIR:?}" "${PASS_FILE:?}" "${DB_NAME:?}" "${DB_ADMIN:?}"
file="${2:-$(find "$BACKUP_DIR" -maxdepth 1 -name 'portal-*.tar.enc' | sort | tail -1)}"
[ -f "$file" ] || { echo "No backup found." >&2; exit 1; }
connect=(--host="${DB_HOST:-127.0.0.1}" --port="${DB_PORT:-5432}" --username="$DB_ADMIN" --no-password)

expected="$(cut -d' ' -f1 "${file%.tar.enc}.sha256")"
[ "$(openssl dgst -sha256 -r "$file" | cut -d' ' -f1)" = "$expected" ] || { echo "FAILED: the backup file is damaged." >&2; exit 1; }

work="$(mktemp -d)"
target="portal_restore_check_$(date -u +%Y%m%d%H%M%S)_$$"
made=''
clean() { rm -rf "$work"; [ -z "$made" ] || dropdb "${connect[@]}" "$target"; }
trap clean EXIT

openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:$PASS_FILE" -in "$file" | tar -C "$work" -xf -
tar -tzf "$work/files.tar.gz" > /dev/null
grep -q '^APP_KEY=.\+' "$work/env" || { echo "FAILED: the backup has no APP_KEY." >&2; exit 1; }

# createdb fails when the name exists, so nothing can be overwritten.
createdb "${connect[@]}" "$target"
made=yes
pg_restore "${connect[@]}" --dbname="$target" --no-owner --no-privileges --exit-on-error "$work/database.dump"
for table in workspaces users clients articles invoices migrations; do
    printf '%s %s\n' "$table" "$(psql "${connect[@]}" --dbname="$target" -Atc "select count(*) from public.$table")"
done
[ "$(psql "${connect[@]}" --dbname="$target" -Atc 'select count(*) from public.migrations')" -gt 0 ] || { echo "FAILED: the restored database is empty." >&2; exit 1; }
echo "OK: $(basename "$file") can be restored."
