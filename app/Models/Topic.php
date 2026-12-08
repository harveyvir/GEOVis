<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Topic extends Model
{
    protected $fillable = [
        'brand_id',
        'name',
        'intent',
    ];

    protected function casts(): array
    {
        return [
            'brand_id' => 'integer',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function prompts(): HasMany
    {
        return $this->hasMany(Prompt::class, 'topic_id');
    }
}
