<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Prompt extends Model
{
    protected $fillable = [
        'uuid',
        'canonical_text',
        'intent_class',
        'entities',
        'bank_version',
        'tier',
        'language',
        'brand_id',
        'topic_id',
        'country',
        'is_branded',
    ];

    protected function casts(): array
    {
        return [
            'entities' => 'array',
            'brand_id' => 'integer',
            'topic_id' => 'integer',
            'is_branded' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Prompt $prompt): void {
            if (trim((string) $prompt->uuid) === '') {
                $prompt->uuid = (string) Str::uuid();
            }
        });
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class, 'topic_id');
    }

    public function probeRuns(): HasMany
    {
        return $this->hasMany(ProbeRun::class, 'prompt_id');
    }
}
