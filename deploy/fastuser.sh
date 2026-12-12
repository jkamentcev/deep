#!/usr/bin/env bash
set -euo pipefail

site=$1
release=$2
test "$(id -un)" = fastuser
test "$site" = /var/www/fastuser/data/www/deep.jk-site.ru
test -f "$release/app.py"
umask 077

config="$HOME/.config/deep/deep.env"
if [[ ! -r "$config" ]]; then
    echo "Missing application settings: $config" >&2
    exit 1
fi
if [[ "$(loginctl show-user "$(id -u)" -p Linger --value)" != yes ]]; then
    echo "Enable systemd lingering for fastuser before deployment" >&2
    exit 1
fi

export XDG_RUNTIME_DIR="/run/user/$(id -u)"
export DBUS_SESSION_BUS_ADDRESS="unix:path=$XDG_RUNTIME_DIR/bus"
systemctl --user show-environment >/dev/null

python3 -m venv "$release/.venv"
"$release/.venv/bin/python" -m pip install --disable-pip-version-check -r "$release/requirements.txt"

current="$site/current"
previous=
if [[ -L "$current" ]]; then
    previous=$(readlink -f "$current")
    [[ "$previous" == "$site/.deep-releases/"* && -d "$previous" ]]
else
    test ! -e "$current"
fi
mkdir -p "$HOME/.config/systemd/user"
cat > "$HOME/.config/systemd/user/deep.service" <<'UNIT'
[Unit]
Description=DEEP web chat

[Service]
Type=simple
WorkingDirectory=/var/www/fastuser/data/www/deep.jk-site.ru/current
EnvironmentFile=%h/.config/deep/deep.env
ExecStart=/var/www/fastuser/data/www/deep.jk-site.ru/current/.venv/bin/python -m uvicorn app:app --host 127.0.0.1 --port 8087
Restart=on-failure
RestartSec=3
NoNewPrivileges=true

[Install]
WantedBy=default.target
UNIT
systemctl --user daemon-reload

switch_release() {
    ln -sfnT "$1" "$site/.deep-next"
    mv -Tf "$site/.deep-next" "$current"
}

healthy() {
    local attempt
    for attempt in {1..20}; do
        if systemctl --user is-active --quiet deep.service &&
           curl -fsS --max-time 2 http://127.0.0.1:8087/health >/dev/null; then
            return 0
        fi
        sleep 1
    done
    return 1
}

switch_release "$release"
if systemctl --user restart deep.service && healthy; then
    systemctl --user enable deep.service
else
    journalctl --user-unit deep.service -n 40 --no-pager || true
    if [[ -n "$previous" ]]; then
        switch_release "$previous"
        systemctl --user restart deep.service
    else
        systemctl --user stop deep.service || true
        unlink "$current"
    fi
    exit 1
fi
