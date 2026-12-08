#!/usr/bin/env bash
# GEOVis one-action startup: Docker services + the host agent.
#
#   bash launchers/geovis-start.sh [--agent-only] [--install] [--uninstall] [--dry-run]
#
# Every run: make sure the Docker engine is up, run `docker compose
# up -d` in this checkout, and start the host agent if it is not
# already answering on http://127.0.0.1:18900/health.
#
#   --install    Register the agent to start automatically at sign-in:
#                macOS: install the launchd service from
#                collectors/com.geovis.agent.plist (real checkout and
#                Python paths filled in); Linux: install a systemd
#                user service (only when `systemctl --user` exists).
#   --uninstall  Remove the sign-in registration (and stop the service).
#   --dry-run    Print what would happen; start nothing, change nothing.
#                Read-only probes (docker info, the health check, the
#                Python search) still run so the plan is accurate.
#
# The agent needs a Python with Playwright (the GEO conda env). The
# launcher prefers `conda run -n GEO python` when that env exists,
# else the python3 that imports Playwright. If neither is found it
# refuses to start a useless agent — set up the GEO env first (see
# collectors/LOCAL_TEST.md). No config editing, no token copying:
# the agent generates its token on first run and the app reads it
# from collectors/agent.json automatically.

set -u
set -o pipefail

CHECKOUT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
AGENT_SCRIPT="$CHECKOUT/collectors/geovis_agent.py"
AGENT_URL="http://127.0.0.1:18900/health"
PLIST_TEMPLATE="$CHECKOUT/collectors/com.geovis.agent.plist"
PLIST_DEST="$HOME/Library/LaunchAgents/com.geovis.agent.plist"
UNIT_DEST="$HOME/.config/systemd/user/geovis-agent.service"

INSTALL=false
UNINSTALL=false
DRY_RUN=false
AGENT_ONLY=false

for arg in "$@"; do
    case "$arg" in
        --install) INSTALL=true ;;
        --uninstall) UNINSTALL=true ;;
        --dry-run) DRY_RUN=true ;;
        --agent-only) AGENT_ONLY=true ;;
        *) echo "Unknown argument: $arg" >&2; echo "Usage: $0 [--agent-only] [--install] [--uninstall] [--dry-run]" >&2; exit 2 ;;
    esac
done

if $INSTALL && $UNINSTALL; then
    echo "--install and --uninstall cannot be combined." >&2
    exit 2
fi

say() { echo "geovis-start: $*"; }
die() { echo "geovis-start: $*" >&2; exit 1; }

agent_up() {
    curl --noproxy '*' -fsS --max-time 2 "$AGENT_URL" >/dev/null 2>&1
}

wait_for_agent() {
    # $1 = seconds to wait
    local waited=0
    while [ "$waited" -lt "$1" ]; do
        if agent_up; then
            return 0
        fi
        sleep 2
        waited=$((waited + 2))
    done
    return 1
}

wait_for_docker() {
    # $1 = seconds to wait
    local waited=0
    while [ "$waited" -lt "$1" ]; do
        if docker info >/dev/null 2>&1; then
            return 0
        fi
        sleep 5
        waited=$((waited + 5))
    done
    return 1
}

# Find the Python the agent must run under: it shells out to the
# collector tools, so it needs the Playwright interpreter. Sets
# AGENT_CMD (array) and AGENT_DESC (one-line description).
find_agent_python() {
    if command -v conda >/dev/null 2>&1 \
        && conda run -n GEO python -c "import playwright" >/dev/null 2>&1; then
        AGENT_CMD=(conda run --no-capture-output -n GEO python)
        AGENT_DESC="conda run --no-capture-output -n GEO python"
        return 0
    fi
    if command -v python3 >/dev/null 2>&1 \
        && python3 -c "import playwright" >/dev/null 2>&1; then
        AGENT_CMD=(python3)
        AGENT_DESC="python3"
        return 0
    fi
    return 1
}

ensure_docker() {
    if ! command -v docker >/dev/null 2>&1; then
        if $DRY_RUN; then
            say "[dry-run] would need: a docker CLI (Docker Desktop) — none found here"
            return 0
        fi
        die "docker is not installed. Install Docker Desktop, then run this again."
    fi
    if docker info >/dev/null 2>&1; then
        say "Docker engine is up."
        return 0
    fi
    if $DRY_RUN; then
        case "$(uname -s)" in
            Darwin) say "[dry-run] would: start Docker Desktop and wait up to 2 minutes for the engine" ;;
            *) say "[dry-run] would: need the Docker engine running (it is not) — start it, then run this again" ;;
        esac
        return 0
    fi
    case "$(uname -s)" in
        Darwin)
            if [ -d /Applications/Docker.app ]; then
                say "Starting Docker Desktop..."
                open -a Docker
                if wait_for_docker 120; then
                    say "Docker engine is up."
                    return 0
                fi
                die "Docker Desktop did not come up within 2 minutes. Start it by hand, then run this again."
            fi
            die "Docker Desktop is not running and was not found at /Applications/Docker.app. Start Docker Desktop, then run this again."
            ;;
        *)
            die "The Docker engine is not running. Start it (on most Linux systems it starts at boot — check 'systemctl status docker'), then run this again."
            ;;
    esac
}

compose_up() {
    if $DRY_RUN; then
        say "[dry-run] would: docker compose -f $CHECKOUT/docker-compose.yml up -d"
        return 0
    fi
    say "Starting Docker services..."
    if ! docker compose -f "$CHECKOUT/docker-compose.yml" up -d; then
        die "'docker compose up -d' failed. See the output above."
    fi
}

ensure_agent() {
    if agent_up; then
        say "Host agent is already running ($AGENT_URL)."
        return 0
    fi
    if ! find_agent_python; then
        if $DRY_RUN; then
            say "[dry-run] would need: a Python with Playwright (the GEO conda env) — none found here"
            return 0
        fi
        die "No Python with Playwright found. Set up the GEO conda env first (see collectors/LOCAL_TEST.md) — starting the agent without it would leave collection broken."
    fi
    if $DRY_RUN; then
        say "[dry-run] would: start the host agent with: ${AGENT_DESC} $AGENT_SCRIPT"
        return 0
    fi
    mkdir -p "$CHECKOUT/storage/logs"
    say "Starting the host agent ($AGENT_DESC)..."
    # nohup + disown: the agent keeps running after this script exits.
    nohup "${AGENT_CMD[@]}" "$AGENT_SCRIPT" \
        >>"$CHECKOUT/storage/logs/geovis-agent.out.log" \
        2>>"$CHECKOUT/storage/logs/geovis-agent.err.log" &
    disown
    if wait_for_agent 20; then
        say "Host agent is up ($AGENT_URL)."
        return 0
    fi
    die "The host agent did not answer within 20 seconds. See $CHECKOUT/storage/logs/geovis-agent.err.log."
}

# Fill the plist template with the real checkout + Python and load it.
# $1 = mode: "conda" or "python3"; $2 = absolute path of conda / python3.
install_launchd() {
    local mode="$1" pypath="$2"
    if $DRY_RUN; then
        say "[dry-run] would: install $PLIST_DEST from the template, with checkout=$CHECKOUT and python=$pypath ($mode), then launchctl load it"
        return 0
    fi
    command -v python3 >/dev/null 2>&1 || die "python3 is needed to fill in the launchd plist and was not found."
    mkdir -p "$(dirname "$PLIST_DEST")" "$CHECKOUT/storage/logs"
    python3 - "$PLIST_TEMPLATE" "$PLIST_DEST" "$CHECKOUT" "$mode" "$pypath" <<'PYEOF'
import re
import sys
import xml.sax.saxutils

template, dest, checkout, mode, pypath = sys.argv[1:6]
text = open(template, encoding="utf-8").read()
text = text.replace("&lt;GEOVIS_CHECKOUT&gt;", xml.sax.saxutils.escape(checkout))
if mode == "conda":
    text = text.replace("&lt;CONDA&gt;", xml.sax.saxutils.escape(pypath))
else:
    text = re.sub(
        r"<string>&lt;CONDA&gt;</string>\s*<string>run</string>\s*<string>-n</string>\s*<string>GEO</string>\s*<string>python</string>",
        "<string>" + xml.sax.saxutils.escape(pypath) + "</string>",
        text,
        count=1,
    )
if "&lt;CONDA&gt;" in text or "&lt;GEOVIS_CHECKOUT&gt;" in text:
    raise SystemExit("plist template substitution failed: a placeholder survived")
open(dest, "w", encoding="utf-8").write(text)
PYEOF
    # Reload: an older copy may already be loaded.
    launchctl unload "$PLIST_DEST" 2>/dev/null || true
    if launchctl load "$PLIST_DEST"; then
        say "Installed launchd service com.geovis.agent (starts at sign-in)."
    else
        die "launchctl load failed for $PLIST_DEST."
    fi
}

install_systemd() {
    # $1 = the agent command as one string, e.g. "/path/conda run -n GEO python"
    local cmd="$1"
    if $DRY_RUN; then
        say "[dry-run] would: write $UNIT_DEST with ExecStart=$cmd $AGENT_SCRIPT, then systemctl --user daemon-reload and enable --now geovis-agent"
        return 0
    fi
    mkdir -p "$(dirname "$UNIT_DEST")" "$CHECKOUT/storage/logs"
    cat >"$UNIT_DEST" <<EOF
[Unit]
Description=GEOVis host agent (Doubao web collection)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
WorkingDirectory=$CHECKOUT
ExecStart=$cmd $AGENT_SCRIPT
Restart=on-failure
RestartSec=5
StandardOutput=append:$CHECKOUT/storage/logs/geovis-agent.out.log
StandardError=append:$CHECKOUT/storage/logs/geovis-agent.err.log

[Install]
WantedBy=default.target
EOF
    if systemctl --user daemon-reload && systemctl --user enable --now geovis-agent.service; then
        say "Installed systemd user service geovis-agent (starts at sign-in)."
    else
        die "systemctl --user enable failed for geovis-agent."
    fi
}

install_agent() {
    # Resolve the Python first: the installed service needs a concrete
    # command, and refusing here beats installing a broken service.
    local pypath mode
    if command -v conda >/dev/null 2>&1 \
        && conda run -n GEO python -c "import playwright" >/dev/null 2>&1; then
        mode="conda"
        pypath="$(command -v conda)"
    elif command -v python3 >/dev/null 2>&1 \
        && python3 -c "import playwright" >/dev/null 2>&1; then
        mode="python3"
        pypath="$(command -v python3)"
    else
        if $DRY_RUN; then
            say "[dry-run] would need: a Python with Playwright (the GEO conda env) to install the auto-start service — none found here"
            return 0
        fi
        die "No Python with Playwright found. Set up the GEO conda env first (see collectors/LOCAL_TEST.md)."
    fi

    case "$(uname -s)" in
        Darwin)
            install_launchd "$mode" "$pypath"
            ;;
        Linux)
            if ! command -v systemctl >/dev/null 2>&1; then
                if $DRY_RUN; then
                    say "[dry-run] would need: systemctl --user to install the auto-start service — not available here"
                    return 0
                fi
                die "systemctl --user is not available, so automatic start cannot be installed on this system. Run this launcher at sign-in instead."
            fi
            local cmd
            if [ "$mode" = "conda" ]; then
                cmd="$pypath run -n GEO python"
            else
                cmd="$pypath"
            fi
            install_systemd "$cmd"
            ;;
        *)
            die "Automatic start is not supported on $(uname -s) by this launcher."
            ;;
    esac
}

uninstall_agent() {
    case "$(uname -s)" in
        Darwin)
            if $DRY_RUN; then
                say "[dry-run] would: launchctl unload $PLIST_DEST (if loaded) and remove it"
                return 0
            fi
            launchctl unload "$PLIST_DEST" 2>/dev/null || true
            if [ -f "$PLIST_DEST" ]; then
                rm "$PLIST_DEST"
                say "Removed the launchd service."
            else
                say "No launchd service was installed."
            fi
            ;;
        Linux)
            if $DRY_RUN; then
                say "[dry-run] would: systemctl --user disable --now geovis-agent (if installed) and remove $UNIT_DEST"
                return 0
            fi
            if command -v systemctl >/dev/null 2>&1; then
                systemctl --user disable --now geovis-agent.service 2>/dev/null || true
                systemctl --user daemon-reload 2>/dev/null || true
            fi
            if [ -f "$UNIT_DEST" ]; then
                rm "$UNIT_DEST"
                say "Removed the systemd user service."
            else
                say "No systemd user service was installed."
            fi
            ;;
        *)
            die "Uninstall is not supported on $(uname -s) by this launcher."
            ;;
    esac
}

# --- main -----------------------------------------------------------------

if $UNINSTALL; then
    uninstall_agent
    exit 0
fi

command -v curl >/dev/null 2>&1 || die "curl is required and was not found."

if ! $AGENT_ONLY; then
    ensure_docker
    compose_up
fi

if $INSTALL; then
    install_agent
    # The installed service starts the agent; wait for it, but do not
    # start a second copy by hand — the service owns the process.
    if $DRY_RUN; then
        say "[dry-run] would: wait for the agent to answer $AGENT_URL"
    elif wait_for_agent 20; then
        say "Host agent is up ($AGENT_URL)."
    else
        die "The installed agent did not answer within 20 seconds. See $CHECKOUT/storage/logs/geovis-agent.err.log."
    fi
else
    ensure_agent
fi

if $DRY_RUN; then
    say "Dry run complete. Nothing was started or installed."
else
    say "Host agent is running. Check Accounts for the app-to-agent connection."
fi
