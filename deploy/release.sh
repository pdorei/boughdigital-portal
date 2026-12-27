#!/usr/bin/env bash
# Puts a finished build live and goes back by itself when it does not answer. Run on the server.
#   deploy/release.sh /etc/portal/release.conf portal-<commit>.tar.gz
#   deploy/release.sh /etc/portal/release.conf --back
# Order: checksum, unpack, settings, backup, migrate, switch, reload, health, smoke test, and back when one fails.
# See docs/deployment-strategy.md.
set -euo pipefail
. "${1:?Give the settings file}"
build="${2:?Give the build, or --back}"
: "${ROOT:?}" "${HEALTH_URL:?}" "${BACKUP_COMMAND:?}" "${RELOAD_COMMAND:?}"
KEEP="${KEEP:-5}"
exec 9> "$ROOT/.release.lock"
if command -v flock > /dev/null; then flock -n 9 || { echo "Another release is running." >&2; exit 1; }; fi

point() { ln -sfn "$1" "$ROOT/current.new" && php -r 'exit(rename($argv[1], $argv[2]) ? 0 : 1);' "$ROOT/current.new" "$ROOT/current"; }
healthy() {
    for _ in 1 2 3 4 5 6 7 8 9 10; do
        curl --fail --silent --max-time 5 --output /dev/null "$HEALTH_URL" && return 0
        sleep 1
    done
    return 1
}
# Each step is checked by hand: inside an "if" bash does not stop at the first error by itself.
switch_to() {
    (cd "$1" && php artisan config:cache && php artisan route:cache && php artisan view:cache) > /dev/null || return 1
    point "$1" || return 1
    bash -c "$RELOAD_COMMAND"
}
smoke() { [ -z "${SMOKE_COMMAND:-}" ] || bash -c "$SMOKE_COMMAND"; }
# Whatever stops the script half way, people are never left with "being updated".
down=''
open_again() { [ -z "$down" ] || (cd "$ROOT/current" && php artisan up) > /dev/null || true; }
trap open_again EXIT
previous="$(readlink "$ROOT/current" || true)"

if [ "$build" = --back ]; then
    target="$(cat "$ROOT/previous")"
    [ -d "$target" ] || { echo "There is no earlier release." >&2; exit 1; }
    switch_to "$target"
    (cd "$target" && php artisan up) > /dev/null
    healthy || { echo "The earlier release does not answer either." >&2; exit 1; }
    echo "$previous" > "$ROOT/previous"
    echo "Back on $(basename "$target"). The database was not changed."
    exit 0
fi

[ "$(openssl dgst -sha256 -r "$build" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$build.sha256")" ] || { echo "The build is damaged." >&2; exit 1; }
release="$ROOT/releases/$(date -u +%Y%m%d%H%M%S)-$(basename "$build" .tar.gz)"
mkdir -p "$release"
tar -C "$release" -xzf "$build"
for need in vendor/autoload.php public_html/build/manifest.json artisan; do
    [ -f "$release/$need" ] || { echo "The build has no $need. Nothing was changed." >&2; exit 1; }
done
ln -s "$ROOT/shared/.env" "$release/.env"
rm -rf "$release/storage"
ln -s "$ROOT/shared/storage" "$release/storage"
[ ! -d "$ROOT/shared/storage/app/public" ] || ln -sfn "$ROOT/shared/storage/app/public" "$release/public_html/storage"
# Wrong settings stop the release here, while nothing has changed.
(cd "$release" && php artisan portal:check-config --before-migration) || { rm -rf "$release"; echo "The settings are not right. Nothing was changed." >&2; exit 1; }

bash -c "$BACKUP_COMMAND"
# From here on the portal says it is being updated, and the workers start nothing new.
if [ -n "$previous" ]; then down=yes; (cd "$previous" && php artisan down --retry=30); fi
if ! (cd "$release" && php artisan migrate --force --no-interaction ${MIGRATE_OPTIONS:-} && php artisan portal:check-config); then
    echo "The migration or the check after it failed. The earlier release is still live." >&2
    exit 1
fi
if switch_to "$release" && (cd "$release" && php artisan up) > /dev/null && healthy && smoke; then
    down=''
    [ -z "$previous" ] || echo "$previous" > "$ROOT/previous"
    # Keeps the newest ones, and never removes the one that is live or the one to go back to.
    find "$ROOT/releases" -mindepth 1 -maxdepth 1 -type d | sort -r | tail -n "+$((KEEP + 1))" | while read -r old; do
        [ "$old" = "$release" ] || [ "$old" = "$previous" ] || rm -rf "$old"
    done
    echo "Live: $(basename "$release")"
    exit 0
fi
if [ -n "$previous" ]; then
    switch_to "$previous" || echo "Restarting the earlier release gave an error. Look at it now." >&2
    open_again
    healthy || echo "The earlier release does not answer either. Look at it now." >&2
    echo "The new release did not pass its checks. Back on $(basename "$previous"). New tables and columns stay." >&2
else
    echo "The new release did not pass its checks, and there is no earlier one." >&2
fi
exit 1
