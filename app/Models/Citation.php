<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Citation extends Model
{
    protected $fillable = [
        'probe_run_id',
        'source_type',
        'citation_key',
        'title',
        'url',
        'domain',
        'site_name',
        'snippet',
        'summary',
        'content_excerpt',
        'published_at',
        'rank',
        'rank_score',
        'authority_level',
        'metadata_json',
        'platform_id',
        'media_type',
        'source_class',
        'source_platform',
        'confidence',
        'failure_reason',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'probe_run_id' => 'integer',
            'published_at' => 'datetime',
            'rank' => 'integer',
            'rank_score' => 'float',
            'metadata_json' => 'array',
            'confidence' => 'float',
            'position' => 'integer',
        ];
    }

    public function probeRun(): BelongsTo
    {
        return $this->belongsTo(ProbeRun::class, 'probe_run_id');
    }
}
