#!/usr/bin/env bash
# Asks the live portal the questions that show whether a release works. Changes nothing and signs nobody in.
#   deploy/smoke-test.sh /etc/portal/release.conf
set -uo pipefail
. "${1:?Give the settings file}"
: "${ROOT:?}" "${HEALTH_URL:?}"
base="${HEALTH_URL%/up}"
failed=0
good() { printf 'ok      %s\n' "$1"; }
bad() { printf 'FAILED  %s\n' "$1"; failed=1; }
status() { curl --silent --output /dev/null --max-time 15 --write-out '%{http_code}' "$@"; }
is() { local got; got="$(status "${@:3}")"; [[ "$got" =~ ^($2)$ ]] && good "$1" || bad "$1: got $got, expected $2"; }
# Parts that were just restarted get up to 30 seconds.
soon() { local text="$1"; shift; for _ in $(seq 1 15); do "$@" > /dev/null 2>&1 && { good "$text"; return; }; sleep 2; done; bad "$text"; }
artisan() { (cd "$ROOT/current" && php artisan "$@" --no-interaction 2>&1); }
socket() { [ "$(status --http1.1 --max-time 4 -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: MDEyMzQ1Njc4OWFiY2RlZg==' -H "Origin: $base" "$base$1")" = 101 ]; }

is 'The portal runs' 200 "$HEALTH_URL"
is 'The sign-in page opens' 200 "$base/login"
page="$(curl --silent --max-time 15 "$base/login")"
asset="$(grep -oE '/build/assets/[^"]+\.js' <<< "$page" | head -1)"
if [ -n "$asset" ]; then is 'Its script loads' 200 "$base$asset"; else bad 'The sign-in page names no script'; fi
is 'Visitors do not get in' '302|401' "$base/admin/dashboard"
is 'Settings cannot be downloaded' '403|404' "$base/.env"
is 'Private files cannot be downloaded' '403|404' "$base/storage/app/private/"
is 'The writing server’s entrance is closed to visitors' '401|403|404|405' --request POST "$base/collaboration/open"
if [[ "$base" == https://* ]]; then
    curl --silent --head --max-time 15 "$base/login" | grep -qi '^strict-transport-security:' && good 'Browsers are told to use HTTPS' || bad 'Browsers are not told to use HTTPS'
fi
[ "$(cd "$ROOT/current" && php artisan config:show app.debug 2>/dev/null | grep -c 'true')" = 0 ] && good 'Error pages show no details' || bad 'APP_DEBUG is on'
pending="$(artisan migrate:status --pending)"
grep -q 'No pending migrations' <<< "$pending" && good 'The database is up to date' || bad 'Migrations are waiting'
artisan portal:rls status > /dev/null && good 'Row-level security is active' || bad 'Row-level security is not active'
[ "${HORIZON:-}" != yes ] || soon 'The workers run' bash -c "cd '$ROOT/current' && php artisan horizon:status | grep -q 'is running'"
if [ "${REVERB:-}" = yes ]; then
    key="$(cd "$ROOT/current" && php artisan config:show broadcasting.connections.reverb.key 2>/dev/null | awk 'NF {key=$NF} END {print key}')"
    soon 'Live updates connect' socket "/app/$key?protocol=7&client=smoke&version=1"
fi
if [ -n "${COLLABORATION_HEALTH:-}" ]; then
    soon 'Writing together runs' curl --fail --silent --max-time 5 "$COLLABORATION_HEALTH"
    soon 'Writing together connects' socket /collaborate
fi
exit "$failed"
