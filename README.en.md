# GEOVis

<p align="center">
  <strong>AI visibility monitoring for brands across GPT, Doubao, and DeepSeek.</strong><br>
  Turn a brand and its website into a reviewable prompt bank, collect real answers, and see mentions, citations, rankings, sources, gaps, and competitors in one dashboard.
</p>

<p align="center">
  <a href="README.md">简体中文</a> ·
  <a href="collectors/README.md">Collector reference</a> ·
  <a href="PROVENANCE.md">Provenance</a>
</p>

> GEOVis V1.0 is a self-hosted, single-tenant local application. It is intended for personal and small-team evaluation, not a hosted SaaS deployment.

## Start here

The normal path is:

1. Start the Docker services.
2. Open `http://localhost:18081`, register, and create a brand.
3. Review the extracted terms and generated prompts, then activate the prompt bank.
4. Run a batch immediately, or create a schedule from the Overview page.
5. Compare assistants in AI Answers, Sources, Gaps, Competitors, Prompts, and Reports.

The app works with API assistants immediately when their keys are configured. Doubao web collection is optional and needs the host agent plus a visible, logged-in Chrome profile; it is separate from the Doubao Ark API channel.

## What V1.0 includes

| Area | What you can do |
| --- | --- |
| Brand setup | Add multiple brands, review website-derived terms/topics, edit the active prompt bank, and switch the selected brand across dashboard panels |
| Prompt research | Start with fewer than 20 GEO-focused prompts, edit/import/delete prompts, select a tier, and run repeated samples |
| Collection | Run now or create user-controlled daily/weekly schedules with a pinned bank version and time zone |
| Assistants | Probe GPT, DeepSeek, and Doubao Ark; optionally collect Doubao web answers through the host agent |
| Analysis | View mention rate, citation share, first-mention position, source mix, gaps, explicit recommendation rank, and the GEOVis visibility v1 score |
| Competitors | Match known brands and discover suggested brands from collected answers; accept, remove, or re-track suggestions |
| Export | Download metrics and reports as CSV or JSON, or use the REST API v1 |

## Quick start with Docker

Requirements: Git, Docker Compose v2, and Node.js/npm. Docker Desktop is not required when a Docker Engine is already available in WSL or Linux.

```bash
cp .env.example .env
docker compose build
docker compose run --rm --no-deps app composer install
npm ci
npm run build
docker compose run --rm --no-deps app php artisan key:generate
docker compose up -d postgres redis
docker compose run --rm app php artisan migrate --force
docker compose up -d
```

Open [http://localhost:18081](http://localhost:18081), register a user, and onboard the first brand. If you want demo data instead, run:

```bash
docker compose exec app php artisan db:seed --class=AnalysisFixtureSeeder
```

The demo creates the `Lumina Air` fixture (12 prompts, 72 runs, 381 citations, and 154 mentions). To stop the stack:

```bash
docker compose down
```

The database and Redis volumes are retained by default. Add `-v` only when you intentionally want to remove local data.

### One-command startup and WSL

For the app plus the optional Doubao web agent, use the launcher from the repository root:

```bash
bash launchers/geovis-start.sh
```

If Docker services are already running, start only the agent with:

```bash
bash launchers/geovis-start.sh --agent-only
```

In a WSL setup, keep Docker, Python, and Playwright in WSL and use the existing Windows Chrome only for the visible browser. Windows does not need a second Python or Docker installation. The launcher and agent documentation explain the CDP bridge and profile defaults: [collectors/AGENT.md](collectors/AGENT.md).

## Configure providers

Copy `.env.example` to `.env` and add only the providers you want to use:

```dotenv
OPENAI_API_KEY=
DEEPSEEK_API_KEY=
DOUBAO_ARK_API_KEY=
```

Without a key, that provider cannot produce live answers. GEOVis records a clear error; it does not fabricate live results. After changing `.env`, recreate the app and queue services:

```bash
docker compose up -d --force-recreate app queue
```

Doubao web does not use `DOUBAO_ARK_API_KEY`: connect an account from **Accounts**, log in through the browser window, and then start a web collection from that page. See the tested flow in [collectors/LOCAL_TEST.md](collectors/LOCAL_TEST.md).

## Where to look in the dashboard

- **Overview**: current visibility, ranks, assistant comparison, Run now, and schedules.
- **AI Answers**: complete answers, detected brands, citations, and recommendation evidence.
- **Sources**: cited domains, source mix, citation share, and AI DA.
- **Gaps**: lost answers, topic gaps, source gaps, and recommended-but-never-cited competitors.
- **Competitors**: tracked brands and suggested discoveries from your own answers.
- **Prompts**: prompt-level run, mention, and citation performance.
- **Reports**: scheduled reports plus CSV/JSON export.
- **Accounts**: API account status and the optional Doubao web agent connection.

All metrics are scoped to the selected brand and shown per assistant; they are never silently blended. The brand selector is shared across the analysis panels.

## Troubleshooting first checks

```bash
docker compose ps
docker compose logs --tail=100 app queue scheduler
curl http://127.0.0.1:18900/health   # optional host agent
```

- **Laravel 500 or database error**: wait for Postgres to become healthy, then run the migration command again.
- **Dashboard API returns 401**: use the same host and port as `APP_URL`, or add the host:port to `SANCTUM_STATEFUL_DOMAINS`.
- **Agent Offline**: start the launcher, confirm Python imports Playwright, and check `storage/logs/geovis-agent.err.log`.
- **Chrome/CDP error**: close only the GEOVis profile window, leave normal Chrome windows open, and reconnect from Accounts. Do not change Windows proxy or global port-forwarding settings.

For the full collector sequence and recovery notes, read [collectors/LOCAL_TEST.md](collectors/LOCAL_TEST.md). For the score definition, read [docs/composite-score-weights.md](docs/composite-score-weights.md).

AI visibility monitoring, domestic + overseas side by side. A GEOly-style product: give it a brand and a website, it generates a prompt bank from the brand's topics, probes GPT, Doubao, and DeepSeek on demand or on user-created schedules, and shows where the brand (and its competitors) appears in AI answers-per assistant, never blended.

## Workflow

1. **Brand + website in.** Create a brand with a website URL.
2. **Brand understanding.** GEOVis fetches the website and extracts the brand's domains, terms/aliases, product lines, and topic seeds. You review and correct the terms.
3. **Prompt generation.** A four-stage pipeline (topics → intent expansion → entity/competitor injection → demand shaping → dedup/review/versioning) starts with 18 prompts, sampled across topics and languages: 8 discovery, 4 comparison, 4 buying-scenario, and 2 branded ranking questions with the default English/Chinese setup. Users can expand a reviewed/imported bank up to 400 prompts. Core selection prioritizes organic recommendations. Topics should describe categories rather than named brand models.
4. **Retrieval.** Run Now collects an immediate batch. Core selects core-tagged prompts; All includes every prompt in the selected bank. Answers per prompt controls independent samples within that batch, not frequency. Scheduled collection is opt-in per brand, bank version, API assistant, scope, repeats, daily/weekly time and time zone. Create, pause, resume and delete schedules on Overview. New bank versions do not silently replace a schedule's pinned version. No preset collection schedules are installed. Full answers + citations are saved per run.
5. **Analysis.** Component metrics per assistant (mention rate, citation share, Share of Model, first-mention position, source mix, Citation Rate, AI DA, Query Fanout, citation persistence, gap analysis), plus GEOVis visibility v1 and explicit recommendation rank. Both sampling bases (all-runs + per-day), `n` stated everywhere; sentiment remains under development.
6. **Competitors.** Manual config plus system-proposed `suggested` competitors - brands named in your own monitored answers, ranked by 30-day mentions. You accept them into the tracked set; the system never adds to the tracked set unilaterally.

Completed API and Doubao web answers run known-name matching and queue unknown-brand discovery after persistence. Discovery prefers the answer's provider when it is GPT or DeepSeek and configured, otherwise an available OpenAI or DeepSeek key. It makes a paid text-only extraction call without web search, keeps only names literally present, and excludes the monitored brand and aliases. Suggestions refresh after discovery; accepting/adding a competitor matches saved answers without new API calls. Competitors shows progress and an Analyze saved answers / retry discovery action for older or failed runs; individual answer pages show extraction errors. Target aliases count under the canonical brand name, once at the earliest matching position. Use a brand name such as 米家 for brand monitoring; a product name such as 米家空气净化器6 Pro measures a narrower entity.

The Docker scheduler checks user schedules every minute (`geovis:run-schedules`). Keep the app, queue and scheduler running; after downtime an overdue schedule dispatches once, without replaying every missed occurrence. Resume schedules at their next future time. Missing keys or fixture mode record an error rather than producing demo runs. Schedule status reports dispatch attempts; answer completion is visible in AI Answers. Doubao web runs from the Accounts page through the local agent/browser and is intentionally not part of API schedules. Existing report-generation schedules and the daily rolling suggestion-count refresh remain enabled.

## Assistants and channels

| Assistant | Channel | Notes |
|---|---|---|
| GPT | OpenAI Responses API + web search | API key required for live probing |
| Doubao | Doubao Ark API | This is the API channel; it is separate from the optional doubao.com web collector |
| DeepSeek | DeepSeek Responses API + `deepseek_web_search` | `deepseek-flash` by default |

Live probing needs API keys (`OPENAI_API_KEY`, `DEEPSEEK_API_KEY`, `DOUBAO_ARK_API_KEY`). Fixture mode is available for demonstrations and tests, and its results are not real measurements. Live mode without a key fails with a clear error.

## Stack

Laravel 12 / PHP ^8.3 (8.4 in Docker), Postgres 16, Redis, Vite 7, Blade + Tailwind. V1.0 is single-tenant per installation; Brand is the root scope.

## Detailed Docker setup

```bash
cp .env.example .env
docker compose build
docker compose run --rm --no-deps app composer install
npm ci && npm run build
docker compose run --rm --no-deps app php artisan key:generate
docker compose up -d postgres redis
docker compose run --rm app php artisan migrate --force
docker compose up -d
```

- App: http://localhost:18081 (port via `APP_PORT`; also update `APP_URL` in `.env`)
- Seed the demo fixture ("Lumina Air", 12 prompts / 72 runs): `docker compose exec app php artisan db:seed --class=AnalysisFixtureSeeder`

Compose bind-mounts the repository, so PHP dependencies must be installed in the checkout even though the image also installs them. The app uses `artisan serve --no-reload` to preserve Compose's `DB_HOST=postgres` and `REDIS_HOST=redis` overrides; `.env` keeps loopback hosts for native runs. After changing `.env`, recreate app and queue with `docker compose up -d --force-recreate app queue`. The queue service restarts automatically after its configured job/time limits.

Native (no Docker): PHP 8.3+ + Postgres + Redis, then `composer install`, `npm install && npm run build`, `php artisan migrate`, `php artisan serve`.

## Dashboard

The dashboard (Blade + Tailwind) lives under `/dashboard` (Breeze session auth). First run: register an account at `/register`, then onboard a brand at `/onboarding` (brand + website → terms/topics review → bank review + activate). With no brand at all, `/dashboard` redirects to onboarding.

| Route | What it shows |
|---|---|
| `GET /dashboard` | Overview: per-assistant component metrics, GEOVis visibility score, explicit ranks, the per-assistant × per-market matrix, lost-answer counts, competitor rail, Run now, recent answers |
| `GET /dashboard/brands/{brand}/answers` | AI Answers list (filter by assistant / market / prompt) |
| `GET /dashboard/brands/{brand}/answers/{run}` | One answer: full text, brands named, first-mention position, explicit recommendation rank with evidence, sentiment development status, citations |
| `GET /dashboard/brands/{brand}/sources` | Cited-sources board (domain, type, citations, answers, share) + source mix |
| `GET /dashboard/brands/{brand}/gaps` | Lost answers, topic gaps, source gaps + "recommended but never cited" (tracked competitors mentioned in answers but never cited from their own domains) |
| `GET /dashboard/brands/{brand}/competitors` | Tracked vs suggested competitor rail: accept / remove / re-track + manual add |
| `GET /dashboard/brands/{brand}/reports` | Latest scheduled report (weekly/monthly) + history + CSV/JSON export |
| `GET /dashboard/brands/{brand}/prompts` | Per-prompt run / mention / citation stats |
| `POST /dashboard/brands/{brand}/probe` | Dispatch probe runs for the active bank |

Every number is per-assistant, side by side, with `n` stated; click any metric to see the runs behind it. The interactive parts (market filter, assistant switchers) fetch from the REST API below with the session cookie - one contract, two consumers. CSV/JSON export buttons on each assistant card hit the API export endpoint.

The shared Brand selector on Overview, AI Answers, Sources, Gaps, Competitors, Prompts, and Reports keeps you on the current panel. The selected brand is remembered in the browser session and preserved through Accounts and the navigation links; Accounts collection defaults to that brand. Switching brands clears answer, prompt, and report detail IDs while retaining assistant/channel/market filters. Metrics, Sources, Gaps, and newly generated reports restrict answers to the selected brand's prompt bank. A deleted remembered brand falls back to the first remaining brand; explicitly requested unknown brands still return 404.

Demo data: `php artisan db:seed --class=AnalysisFixtureSeeder` loads the "Lumina Air" fixture (12 prompts / 72 runs / 381 citations / 154 mentions), then open `/dashboard` to see it.

**Visibility and rank methodology.** `geovis-visibility-v1` is a GEOVis-defined score, not GEOly's AIGVR and not a recommendation probability:

`score = 100 * (0.50 * mention_rate + 0.25 * prominence + 0.25 * own_domain_citation_rate)`

All three components use the same eligible answered runs. Each answer contributes at most one mention and one owned-domain citation. Prominence is `1 - first_mention_character_offset / answer_character_length`, clamped to 0-1, with zero for unmentioned answers, then averaged over all eligible answers. Recommendation rank is reported separately rather than changing the formula for answers without ordered recommendations. Sentiment and retrieved source-page metadata are excluded.

Empty answers, explicitly marked demo/fixture results, and known incomplete citation captures are excluded from the score. Web answers need `reference_summary.source_metric_eligible=true`; API answers use their returned citation lists. Explicit brand domains take precedence over the brand website host; owned domains and their subdomains match. A missing domain or an empty eligible sample produces a null score, not zero or reweighted components. The API exposes the version, weights, components, status, eligible `n`, and excluded count. Existing component metrics retain their original sample rules, so their values may differ from the score's filtered components. Compare scores using consistent prompt banks, markets, channels, and capture coverage.

Rank extraction (`explicit_order_v1`) is conservative and rule-based: explicit numeric rank markers, tables with a rank column, or sequential numbered lists with ranking context in the question/answer. Generic numbered options, unordered lists, and mention order do not establish recommendation rank. Unsupported formats remain unranked; conflicting positions for the brand are excluded from rank summaries. Mean rank uses answers where the brand has an unambiguous rank (lower is better). First-place rate divides brand-first answers by answers with an explicit ranking, including rankings where the brand is absent; it is not the rate over all answers. Answer details expose the supporting line. No source-page fetch or semantic sentiment classifier is involved.

For `per_day`, scores, components, rank means, and first-place rates average defined daily values with equal day weight; counts sum. The API includes daily evidence. CSV exports add `visibility_score_v1` (0-100), `mean_explicit_rank` (ordinal), and `first_place_rate` (0-1); unavailable values are blank. JSON includes the score methodology. Historical saved reports are not rewritten.

## REST API v1

Brand-scoped, per-assistant, never blended. Base path `/api/v1`.

**Auth:** Sanctum. Programmatic clients use Bearer tokens - issue one with `POST /api/v1/tokens` (email + password, returns the token once; store it), then send `Authorization: Bearer <token>`. `DELETE /api/v1/tokens` revokes the token the request authenticated with. Unauthenticated requests return 401. The dashboard's own JS authenticates with the session cookie instead (Sanctum stateful middleware) - the host you visit the dashboard on must be a Sanctum stateful domain (see `SANCTUM_STATEFUL_DOMAINS` in `.env.example`).

**Guards:** every endpoint that takes `assistant` returns 400 on a missing or invalid value - metrics are never blended across assistants. `base=all_runs|per_day` (default `all_runs`); invalid base → 400. Flagged-off metrics are  *absent* from `/metrics`, never zero-filled. The optional `project` query param is validated but does not select a brand; use the brand ID in the URL.

| Method | Path | Notes |
|---|---|---|
| `POST` | `/api/v1/tokens` | Login → Bearer token (throttled) |
| `DELETE` | `/api/v1/tokens` | Revoke the current token |
| `GET` | `/api/v1/brands` | Brand list (+ counts) |
| `GET` | `/api/v1/brands/{brand}` | One brand (+ domains/aliases/active bank version) |
| `GET` | `/api/v1/brands/{brand}/metrics?assistant=&base=&market=` | `computeAll()` payload; `n` stated; `market` = `all` or a 2-letter country code (prompts with no country fall under `all` only) |
| `GET` | `/api/v1/brands/{brand}/gaps?assistant=` | Lost answers, topic gaps, source gaps + 4th gap `recommended_never_cited`; 404 when gaps are disabled |
| `GET` | `/api/v1/brands/{brand}/sources?assistant=&market=` | Source mix + AI DA + cited-sources board |
| `GET` | `/api/v1/brands/{brand}/prompts` | Per-prompt stats (runs / brand mentions / owned citations per assistant) |
| `GET` | `/api/v1/brands/{brand}/runs?assistant=&prompt_id=` | Paginated runs (`limit`/`offset`, clamped); `prompt_id` is a uuid or row id |
| `GET` | `/api/v1/brands/{brand}/answers/{run}` | One answer by run uuid: full text, citations, mentions |
| `GET` | `/api/v1/brands/{brand}/topics` | Topics with prompt counts |
| `GET` | `/api/v1/brands/{brand}/competitors?status=` | Tracked + suggested (`status` = tracked/suggested/removed) |
| `POST` | `/api/v1/brands/{brand}/competitors` | Manual add (name + domains[] + aliases[]); a name matching a suggested/removed row re-tracks it instead of minting a duplicate |
| `POST` | `/api/v1/brands/{brand}/competitors/{competitor}/accept` | suggested/removed → tracked, same row (history + spellings preserved) |
| `POST` | `/api/v1/brands/{brand}/competitors/{competitor}/remove` | tracked/suggested → removed, reversible via accept |
| `GET` | `/api/v1/brands/{brand}/reports` | Scheduled reports (weekly/monthly), newest first |
| `GET` | `/api/v1/brands/{brand}/reports/{report}` | One report with its full payload |
| `GET` | `/api/v1/brands/{brand}/reports/{report}/export?format=csv\|json` | Report export (same sections as the payload, flattened) |
| `GET` | `/api/v1/brands/{brand}/export?format=csv\|json&assistant=&base=&market=` | Metrics + runs; CSV and JSON carry the same rows |
| `POST` | `/api/v1/brands/{brand}/probe` | Dispatch probe jobs (202): `assistant` required, `prompt_ids` optional (else the active bank's `tier`, default `core`), `repeats` 1-10 (default 3) |

Notes: `market`-scoped metrics report a brand/assistant-wide `n_runs` (`Sample::allRuns()` deliberately ignores the market's prompt filter - prototype semantics); `n_answers`/`n_prompts` are market-scoped. Brand ownership applies to all run counts. Gap analysis is pooled-only - a non-`all` market on `/gaps` is a 400. Doubao API probing goes through Ark; web collection uses the local agent from Accounts.

## Tests

```bash
vendor/bin/phpunit            # full suite (SQLite in-memory)
vendor/bin/pint --test        # style check
```

The legacy metrics are parity-gated against the Python reference prototype: the same demo fixture must produce identical legacy values (max float delta 0.0). Additive GEOVis visibility/rank metrics and the sentiment development status are excluded from that comparison and covered by dedicated tests. See `tests/Feature/GeoVis/Analysis/MetricsParityTest.php`.
