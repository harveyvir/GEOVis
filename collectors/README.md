# Collectors

Python collector tools vendored into GEOVis. They are invoked as CLIs —
from the host for browser-driven collection, from Artisan commands for
export/import wiring. They are **not** imported by the Laravel app.

## Provenance

Haodi-owned code from GEOFlow's `web/rewriter` branch (October 2026),
copied verbatim — filenames and behavior unchanged. The branch is the
Phase 1 Doubao measurement MVP: a Playwright/CDP web collector, a
panel-scoped reference extractor, an audit workflow, and a Douyin
metadata adapter. See `LOCAL_TEST.md` for the fresh local test sequence
and `../files/geovis-collector-integration-plan-2026-11-20.md` (goal
workspace) for the integration plan.

## Contents

Host agent (phase A — the panel's Run now button talks to this):

- `geovis_agent.py` — long-running host daemon (stdlib HTTP,
  127.0.0.1:18900): `GET /health`, `POST /jobs`, `GET /jobs/{id}`,
  `POST /jobs/{id}/cancel`. Runs collect → extract → enrich as
  subprocesses of the tools below; one job at a time; job log
  `agent-jobs.jsonl` in the data dir. See `AGENT.md`.
- `agent.json.example` — agent config template (copy to the
  gitignored `agent.json` and set each account's `profile_dir`).
- `com.geovis.agent.plist` — launchd service: auto-start on login.
- `AGENT.md` — install, config, API, troubleshooting.
- `tests/test_geovis_agent.py` — agent unit + HTTP smoke tests
  (`python3 -m unittest discover -s collectors/tests -v`).

Doubao web collector (consumer web UI via logged-in Chrome + CDP):

- `doubao_phase1_collect.py` — collect answers + reference panels
  (`collect`, `validate-prompts`, `capture-references`,
  `revisit-answer` subcommands)
- `doubao_references.py` — panel-scoped reference-card collection
  (targets the `搜索 N 个关键词，参考 M 篇资料` entry; never generic
  page links)
- `doubao_answer_structure.py` — answer-boundary capture
- `doubao_extract.py` — normalize raw captures into versioned
  `observations.jsonl` / `references.jsonl` / `mentions.jsonl` +
  `manifest.json` (`doubao-extraction-v2`)
- `doubao_brands.py` — entity registry, alias expansion, candidate
  discovery from tables/lists
- `doubao_audit.py` — human-review audit workflow
- `doubao_phase1_process.py` — batch processing helper
- `reprocess_doubao_revisits.py`, `export_doubao_revisits.py` —
  revisit reprocessing/export

Douyin metadata adapter (citation-driven video metadata):

- `douyin_metadata.py` — per-video title/description, author followers
  and likes received, engagement (likes/comments/favorites/shares);
  schema `douyin-source-v4`
- `reprocess_douyin_snapshots.py` — recover note text from saved HTML
  without revisiting Douyin

## Runtime requirements (host-side collection only)

- Python 3.10+
- `playwright` Python package + installed browsers (`playwright install chromium`)
- Google Chrome (for CDP attach to a logged-in profile)
- A logged-in Doubao Chrome profile (per-account user-data-dir) for the
  Doubao collector; a logged-in Douyin profile is optional (anonymous
  headless mode exists but hits challenges sooner)

The Laravel container has none of these: collection runs **on the host**,
and only export/import run inside the container. See `LOCAL_TEST.md`.

## Do not edit in place

If a tool needs a fix, fix it upstream (GEOFlow `web/rewriter`) and
re-vendor, so the two copies do not drift. If a GEOVis-only change is
unavoidable, record it in this file with the date and reason.
