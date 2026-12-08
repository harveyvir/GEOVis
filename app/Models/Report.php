<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    public const TYPE_WEEKLY = 'weekly';

    public const TYPE_MONTHLY = 'monthly';

    /** @var list<string> */
    public const TYPES = [self::TYPE_WEEKLY, self::TYPE_MONTHLY];

    protected $fillable = [
        'brand_id',
        'type',
        'period_start',
        'period_end',
        'payload',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'brand_id' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
            'payload' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }
}
