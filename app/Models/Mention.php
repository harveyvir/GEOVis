<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Mention extends Model
{
    protected $fillable = [
        'probe_run_id',
        'entity',
        'entity_type',
        'position',
        'linked',
        'sentiment',
        'claim_text',
        'competitor_id',
    ];

    protected function casts(): array
    {
        return [
            'probe_run_id' => 'integer',
            'position' => 'integer',
            'linked' => 'boolean',
            'competitor_id' => 'integer',
        ];
    }

    public function probeRun(): BelongsTo
    {
        return $this->belongsTo(ProbeRun::class, 'probe_run_id');
    }

    public function competitor(): BelongsTo
    {
        return $this->belongsTo(Competitor::class, 'competitor_id');
    }
}
