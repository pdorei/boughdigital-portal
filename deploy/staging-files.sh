#!/usr/bin/env bash
# Writes the server files for staging from the examples, with every name, port, user and folder different.
#   deploy/staging-files.sh <output folder> [address of staging]
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
out="${1:?Give the output folder}"
host="${2:-staging.example.com}"
mkdir -p "$out"
for name in nginx.conf php-fpm.conf supervisor.conf cron logrotate release.conf; do
    sed -E \
        -e "s#portal\.example\.com#$host#g" \
        -e 's#(/srv|/etc|/var/log|/var/backups)/portal#\1/portal-staging#g' \
        -e 's#/run/php/portal\.sock#/run/php/portal-staging.sock#g' \
        -e 's#(127\.0\.0\.1:|port=)8080#\18081#g; s#127\.0\.0\.1:6402#127.0.0.1:6403#g' \
        -e 's#/portal\.(access|error)\.log#/portal-staging.\1.log#g; s#portal_tls#portal_staging_tls#g' \
        -e 's#portal-(horizon|reverb|collaboration)#portal-staging-\1#g; s#^\[portal\]#[portal-staging]#' \
        -e 's#^(user ?= ?|group = )portal$#\1portal-staging#; s#^([-0-9*/ ]+)portal  #\1portal-staging  #; s#su portal portal#su portal-staging portal-staging#' \
        "$here/$name.example" > "$out/$name"
done
cp "$here/env.staging.example" "$out/env"
echo "Written to $out. Fill in env, and add who may visit to nginx.conf: see docs/staging.md."
