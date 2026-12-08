<?php

namespace App\Services\GeoVis\Onboarding;

use App\Models\Brand;
use App\Models\ProbeRun;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BrandDeletionService
{
    public function delete(Brand $brand): void
    {
        DB::transaction(static function () use ($brand): void {
            $brand = Brand::query()->lockForUpdate()->findOrFail($brand->id);
            $promptIds = $brand->prompts()->pluck('id');
            if (ProbeRun::query()->whereIn('prompt_id', $promptIds)
                ->whereIn('status', [ProbeRun::STATUS_QUEUED, ProbeRun::STATUS_RUNNING])->exists()) {
                throw new InvalidArgumentException(__('Wait for this brand\'s queued or running probes to finish before deleting it.'));
            }

            // Delete runs before prompts: both foreign keys use nullOnDelete.
            // Run children cascade; shared source posts and raw files stay.
            ProbeRun::query()->whereIn('prompt_id', $promptIds)->delete();
            $brand->prompts()->delete();
            $brand->topics()->delete();
            $brand->competitors()->delete();
            $brand->reports()->delete();
            $brand->delete();
        });
    }
}
