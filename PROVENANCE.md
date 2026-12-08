# Provenance

GEOVis is a fresh Laravel 12 application. It contains **no code copied from
upstream `yaojingang/GEOFlow`** (AGPL-3.0). The code it reuses comes only from
work authored in Haodi Ma's own fork, `mhd0528/GEOFlow`, plus fresh rewrites
written from behavior specifications.

## Source commit

Borrowed code was taken from `mhd0528/GEOFlow`, branch
`feature/visibility-analysis`, commit `00d54fd` (Phases 1–4 of the analysis
module, PR #2), itself based on main @ `52fd3ed`.

## What was borrowed (Haodi-owned, per the blob-level provenance check)

Provenance was verified 2026-11-18 by comparing every file of the fork
against upstream `yaojingang/GEOFlow` @ `v3.1.0` (3,132 files: 2,989
byte-identical upstream, 41 modified, 102 fork-only). Only fork-only or
fork-authored files were borrowed:

- The metrics engine (`Analysis/MetricsService`, `RateMetrics`,
  `PositionMetrics`, `SourceMetrics`, `FanoutMetrics`, `GapAnalysisService`,
  `Sample`, `MetricsMath`) — all 10 visibility metrics, both sampling bases,
  parity-gated against the Python reference prototype.
- `SourceTaxonomy` + `MentionExtractor` (+ the `geoflow.taxonomy.*` config
  block, renamed to `geovis.*`).
- The prompt/mention schema (`AiVisibilityPrompt`, `AiVisibilityMention` +
  migrations) and the `BrandProfile` model + `brand_profiles` create block
  (from the fork-only migration `2026_08_31_130000`).
- The provider clients `GptResponsesClient` and `DeepSeekResponsesClient`,
  the probe job + probe command + scheduler entries.
- The fixture seeder + demo JSONs and the 167-test analysis-module suite
  (including the parity test).

## What was rewritten fresh (never copied)

These files exist upstream as byte-identical AGPL code, so GEOVis rewrote
them from their behavior contracts instead of copying them:

- Base models/migrations (`ProbeRun`, `Citation`, `Competitor`,
  `CompetitorDetection`) — fresh minimal migrations with the fork-authored
  layered columns folded in.
- The result normalizer + value objects + endpoint policy + HTTP factory.
- The competitor parser, report service, and detection service (the
  detection prompt was rewritten; the literal-occurrence hallucination
  guard was kept as a behavior).
- The Doubao Ark client (fresh, following the fork-authored GPT client
  pattern). The search-custom client was dropped from v0.1: it is upstream
  code wrapping a third-party search API, not Doubao.
- The outbound HTTP stack (fresh minimal safe wrapper: host allowlist +
  timeouts + response-size limits).

## What was NOT borrowed

- **No GEOFlow UI code**: the admin shell, Blade views, dashboard CSS/layout,
  and dashboard JS rendering were not copied. The GEOVis UI is designed
  fresh, following GEOly's layout/UX patterns with original implementation
  (no GEOly assets, copy, or code either).
- **No upstream code at all**: no file in GEOVis is byte-identical to any
  blob in upstream `yaojingang/GEOFlow` @ `v3.1.0`. The P1 blob-check
  (`git hash-object` comparison against the upstream clone) verifies this.
- No Douyin/Xiaohongshu publishing code (publish-only services; deferred
  until GEOVis grows publishing). No legacy Prompt/Keyword models, no
  frozen 6-KPI analytics page, no `AiVisibilityService` orchestration, no
  `DeepSeekAnalysisClient`, no browser extension, no AdminUiRegistry, no
  upgrade-plan pinning, no legacy schema monolith.

## License note

GEOVis ships under the Apache License 2.0, matching the license Haodi
selected when creating the repository. "Haodi-owned" is a provenance
verdict from the tree diff, not a license verdict: legal review is still
recommended before any commercial hosted launch, to confirm the CLA
position on reusing fork-authored code.
