#!/usr/bin/env bash
# Daily backup: database, private files and .env, encrypted. See docs/backup-and-recovery.md.
#   deploy/backup.sh /etc/portal/backup.conf
set -euo pipefail
umask 077
. "${1:?Give the settings file}"
: "${PORTAL_DIR:?}" "${BACKUP_DIR:?}" "${PASS_FILE:?}" "${DB_NAME:?}" "${DB_OWNER:?}"
KEEP_DAYS="${KEEP_DAYS:-30}"
[ -s "$PASS_FILE" ] || { echo "The passphrase file is missing or empty." >&2; exit 1; }

mkdir -p "$BACKUP_DIR"
name="portal-$(date -u +%Y%m%d-%H%M%S)"
work="$(mktemp -d "$BACKUP_DIR/.work.XXXXXX")"
trap 'rm -rf "$work"' EXIT

# As the owner. As the portal's own login pg_dump stops with an error instead of leaving rows out.
# The password comes from ~/.pgpass, never from the command line.
pg_dump --host="${DB_HOST:-127.0.0.1}" --port="${DB_PORT:-5432}" --username="$DB_OWNER" --no-password --format=custom --file="$work/database.dump" "$DB_NAME"
pg_restore --list "$work/database.dump" > /dev/null
tar -C "$PORTAL_DIR" -czf "$work/files.tar.gz" storage/app
cp "$PORTAL_DIR/.env" "$work/env"

tar -C "$work" -cf - database.dump files.tar.gz env | openssl enc -aes-256-cbc -salt -pbkdf2 -iter 600000 -pass "file:$PASS_FILE" -out "$BACKUP_DIR/$name.tar.enc.part"
mv "$BACKUP_DIR/$name.tar.enc.part" "$BACKUP_DIR/$name.tar.enc"
(cd "$BACKUP_DIR" && openssl dgst -sha256 -r "$name.tar.enc" > "$name.sha256")

# A copy in another place. Without it a lost server loses its backups too.
if [ -n "${OFFSITE_COMMAND:-}" ]; then
    BACKUP_FILE="$BACKUP_DIR/$name.tar.enc" CHECKSUM_FILE="$BACKUP_DIR/$name.sha256" bash -c "$OFFSITE_COMMAND"
else
    echo "Warning: OFFSITE_COMMAND is not set, so this backup exists only on this server." >&2
fi

# Only after a complete new backup, and only files this script made.
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'portal-????????-??????.*' -mtime "+$KEEP_DAYS" -delete
echo "$BACKUP_DIR/$name.tar.enc"
