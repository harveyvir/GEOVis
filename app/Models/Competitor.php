<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Competitor extends Model
{
    protected $fillable = [
        'name',
        'aliases',
        'domains',
        'is_active',
        'source',
        'status',
        'mentions_30d',
        'brand_id',
    ];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'domains' => 'array',
            'is_active' => 'boolean',
            'mentions_30d' => 'integer',
            'brand_id' => 'integer',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    /**
     * The terms the mention extractor and competitor report match on:
     * the competitor name plus every alias, trimmed, de-duplicated.
     * Aliases may be plain strings or `['alias' => ...]` records.
     *
     * @return list<string>
     */
    public function matchTerms(): array
    {
        $terms = collect([$this->name])
            ->merge(collect($this->aliases ?? [])->map(
                static fn (mixed $term): string => is_array($term) ? (string) ($term['alias'] ?? '') : (string) $term
            ))
            ->map(static fn (string $term): string => trim($term))
            ->filter(static fn (string $term): bool => $term !== '')
            ->unique()
            ->values();

        return $terms->all();
    }
}
