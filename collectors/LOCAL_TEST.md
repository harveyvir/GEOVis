# Fresh local test — Doubao web collection → extract → import

End-to-end wiring test for the Doubao web channel: collect fresh answers
from doubao.com, extract them, import them into GEOVis, and see real runs
on the dashboard. **Fresh collection only — do not import the old pilot
batch.**

## The agent flow (recommended)

The host agent (`collectors/geovis_agent.py`, see `AGENT.md`) turns the
five manual steps below into one click. Do this first:

1. **Start services and agent together**: in WSL/Linux/macOS run
   `bash launchers/geovis-start.sh`. If services are already running,
   use `bash launchers/geovis-start.sh --agent-only`. For Docker
   Engine inside WSL, Python/Playwright are installed only in WSL;
   Windows supplies Chrome and built-in PowerShell. See `AGENT.md`
   for optional auto-start and the native Windows alternative.
2. **No configuration needed**: with no `agent.json` the agent uses
   its defaults (`account-0`, Chrome profile in the
   application-data folder for your system — see `AGENT.md`); the
   token is generated on first run and the app reads it
   automatically. Copy `collectors/agent.json.example` to
   `collectors/agent.json` only to override something.
3. **Connect Doubao**: on the Accounts page, click **Connect
   Doubao** for `account-0` — the agent opens Chrome with that
   profile. Log into Doubao in the window it opens and leave the
   browser running; the session status on the page flips to
   Connected on its own. Later runs are automatic.
4. **Run now**: first recreate the containers once
   (`docker compose up -d`) so the app and queue pick up the
   `host.docker.internal` mapping; then open the Accounts page
   (`/dashboard/accounts`), check the agent shows Online, pick the
   brand, `account-0`, 3 prompts, and click **Run now**. The queue
   job exports, the agent collects + extracts (+ Douyin enrichment
   when cited), the job imports — runs appear on the dashboard with
   `channel=web`.
5. **Check**: the Accounts page shows the run's outcome per account;
   a failed run shows the reason there and as a banner on the
   overview. If the agent is offline, Run now is disabled with a
   plain-language reason.

If the agent flow fails, fall back to the manual sequence below to
isolate which stage broke — it runs the same tools the agent shells
out to.

## The host/container split (read this first)

The pipeline crosses two machines-in-one:

| Step | Where it runs | Why |
|---|---|---|
| Export prompt bank + entities | Container (`docker compose exec app`) | Needs the Laravel app + database |
| Doubao collection | **Host** | Needs Chrome + your logged-in Doubao profile + Python + Playwright; the container has none of these |
| Extraction | **Host** | Same Python environment as collection |
| Import | Container (`docker compose exec app`) | Needs the Laravel app + database |
| Douyin collection | **Host** | Same reason as Doubao collection |
| Douyin import | Container | Via `geovis:enrich-douyin --skip-collect` |

There is deliberately **no Artisan wrapper around the collect step**:
a command inside the container cannot drive Chrome on the host. The
host agent (`geovis_agent.py`, see `AGENT.md`) is that wrapper — the
panel talks to the agent over HTTP, the agent runs the tools on the
host. The two sides share files through the repo bind mount
(`./:/var/www/html`), so the data dir `storage/app/collector-data/`
on the host is `/var/www/html/storage/app/collector-data/` in the
container.

`<checkout>` below means your GEOVis repo checkout on the host. Run the
host commands from `<checkout>` (so `collectors/...` and
`storage/app/collector-data/...` resolve). On Windows use `python`
instead of `python3` if that is what your host has, and use the full
`chrome.exe` path (or set `CHROME_PATH`) where the commands say
`google-chrome`.

## Prerequisites

- Docker stack up (`docker compose up -d`), migrations run, app serving
  on http://localhost:18081.
- A brand onboarded in GEOVis with an **active prompt bank** (the export
  uses the active version, else the latest). Note the brand's numeric id
  — find it in the dashboard URL (`/brands/<id>/...`) or via
  `docker compose exec app php artisan tinker` → `Brand::pluck('id','name')`.
- Host: Python 3.10+, `pip install playwright`, `playwright install chromium`.
- Host: Google Chrome.
- A logged-in Doubao Chrome profile (see step 2). One account is enough
  for the wiring test; the full panel is three accounts.

## Sequence (manual flow — fallback / debugging)

The agent runs these same steps for you; run them by hand only to
isolate a failure, or when the agent is not installed.

### 1. Export the prompt bank + entities (container)

```bash
docker compose exec app php artisan geovis:export-prompt-bank \
  --brand-id=<id> \
  --output=/var/www/html/storage/app/collector-data/doubao/prompts.jsonl

docker compose exec app php artisan geovis:export-entities \
  --brand-id=<id> \
  --output=/var/www/html/storage/app/collector-data/doubao/entities.json
```

The files land on the host at
`<checkout>/storage/app/collector-data/doubao/`.

### 2. Start Chrome with the logged-in profile (host)

```bash
google-chrome --user-data-dir="<profile-dir>" --remote-debugging-port=18800
```

Open https://www.doubao.com/chat/ in that window and log in if needed.
Leave the browser running. `<profile-dir>` is your per-account Chrome
user-data-dir (e.g. `<checkout>/profiles/doubao/account-0`) — a path,
never profile contents. Use a separate directory per account.

### 3. Validate the prompt bank (host, optional but cheap)

```bash
python3 collectors/doubao_phase1_collect.py validate-prompts \
  --prompts storage/app/collector-data/doubao/prompts.jsonl
```

### 4. Collect a 3-prompt schema capture (host)

```bash
python3 collectors/doubao_phase1_collect.py collect \
  --prompts storage/app/collector-data/doubao/prompts.jsonl \
  --run-dir storage/app/collector-data/doubao/runs/<run-id>-account-0 \
  --account-id account-0 \
  --profile-dir <profile-dir> \
  --cdp-port 18800 \
  --limit 3
```

`<run-id>` is a timestamp like `20261120T120000Z`. The collector sends
each prompt as a fresh conversation, waits for the answer, and captures
the reference panel. Raw captures land in `<run-dir>/raw/`.

### 5. Extract (host)

```bash
python3 collectors/doubao_extract.py \
  --raw-dir storage/app/collector-data/doubao/runs/<run-id>-account-0/raw \
  --output-dir storage/app/collector-data/doubao/extractions/<run-id>-account-0-v1 \
  --entities storage/app/collector-data/doubao/entities.json
```

This writes `observations.jsonl`, `references.jsonl`, `mentions.jsonl`,
`manifest.json`, and `brand-aliases.json` into the output dir. The
extractor refuses to write over an existing output dir — use a new
version directory per extraction.

### 6. Import (container)

Dry-run first, then the real import:

```bash
docker compose exec app php artisan geovis:import-doubao \
  --dir=/var/www/html/storage/app/collector-data/doubao/extractions/<run-id>-account-0-v1 \
  --brand-id=<id> --dry-run

docker compose exec app php artisan geovis:import-doubao \
  --dir=/var/www/html/storage/app/collector-data/doubao/extractions/<run-id>-account-0-v1 \
  --brand-id=<id>
```

The import is idempotent on the observation id: re-running it skips
already-imported observations.

### 7. (Optional) Douyin enrichment

The extraction's `references.jsonl` is already the references file the
Douyin adapter reads (canonical URL + source id + observation id).
Collect on the host, import in the container:

```bash
# Host:
python3 collectors/douyin_metadata.py \
  --references storage/app/collector-data/doubao/extractions/<run-id>-account-0-v1/references.jsonl \
  --output-dir storage/app/collector-data/douyin/<run-id> \
  --headless --limit 10

# Container:
docker compose exec app php artisan geovis:enrich-douyin \
  --brand-id=<id> \
  --skip-collect \
  --output-dir=/var/www/html/storage/app/collector-data/douyin/<run-id>
```

`--headless` runs an anonymous Chrome session; it hits verification
challenges sooner than a logged-in session. For a logged-in run, start a
second Chrome with its own profile + CDP port (default 18810, see
`config/collectors.php`) and pass `--cdp-port=18810` instead of
`--headless`. If the tool stops on a challenge, the videos after it are
**not** empty results — re-run later; `--resume` picks up from the
existing snapshots file.

You can also check what the enrich command would gather from already
imported citations without collecting anything:

```bash
docker compose exec app php artisan geovis:enrich-douyin --brand-id=<id> --dry-run
```

## What success looks like

- The import reports 3 observations created (or fewer, with failures
  named), citations, mentions, and any candidate detections.
- The brand dashboard shows the new runs with `channel=web` (distinct
  from any Ark runs), and the metrics engine computes mention/citation
  rates from them.
- After step 7, `platform_posts` rows exist for the collected Douyin
  videos, linked to the citations that referenced them.

## Troubleshooting

- **Accounts page: agent Offline** — the agent is not running. It
  starts automatically at sign-in if the launcher was installed
  (see collectors/AGENT.md) — a restart alone does not fix it
  otherwise. Check `storage/logs/geovis-agent.err.log`. The panel
  never shows a command for this on purpose.
- **Agent job: "log in with this same profile first"** — the Chrome
  profile is not logged in. The agent starts Chrome with that
  profile; log into Doubao in the window it opens and retry.
- **Agent job: "Chrome not found"** — no Chrome binary was found;
  set `CHROME_PATH` or install Chrome.
- **Collector: "Doubao is not authenticated"** — the Chrome profile is
  not logged in. Log in through the browser window from step 2 and
  retry; do not paste credentials anywhere.
- **Collector: login/verification challenge mid-run** — the run stops;
  resolve the challenge in the visible Chrome window and re-run. The
  collector never fills challenges itself.
- **Extractor: "Output directory already exists"** — use a new `-v2`
  output dir.
- **Import: "Unsupported extraction schema_version"** — the extraction
  was produced by a different extractor version. Re-extract with the
  vendored `collectors/doubao_extract.py`.
- **Import: observations skipped** — they were already imported (same
  observation ids). This is the idempotency working, not an error.
- **Douyin: `challenge` / `login_required` states** — expected for
  anonymous sessions. Use a logged-in CDP session, or accept partial
  coverage; challenged videos are unknown, not zero.

## Values guessed in this doc (flagged, not verified)

- **Douyin CDP port 18810** — chosen to avoid the Doubao ports
  18800–18802; any free port works, as long as the Chrome instance and
  the command agree.
- **Chrome profile paths** — user-supplied; the examples assume
  `<checkout>/profiles/doubao/account-0`, which may not exist yet.
- **`python3` / `google-chrome` command names** — Linux/macOS forms;
  Windows hosts need `python` / the full `chrome.exe` path or
  `CHROME_PATH`.
- **WSL** — manual launch already works: start Windows Chrome with
  `--user-data-dir` + `--remote-debugging-port=18800` (from PowerShell
  or `chrome.exe` from WSL) and the collector attaches over CDP at
  `127.0.0.1:18800`. Auto-launch also works now: the collector detects
  Windows Chrome under `/mnt/c/Program Files/...` and translates a
  profile under `/mnt/<drive>/...` to `<Drive>:\...`. Profiles must
  live on a Windows drive — a WSL-native path (e.g. `/home/...`)
  raises a clear error telling you to move the profile under
  `/mnt/c/...` or launch Chrome manually. Any other install location:
  set `CHROME_PATH` to the `chrome.exe` path.
- **`<run-id>` format** — any unique label works; the `YYYYMMDDTHHMMSSZ`
  form matches the collector's own default.
