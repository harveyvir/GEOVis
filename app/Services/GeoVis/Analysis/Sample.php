<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Citation;
use App\Models\Mention;
use App\Models\ProbeRun;
use Illuminate\Database\Eloquent\Builder;

/**
 * One assistant's analysis sample: the run set a metric is computed over.
 *
 * Mirrors the prototype's `_where()` (`code/geoflow/metrics.py`): one
 * assistant, `completed` runs only, with an answer. In Laravel the answer
 * is folded into the run (`answer_text`), so "with an answer" is
 * `answer_text IS NOT NULL` — a NULL answer is the equivalent of a missing
 * answer row in the prototype.
 *
 * Optional filters narrow the sample without changing its meaning:
 * - `$promptIds`: restrict to runs of these prompt-bank rows (used by gap
 *   analysis topic gaps; an empty list means "no filter", like the
 *   prototype's `if prompt_ids:` guard).
 * - `$date`: restrict to runs created on one calendar day (`Y-m-d`, matched
 *   against the stored `created_at` wall clock; used by the per-day base).
 * - `$channel`: restrict to one collection channel (`api` | `web`). Null
 *   means "no filter" — the pooled sample, identical to the pre-channel
 *   behavior. The channel filter applies to `allRuns()` too (unlike the
 *   prompt filter): a channel-scoped payload's `n_runs` must count only
 *   that channel's runs, or its denominators are wrong. The prototype
 *   has no channel, so there is no parity constraint here — but the
 *   parity gate still runs with a null channel and must stay green.
 * - `$brandId`: restrict every run query, including `allRuns()`, to
 *   prompts owned by this brand. Preserved by date/prompt filter changes.
 */
final class Sample
{
    /**
     * @param  list<int>|null  $promptIds
     */
    public function __construct(
        public readonly string $assistant,
        public readonly ?array $promptIds = null,
        public readonly ?string $date = null,
        public readonly ?string $channel = null,
        public readonly ?int $brandId = null,
    ) {}

    /**
     * Completed runs with an answer — the sample every metric reads.
     *
     * @return Builder<ProbeRun>
     */
    public function answeredRuns(): Builder
    {
        return $this->completedRuns()->whereNotNull('probe_runs.answer_text');
    }

    /**
     * Completed runs, with or without an answer (used for `n_prompts`, which
     * the prototype counts without the answer join).
     *
     * @return Builder<ProbeRun>
     */
    public function completedRuns(): Builder
    {
        return $this->baseRuns()->where('probe_runs.status', ProbeRun::STATUS_COMPLETED);
    }

    /**
     * All runs for the assistant, any status — the prototype's `n_runs`
     * (`SELECT COUNT(*) FROM probe_runs WHERE assistant = ?`). The prompt
     * filter deliberately does NOT apply here: the prototype never filters
     * `n_runs` by prompt. Brand ownership still applies when supplied.
     *
     * @return Builder<ProbeRun>
     */
    public function allRuns(): Builder
    {
        $query = ProbeRun::query()->where('probe_runs.assistant', $this->assistant);
        if ($this->brandId !== null) {
            $query->whereHas('prompt', fn ($prompt) => $prompt->where('brand_id', $this->brandId));
        }

        if ($this->channel !== null) {
            $query->where('probe_runs.channel', $this->channel);
        }

        if ($this->date !== null) {
            $query->whereDate('probe_runs.created_at', $this->date);
        }

        return $query;
    }

    /**
     * Distinct calendar days (`Y-m-d`) the sample's answered runs fall on,
     * ascending. Defines the per-day base's day set.
     *
     * @return list<string>
     */
    public function dates(): array
    {
        return $this->answeredRuns()
            ->selectRaw('DATE(probe_runs.created_at) as d')
            ->distinct()
            ->orderBy('d')
            ->pluck('d')
            ->all();
    }

    /**
     * @return Builder<ProbeRun>
     */
    private function baseRuns(): Builder
    {
        $query = ProbeRun::query()->where('probe_runs.assistant', $this->assistant);
        if ($this->brandId !== null) {
            $query->whereHas('prompt', fn ($prompt) => $prompt->where('brand_id', $this->brandId));
        }

        if ($this->channel !== null) {
            $query->where('probe_runs.channel', $this->channel);
        }

        if ($this->promptIds !== null && $this->promptIds !== []) {
            $query->whereIn('probe_runs.prompt_id', $this->promptIds);
        }

        if ($this->date !== null) {
            $query->whereDate('probe_runs.created_at', $this->date);
        }

        return $query;
    }

    /**
     * Ids of the sample's answered runs.
     *
     * @return list<int>
     */
    public function runIds(): array
    {
        return $this->answeredRuns()->pluck('id')->all();
    }

    /**
     * Citation rows of the sample's answered runs.
     *
     * @return Builder<Citation>
     */
    public function citations(): Builder
    {
        return Citation::query()->whereIn('probe_run_id', $this->runIds());
    }

    /**
     * Mention rows of the sample's answered runs.
     *
     * @return Builder<Mention>
     */
    public function mentions(): Builder
    {
        return Mention::query()->whereIn('probe_run_id', $this->runIds());
    }

    public function withDate(?string $date): self
    {
        return new self($this->assistant, $this->promptIds, $date, $this->channel, $this->brandId);
    }

    /**
     * @param  list<int>|null  $promptIds
     */
    public function withPromptIds(?array $promptIds): self
    {
        return new self($this->assistant, $promptIds, $this->date, $this->channel, $this->brandId);
    }
}
