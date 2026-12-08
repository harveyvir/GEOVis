# Composite visibility score — weights (NOT SHIPPED in v0.1)

**Status: documentation only. There is no composite score in the v0.1
API or dashboard, by Haodi's decision (components first).** This doc
records what the score would be built from and how its weights would be
derived once real probing data exists — so the work is specified, not
improvised, when the time comes.

## Why v0.1 ships components only

A composite score is a weighted combination of the component metrics.
Weights tuned on the wrong data are worse than no score: they present a
single confident number whose construction nobody can defend. GEOVis
v0.1 has no real probing data — the only data available is fixture/demo
data (the 12-prompt "Lumina Air" fixture), and weights fit to 72
hand-built runs would be meaningless. The components (mention rate,
citation share, Share of Model, citation rate, citation persistence,
first-mention position, source mix, AI DA, fanout) are each directly
interpretable and each states its own `n`; shipping them first lets
users learn what the numbers mean before any single number summarizes
them. (GEOly's own AIGVR weights leave 10% unexplained — 40 + 25 + 25 =
90 — which is exactly the kind of opacity to avoid.)

## Candidate component set

The score, when built, combines the per-assistant components the engine
already computes (all on the `all_runs` base, per assistant — never
blended across assistants):

| Component | What it measures | Direction |
|---|---|---|
| `mention_rate` | share of answers naming the brand | higher = better |
| `citation_share` | share of citations pointing at the brand's domains | higher = better |
| `share_of_model` | brand mentions as a share of all brand+competitor mentions | higher = better |
| `citation_rate` | share of brand-mentioning answers that cite the brand | higher = better |
| `citation_persistence` | share of prompts where the brand is cited in every repeat | higher = better |
| `first_mention_position` (normalized) | how early the brand first appears in an answer (0 = first, 1 = last) | lower = better (invert) |
| `ai_da` top-domain share (optional) | concentration of citations on the brand's top domain | higher = better |

Excluded for now: `query_fanout` (a property of the assistant's
retrieval, not of the brand's visibility) and `source_mix` (a breakdown,
not a scalar). Gaps are diagnostic, not score inputs.

## Weight-derivation method (to run once real data exists)

### Data required

1. **At least 4 weeks of daily probing** on the core bank (≥50 prompts
   × 3 assistants × 3 repeats/day), so each component has a stable
   per-day series and day-to-day noise is estimable.
2. **A judgment set:** a stratified sample of prompts (≥100, across
   intents and topics) with a human- or LLM-judged visibility rating
   per answer (e.g. 1–5: not mentioned / mentioned late / mentioned
   prominently / mentioned + cited / recommended as the top choice).
   The judgment is the target the weights are fit against — without it,
   any weighting is an opinion.
3. **(If available) an external outcome:** referral traffic or
   conversions attributable to AI-assistant answers, for a
   second-stage validation that the score tracks something real.

### Procedure

1. Standardize each component per assistant (z-score over the daily
   series) so rates and positions are comparable.
2. Fit weights by constrained regression (non-negative weights summing
   to 1) of the standardized components against the judgment-set
   ratings, per assistant. Report the fit (R²) and the per-component
   contribution.
3. Validate out of sample: hold out one week of judgments, fit on the
   rest, and check the held-out correlation. If it is weak (< 0.5),
   the score is not ready — report that, do not ship it.
4. Sensitivity check: re-fit with each component dropped in turn. A
   weight that collapses when one component is removed is unstable
   and must be shrunk toward equal weights.
5. Decide per-assistant vs global weights from the data: if the fitted
   weights differ materially across assistants, keep them separate and
   say so; if they agree, one global set is simpler and more honest.
6. Publish the weights, the fit statistics, and the judgment-set size
   alongside the score — a composite without its derivation is a black
   box.

## UNTUNED placeholder weights (DO NOT SHIP — illustrative only)

The numbers below are a **starting hypothesis for the fitting
procedure above, not tuned weights**. They are recorded only so the
first fit has a prior to compare against. Never present them as the
score's weights, and never ship a score built from them.

| Component | Placeholder weight | Basis |
|---|---|---|
| `mention_rate` | 0.25 | frequency of being named |
| `citation_share` | 0.25 | being cited, not just named |
| `share_of_model` | 0.15 | standing vs competitors |
| `first_mention_position` (inverted) | 0.20 | prominence within the answer |
| `citation_rate` | 0.10 | citation reliability |
| `citation_persistence` | 0.05 | stability across repeats |
| **Total** | **1.00** | |

Reference point only: GEOly's published AIGVR split is 40% position /
25% frequency / 25% citations (+ 10% unexplained). The placeholder
above deliberately does not copy it — GEOVis's component set and
assistant mix differ, and the fitted weights should come from GEOVis's
own judgment data.

## When to revisit

After 4 weeks of real daily probing + a completed judgment set (see
"Data required"). Until then, the dashboard shows components, and any
request for "the one number" gets this doc's answer: the components
are the product until the weights are earned.
