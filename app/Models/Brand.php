<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Brand extends Model
{
    protected $fillable = [
        'name',
        'language',
        'description',
        'tone_of_voice',
        'prohibited_claims',
        'default_disclosures',
        'enabled',
        'website_url',
        'domains',
        'aliases',
        'brand_understanding_json',
        'active_bank_version',
    ];

    protected function casts(): array
    {
        return [
            'prohibited_claims' => 'array',
            'default_disclosures' => 'array',
            'enabled' => 'boolean',
            'domains' => 'array',
            'aliases' => 'array',
            'brand_understanding_json' => 'array',
        ];
    }

    /**
     * Setup is incomplete until a prompt bank version is activated —
     * the brand exists (onboarding step 1 creates it) but the wizard
     * was never finished. See BrandSetupService for resume targets.
     */
    public function setupIncomplete(): bool
    {
        return $this->active_bank_version === null
            || trim((string) $this->active_bank_version) === '';
    }

    public function scopeSetupIncomplete(Builder $query): Builder
    {
        return $query->where(static function (Builder $query): void {
            $query->whereNull('active_bank_version')
                ->orWhere('active_bank_version', '');
        });
    }

    public function prompts(): HasMany
    {
        return $this->hasMany(Prompt::class, 'brand_id');
    }

    public function topics(): HasMany
    {
        return $this->hasMany(Topic::class, 'brand_id');
    }

    public function competitors(): HasMany
    {
        return $this->hasMany(Competitor::class, 'brand_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'brand_id');
    }
}
