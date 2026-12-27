#!/usr/bin/env bash
# Every few minutes from cron: is everything still working? Silent when it is. Ends with an error when it is not.
#   deploy/health-check.sh /etc/portal/release.conf
set -uo pipefail
conf="${1:?Give the settings file}"
. "$conf"
: "${ROOT:?}" "${HEALTH_URL:?}"
problems="$("$(dirname "$0")/smoke-test.sh" "$conf" | grep '^FAILED' | sed 's/^FAILED  //')"
add() { problems+="${problems:+$'\n'}$1"; }

used="$(df -P "$ROOT" | awk 'NR==2 {print int($5)}')"
[ "$used" -lt "${DISK_LIMIT:-80}" ] || add "The disk is $used% full."
if [ -r /proc/meminfo ]; then
    memory="$(awk '/MemTotal/{t=$2} /MemAvailable/{a=$2} END{print int((t-a)*100/t)}' /proc/meminfo)"
    [ "$memory" -lt "${MEMORY_LIMIT:-90}" ] || add "$memory% of the memory is used."
fi
if [ -n "${BACKUP_DIR:-}" ]; then
    [ -n "$(find "$BACKUP_DIR" -maxdepth 1 -name 'portal-*.tar.enc' -mmin -1560 2>/dev/null | head -1)" ] || add 'There is no backup from the last 26 hours.'
fi
if [[ "$HEALTH_URL" == https://* ]]; then
    host="${HEALTH_URL#https://}"; host="${host%%/*}"; address="$host"
    [[ "$address" == *:* ]] || address="$host:443"
    openssl s_client -connect "${TLS_ADDRESS:-$address}" -servername "${host%%:*}" < /dev/null 2>/dev/null | openssl x509 -noout -checkend 1209600 > /dev/null 2>&1 || add 'The certificate ends within 14 days, or could not be read.'
fi

[ -n "$problems" ] || exit 0
printf '%s\n%s\n' "$(date -u '+%Y-%m-%d %H:%M UTC')" "$problems"
if [ -n "${ALERT_COMMAND:-}" ]; then printf '%s\n%s\n' "$HEALTH_URL" "$problems" | bash -c "$ALERT_COMMAND"; fi
exit 1
