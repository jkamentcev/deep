#!/usr/bin/env bash
set -euo pipefail

root=$1
release=$2
test -r "$root/.env"
test -f "$release/compose.yaml"
export DEEP_ENV_FILE="$root/.env"

start() {
    docker compose --env-file "$root/.env" -p deep -f "$1/compose.yaml" \
        up -d --build --wait --wait-timeout 120
}

if ! start "$release"; then
    docker compose --env-file "$root/.env" -p deep -f "$release/compose.yaml" \
        logs --no-color --tail=60 app || true
    if test -L "$root/current"; then
        start "$(readlink -f "$root/current")"
    else
        docker compose --env-file "$root/.env" -p deep -f "$release/compose.yaml" down
    fi
    exit 1
fi

ln -sfn "$release" "$root/next"
mv -Tf "$root/next" "$root/current"
