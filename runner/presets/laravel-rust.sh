#!/usr/bin/env bash
# Preset hooks for a Laravel Rust application (github.com/laravel/rust); a site uses them with build/activate = preset:laravel-rust.
#
# The release holds the compiled Linux program at its top level (cargo build --release: target/release/<name>, any
# name), next to public/ (with public/build/ from npm run build), resources/views/ and, with server-side rendering,
# bootstrap/ssr/. .env and storage/ are shared between releases. The program listens on SERVER_HOST:SERVER_PORT of
# shared/.env (default 127.0.0.1:8000); the web server (aaPanel: reverse proxy) forwards the domain to it.
#
#   build         in releases/<version>, before the switch: find the program, run <program> migrate --force as the web
#                 user (a failed migration stops the deploy; the running version keeps serving, so migrations must stay
#                 compatible with it)
#   activate      after the switch: systemd unit laravel-rust-<site> runs the program of current/ from current/ as the
#                 web user; restarted on every deploy and rollback
#   adopt-revert  after a failed adoption: stop and remove that unit
#   hosting       a site installed through the agent file on this server: the same unit runs the agent's script
#                 (ROLLOUT_KEEPER, see RA_KEEPER in runner/agent/rollout-agent.php), which runs the program
#
# Variables from the runner: ROLLOUT_SITE ROLLOUT_SITE_DIR ROLLOUT_RELEASE_DIR ROLLOUT_SHARED_DIR ROLLOUT_CURRENT_DIR
#                            ROLLOUT_WEB_USER ROLLOUT_VERSION
set -euo pipefail

PHASE="${1:-}"
UNIT="laravel-rust-$ROLLOUT_SITE"
UNIT_FILE="/etc/systemd/system/$UNIT.service"
MARK="# Managed by Arsika Rollout Manager (preset laravel-rust)"

as_web_user() {   # run a command as the web server user (files it creates, e.g. a SQLite database, stay writable)
    if [ -n "${ROLLOUT_WEB_USER:-}" ] && id -u "$ROLLOUT_WEB_USER" >/dev/null 2>&1 && [ "$(id -u)" = "0" ]; then
        if command -v runuser >/dev/null 2>&1; then runuser -u "$ROLLOUT_WEB_USER" -- "$@"; else su -s /bin/sh "$ROLLOUT_WEB_USER" -c "$(printf '%q ' "$@")"; fi
    else
        "$@"
    fi
}

program() {   # the one Linux program (ELF file) at the top of the release in the current folder
    local found="" name
    for name in *; do
        [ -f "$name" ] && [ ! -L "$name" ] || continue
        [ "$(head -c4 "$name" 2>/dev/null | tr -d '\0')" = $'\x7fELF' ] || continue
        if [ -n "$found" ]; then
            echo "Two programs at the top of the release ($found, $name): keep only the application's." >&2; return 1
        fi
        found="$name"
    done
    if [ -z "$found" ]; then
        echo "No Linux program at the top of the release: put target/release/<name> of cargo build --release into the zip" \
             "(next to public/ and resources/)." >&2
        return 1
    fi
    if [[ ! "$found" =~ ^[A-Za-z0-9._-]+$ ]]; then
        echo "Program name $found: use letters, digits, . _ and - only." >&2; return 1
    fi
    echo "$found"
}

build() {
    cd "$ROLLOUT_RELEASE_DIR"
    app="$(program)"
    chmod 755 "$app"
    echo "program: $app"
    echo "Running the migrations ($app migrate --force)"
    as_web_user "./$app" migrate --force
}

unit() {   # working folder, command: write the unit when it changes, (re)start it, check that it stays
    desired="$MARK
[Unit]
Description=Laravel Rust application $ROLLOUT_SITE ($1)
After=network.target

[Service]
Type=simple
User=${ROLLOUT_WEB_USER:-www}
WorkingDirectory=$1
ExecStart=$2
Restart=always
RestartSec=3
TimeoutStopSec=30

[Install]
WantedBy=multi-user.target"
    if [ -f "$UNIT_FILE" ] && ! grep -qF "$MARK" "$UNIT_FILE"; then
        echo "$UNIT_FILE exists and was not made by Arsika Rollout Manager: rename that unit or the site." >&2; exit 1
    fi
    if [ ! -f "$UNIT_FILE" ] || [ "$(cat "$UNIT_FILE")" != "$desired" ]; then
        printf '%s\n' "$desired" > "$UNIT_FILE"
        systemctl daemon-reload
        systemctl enable "$UNIT" >/dev/null 2>&1 || true
        echo "unit $UNIT runs $2"
    fi
    echo "Restart $UNIT"
    systemctl restart "$UNIT"
    sleep 2
    if ! systemctl is-active --quiet "$UNIT"; then
        systemctl status --no-pager --lines=30 "$UNIT" || true
        echo "$UNIT is not running after the restart." >&2; exit 1
    fi
}

activate() {
    cd "$ROLLOUT_RELEASE_DIR"
    app="$(program)"
    unit "$ROLLOUT_CURRENT_DIR" "$ROLLOUT_CURRENT_DIR/$app"
}

adopt_revert() {
    if [ -f "$UNIT_FILE" ] && grep -qF "$MARK" "$UNIT_FILE"; then
        systemctl disable --now "$UNIT" >/dev/null 2>&1 || true
        rm -f "$UNIT_FILE"
        systemctl daemon-reload
        echo "unit $UNIT removed"
    fi
}

case "$PHASE" in
    build) build ;;
    activate) activate ;;
    hosting) unit "$(dirname "$ROLLOUT_KEEPER")" "/bin/sh $ROLLOUT_KEEPER keep" ;;
    adopt-revert) adopt_revert ;;
    *) echo "usage: laravel-rust.sh build|activate|adopt-revert|hosting"; exit 2 ;;
esac
