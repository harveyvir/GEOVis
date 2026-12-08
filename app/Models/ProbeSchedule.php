<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProbeSchedule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'next_run_at' => 'immutable_datetime', 'last_run_at' => 'immutable_datetime'];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function nextOccurrence(): CarbonImmutable
    {
        $now = CarbonImmutable::now($this->timezone);
        $next = $now->setTimeFromTimeString($this->time);
        if ($this->frequency === 'weekly') {
            $next = $next->addDays(((int) $this->weekday - $next->dayOfWeek + 7) % 7);
        }
        if ($next->lessThanOrEqualTo($now)) {
            $next = $this->frequency === 'weekly' ? $next->addWeek() : $next->addDay();
        }

        return $next->utc();
    }
}
