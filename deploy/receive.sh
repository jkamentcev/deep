#!/usr/bin/env bash
set -euo pipefail

site=/var/www/fastuser/data/www/deep.jk-site.ru
state="$HOME/.config/deep"
incoming="$site/.deep-incoming"
releases="$site/.deep-releases"

test "$(id -un)" = fastuser
umask 077
mkdir -p "$state" "$releases"
exec 9>"$state/receive.lock"
flock -n 9 || exit 0

shopt -s nullglob
for archive in "$incoming"/deep-*.tar.gz; do
    filename=${archive##*/}
    if [[ ! "$filename" =~ ^deep-([a-f0-9]{40}|[a-f0-9]{64})-[0-9]+-[0-9]+\.tar\.gz$ ]]; then
        continue
    fi
    release=$(mktemp -d "$releases/${filename%.tar.gz}.XXXXXX")
    if tar -xzf "$archive" -C "$release" --no-same-owner --no-same-permissions &&
       bash "$release/deploy/fastuser.sh" "$site" "$release"; then
        mv -T "$archive" "$state/last-upload.tar.gz"
    else
        mv -T "$archive" "$state/failed-$filename"
        exit 1
    fi
done
