# GEOVis host agent

A small long-running HTTP daemon on the host (the machine with Chrome). It is the hands to the Laravel app's brain: the app decides *what* to collect, the agent runs the browser tools that do it. The agent never touches the database and never sees a password or a session.

Code: `geovis_agent.py` (Python stdlib only - no new dependencies). 
Config: `agent.json` next to the script (gitignored) - optional:
with no config file the agent uses its defaults (port 18900, one account `account-0`, Chrome profile in the application-data folder for your system - see "Profile locations" below). Copy `agent.json.example` only to override something. 
Tests:
`python3 -m unittest discover -s collectors/tests -v`.

## What it does

One collection job = collect → extract → enrich:

1. **Collect** - runs the vendored `doubao_phase1_collect.py` against the logged-in Chrome profile for the account (CDP attach; the collector starts Chrome itself when it is not running, using the macOS/WSL fallbacks already in the collector).
2. **Extract** - runs `doubao_extract.py` on the raw captures.
3. **Enrich** - runs `douyin_metadata.py` (anonymous headless) only when the extraction's references include Douyin video URLs.

Results land in the shared data dir (`storage/app/collector-data/`, the repo bind mount), one directory per job:
`agent-runs/<job-id>/` - `prompts.jsonl` + `entities.json` (exported by the app), `runs/<job-id>/` (raw captures + `observations.jsonl`), `extraction/` (the importer's input), `douyin/` (snapshots, when applicable). The app polls the job and runs its own import commands on the extraction dir; the agent never imports anything itself.

## Install (auto-start on sign-in - from day one)

The agent must start itself: target users are not expected to run commands. One launcher starts everything together - Docker services plus the agent - and `--install` registers it to run at sign-in:

| System | Launcher | `--install` does |
|---|---|---|
| macOS | `bash launchers/geovis-start.sh` | Installs the launchd service from `collectors/com.geovis.agent.plist`, with the real checkout and Python paths filled in (no hand-editing). |
| Windows, native (checkout on a Windows drive) | `powershell -ExecutionPolicy Bypass -File launchers\geovis-start.ps1` | Registers a logon scheduled task named `GEOVis`. No admin rights needed. |
| Windows, checkout inside WSL | same `.ps1` | Registers the same logon task; at sign-in it hands off to `launchers/geovis-start.sh` inside that distro, where Docker Engine and the agent run. |
| Linux | `bash launchers/geovis-start.sh` | Installs a systemd user service (`geovis-agent`), when `systemctl --user` is available. |

`--dry-run` prints what the launcher would do without starting anything. `--uninstall` removes the sign-in registration.

What "installed" means: the launcher runs at sign-in, so after a restart the agent is back without anyone doing anything. What it does *not* mean: a restart alone fixes an offline agent - if the launcher was never installed, signing in again changes nothing, and the panel says so (it points here instead of promising a restart helps). 
How to check the install: 
- macOS - `launchctl list | grep com.geovis.agent`; 
- Windows - Task Scheduler shows a `GEOVis` task (or `Get-ScheduledTask -TaskName GEOVis`);
- Linux - `systemctl --user status geovis-agent`. In every case the Accounts page shows the agent Online once it is up, and `curl http://127.0.0.1:18900/health` answers the same.

### WSL note

Install Docker Engine, Python, and Playwright in WSL only. Windows needs its existing Chrome and built-in PowerShell. No Windows Python, Docker CLI, or Docker Desktop is required for this deployment.

```bash
bash launchers/geovis-start.sh
# When Docker services are already running:
bash launchers/geovis-start.sh --agent-only
```

The agent stays in WSL. With Docker Engine in the same distro, Compose's `host-gateway` mapping lets Laravel reach the agent at `http://host.docker.internal:18900`. If you previously pointed `GEOVIS_AGENT_URL` at a Windows IP, remove that override, run `docker compose exec app php artisan config:clear`, and restart the queue worker. A Docker Desktop engine outside the distro has a different topology; verify its route to the WSL agent separately.

Connect Doubao launches Windows Chrome with a persistent Windows profile. `windows_cdp_bridge.py` forwards WSL loopback browser-control traffic through Windows interop pipes to Windows loopback, using the built-in .NET in `windows_cdp_pipe.ps1`. HTTP and WebSockets work without administrator port forwarding or a LAN debugging listener. Status polling re-establishes the bridge after an agent restart without launching Chrome. Collection opens a visible browser when needed. Windows interop must be enabled in WSL.

The WSL bridge and Windows Chrome use different ports: by default WSL `18800` connects to Windows `18810` (then `18801` → `18811`, `18802` → `18812`). Optional `windows_cdp_port` overrides the Windows target; it must differ from every configured WSL bridge/agent port and other account targets. Using the same port on both sides can create a recursive connection through WSL localhost forwarding. Before starting a bridge, the agent checks that Windows Chrome owns the target listener with the expected GEOVis profile. An occupied port or a profile already open without the expected debugging port produces an error instead of starting another browser. Close only that GEOVis profile's windows, then reconnect; ordinary Chrome windows can stay open. Existing configurations get the new target ports automatically, without editing `agent.json`.

Each bridge allows at most eight active helpers, reaps helpers after a disconnected client, and closes its helpers when the agent shuts down. Restart the WSL agent after upgrading this code; Docker images do not need rebuilding. No Windows proxy or system forwarding configuration is changed.

The default profile is in Windows LocalAppData. To override it, use its `/mnt/<drive>/...` user-data-dir in `agent.json`. Use a dedicated directory, not Chrome's regular default profile; no copying of cookies or profile contents between Windows and Linux is required.

Verify the app connection with:
`docker compose exec app php artisan tinker --execute='dump(app(App\Services\GeoVis\AgentClient::class)->health());'`.
A non-null health response confirms the route. Then connect Doubao and run one prompt from Accounts to test login and collection.

The native Windows launcher remains available for users who keep their dependencies on Windows. Its `-AgentOnly` mode skips Docker; that alternative needs Windows Python and a container-reachable Windows agent address.

## First run

No config editing needed. With no `agent.json` the agent uses its defaults (port 18900, `account-0`, Chrome profile in the application-data folder for your system - see "Profile locations" below); the token is generated on first run and written to `agent.json`, and the app reads it from there automatically. (`GEOVIS_AGENT_TOKEN` or the `agent.token` setting override it; `profile_dir` in `agent.json` overrides the profile location.)

1. **Connect Doubao**: on the Accounts page, click **Connect Doubao** for the account. The agent opens Chrome with the account's profile - log into Doubao in the window it opens and leave the browser running. The session status on the page flips to Connected on its own. Later runs are automatic. A bare profile with no login is useless: the collector's login check fails the job with "log in with this same profile first".
2. Check health: `curl http://127.0.0.1:18900/health` → `{"status": "ok", ...}`. The panel's Accounts page shows the same status.

## Profile locations
 One Chrome profile per account, created automatically on first use (Chrome makes the directory when it starts with it). `profile_dir` in `agent.json` overrides the location; otherwise:

| System | Default profile dir |
|---|---|
| Windows | `%LOCALAPPDATA%\GEOVis\chrome\<account-id>` |
| macOS | `~/Library/Application Support/GEOVis/chrome/<account-id>` |
| Linux | `$XDG_DATA_HOME/geovis/chrome/<account-id>`, else `~/.local/share/geovis/chrome/<account-id>` |
| WSL | the Windows `%LOCALAPPDATA%` path (resolved by asking Windows, never guessed), as `/mnt/<drive>/...` |

Local, not Roaming, on Windows: browser profiles are machine-local and big, and Chrome itself lives in LocalAppData.

## Connect flow (endpoints)

- `POST /accounts/{id}/open-browser` - opens Chrome with the   account's profile (reuses the running browser when the CDP port   already answers). Needs the bearer token.
- `GET /accounts/{id}/session` 
  - is the Doubao session alive? Returns `{"account_id", "connected", "reason", "browser_running"}`. Needs the bearer token. The check runs the collector's login check; it never sends a prompt and never starts a browser itself;
  - opening the browser is the Connect action's job. It never navigates a tab that is already on doubao.com (a poll must not reset a login or interrupt a capture); it only navigates a fresh tab when no Doubao tab exists. `connected` is null - Unknown, not "not connected" - when the check could not tell: the browser is not running, the check itself failed, or a collection is running (the check is skipped while one runs). Under WSL it prefers   Windows Chrome; Linux Chrome is the fallback.

If a verification challenge appears mid-run, collection fails with the login reason and the Accounts page offers **Open browser to continue** - same action as Connect, for the account that failed.

Config fields:

| Field | Meaning |
|---|---|
| `port` | Listen port (18900). The agent listens on all interfaces (`0.0.0.0`) - the app reaches it as `host.docker.internal`; the bearer token is the protection. |
| `token` | Shared bearer token with the app. Generated if absent; the app reads it from this file automatically. |
| `data_dir` | Null = `<checkout>/storage/app/collector-data`. Override with an absolute path only if the data lives outside the repo (then it needs its own host mount). |
| `python` | Null = the Python running the agent (the `conda run -n GEO` one). Override only if the tools need a different interpreter. |
| `accounts` | One entry per Doubao account: `id`, `cdp_port` (WSL bridge 18800–18802), optional `windows_cdp_port` (defaults to `cdp_port + 10` under WSL). Native Chrome uses `cdp_port` directly. `profile_dir` is optional - default per system, see "Profile locations" above. |

## API (all JSON; `/health` needs no auth, `/jobs*` and `/accounts/*` need the token)

- `GET /health` → `{"status": "ok", "version": "agent-v1", "accounts": ["account-0", ...], "current_job": {...}|null}`
- `POST /accounts/{id}/open-browser` → `{"account_id",   "browser_running", "already_running"}`. Opens Chrome with the account's profile (reuses the running browser when the CDP port already answers); the window stays open and visible.
- `GET /accounts/{id}/session` → `{"account_id", "connected", "reason", "browser_running"}`. Runs the collector's login check against the account's browser; never sends a prompt, never starts a browser, never navigates a tab already on doubao.com. `connected` is null when the check could not tell (no browser, check failed, or a collection running).
- `POST /jobs` - body `{"job_id", "account_id", "run_dir", "prompts", "entities", "limit"}`. Paths are **relative to the data dir** (the app runs in a container where the same tree lives at a different absolute path). Returns 202 with the job. Same   `job_id` twice returns the existing job (dedupe). A second job while one is running returns 409 - the agent runs one collection at a time.
- `GET /jobs/{id}` → `{"job_id", "account_id", "status": "queued|running|completed|failed|cancelled", "stage",   "prompts_total", "prompts_done", "observations", "error", "warnings", "output_dir", "douyin_dir", ...}`;
- `POST /jobs/{id}/cancel` → stops a running job.

Job events are appended to `agent-jobs.jsonl` in the data dir. On restart the agent replays the log: a job left in `queued`/`running` is marked `failed` ("Agent restarted before the job finished") so nothing stays stuck.

## Troubleshooting
 - **Agent offline on the Accounts page** - the agent is not running. It starts automatically at sign-in once installed (see Install   above); a restart alone does not fix a launcher that was never installed. If it keeps happening, check whether the launcher is installed (see Install), then look at `storage/logs/geovis-agent.err.log`. (The panel never shows a command for this on purpose.)
- **"log in with this same profile first"** - the Chrome profile is not logged in. The agent starts Chrome with that profile; log into Doubao in the window it opens, leave the browser running, and retry. 
- **"Chrome not found"** - no Chrome binary was found; install Chrome, or set `CHROME_PATH` in the environment the agent starts from.
- **Agent running but the panel shows offline** - the app reaches   the agent as `host.docker.internal:18900`. Check the agent log says `listening on http://0.0.0.0:18900`, and that the app and queue containers were recreated after the `extra_hosts` change  (`docker compose up -d`).

## Manual start (debugging fallback only)

```bash
conda run -n GEO python collectors/geovis_agent.py
```

This is for debugging, not for daily use - the installed launcher is the supported path. Stop the auto-start service first if you start it by hand, or the two will fight over port 18900.

## Do not edit the vendored tools

The agent shells out to the vendored collectors; it does not import or modify them. Fixes go upstream (GEOFlow `web/rewriter`) and are re-vendored, per `collectors/README.md`.
