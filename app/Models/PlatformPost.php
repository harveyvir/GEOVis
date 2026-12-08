<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformPost extends Model
{
    /**
     * One row per collected platform post (v0.1: Douyin videos only).
     * Counts are the displayed DOM strings (e.g. "12.3万"), not parsed
     * integers — see the platform_posts migration.
     */
    protected $fillable = [
        'citation_id',
        'platform',
        'video_id',
        'url',
        'title',
        'description',
        'author_name',
        'author_followers',
        'author_likes_received',
        'likes',
        'comments',
        'favorites',
        'shares',
        'state',
        'captured_at',
        'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'citation_id' => 'integer',
            'captured_at' => 'datetime',
            'metadata_json' => 'array',
        ];
    }

    public function citation(): BelongsTo
    {
        return $this->belongsTo(Citation::class, 'citation_id');
    }
}
