<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompetitorDetection extends Model
{
    /**
     * One row per (run, name) occurrence: the LLM named `name` in this
     * run's answer and the name passed the literal-occurrence guard
     * (see CompetitorDetectionService). `raw_response` is the model's
     * output text for the run — the exact string the parser consumed —
     * kept on every row so each detection is auditable on its own.
     * The (probe_run_id, name) unique pair enforces the per-run dedupe.
     */
    protected $fillable = [
        'probe_run_id',
        'name',
        'raw_response',
        'model_id',
    ];

    protected function casts(): array
    {
        return [
            'probe_run_id' => 'integer',
        ];
    }

    public function probeRun(): BelongsTo
    {
        return $this->belongsTo(ProbeRun::class, 'probe_run_id');
    }
}
