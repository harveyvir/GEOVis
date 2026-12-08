<?php

namespace App\Services\GeoVis\Onboarding;

use App\Models\Brand;
use Illuminate\Database\Eloquent\Collection;

/**
 * Where an unfinished brand setup stopped, and where "Continue setup"
 * should take the user. Incomplete = no active bank version yet; the
 * resume target follows from what already exists:
 *
 * - a generated bank (prompts) → step 3, bank review/activate;
 * - a website understanding but no bank → step 2, terms/topics;
 * - neither (interrupted during the step-1 fetch) → retry the fetch
 *   for the existing brand.
 *
 * Activated brands have no setup state (null) and never appear in the
 * incomplete list.
 */
class BrandSetupService
{
    public const STEP_FETCH = 'fetch';

    public const STEP_TOPICS = 'topics';

    public const STEP_BANK = 'bank';

    /**
     * All incomplete setups, oldest first, with prompt existence
     * preloaded so state() does not query per brand.
     *
     * @return Collection<int, Brand>
     */
    public function incompleteBrands(): Collection
    {
        return Brand::query()
            ->setupIncomplete()
            ->withExists('prompts')
            ->orderBy('id')
            ->get();
    }

    /**
     * The resume state for one brand, or null when setup is complete
     * (bank activated).
     *
     * @return array{step: string, step_label: string, continue_url: string|null, retry: bool}|null
     */
    public function state(Brand $brand): ?array
    {
        if (! $brand->setupIncomplete()) {
            return null;
        }

        if ($this->hasBank($brand)) {
            return [
                'step' => self::STEP_BANK,
                'step_label' => __('Step 3 of 3 — review and activate the prompt bank'),
                'continue_url' => route('onboarding.bank', ['brand' => $brand->id]),
                'retry' => false,
            ];
        }

        if ($brand->brand_understanding_json !== null) {
            return [
                'step' => self::STEP_TOPICS,
                'step_label' => __('Step 2 of 3 — review terms and topics'),
                'continue_url' => route('onboarding.topics', ['brand' => $brand->id]),
                'retry' => false,
            ];
        }

        return [
            'step' => self::STEP_FETCH,
            'step_label' => __('Step 1 of 3 — website fetch not completed'),
            'continue_url' => null,
            'retry' => true,
        ];
    }

    private function hasBank(Brand $brand): bool
    {
        // withExists('prompts') preloads prompts_exists in lists; a
        // lone brand (dashboard) falls back to one existence query.
        $exists = $brand->getAttribute('prompts_exists');
        if ($exists !== null) {
            return (bool) $exists;
        }

        return $brand->prompts()->exists();
    }
}
