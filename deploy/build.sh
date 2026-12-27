#!/usr/bin/env bash
# Makes one complete build from one commit: PHP packages, built pages and the packages of the collaboration server.
#   deploy/build.sh <output folder> [commit]
set -euo pipefail
out="$(mkdir -p "${1:?Give the output folder}" && cd "$1" && pwd)"
commit="$(git rev-parse --short=12 "${2:-HEAD}")"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
git archive "$commit" | tar -C "$work" -xf -
cd "$work"
composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --quiet
npm ci --silent
npm run build --silent >&2
npm prune --omit=dev --silent
rm -rf tests .github docs .claude .agents information.txt AGENTS.md CLAUDE.md
file="$out/portal-$commit.tar.gz"
tar --exclude='./.env*' -czf "$file" .
(cd "$out" && openssl dgst -sha256 -r "$(basename "$file")" > "$(basename "$file").sha256")
echo "$file"
