<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use Illuminate\Http\JsonResponse;

/**
 * Brand endpoints: the brand list and one brand's profile. Single-tenant
 * v0.1 — Brand is the root — but the list shape already carries the
 * counts a multi-brand client needs, and the `project` query param is
 * reserved (see `ValidateProjectScope`).
 */
class BrandController extends Controller
{
    public function index(): JsonResponse
    {
        $brands = Brand::query()
            ->withCount(['prompts', 'topics', 'competitors'])
            ->orderBy('id')
            ->get();

        return response()->json([
            'brands' => $brands->map(fn (Brand $brand): array => $this->brandPayload($brand))->all(),
            'total' => $brands->count(),
        ]);
    }

    public function show(Brand $brand): JsonResponse
    {
        $brand->loadCount(['prompts', 'topics', 'competitors']);

        return response()->json($this->brandPayload($brand));
    }

    /**
     * @return array<string, mixed>
     */
    private function brandPayload(Brand $brand): array
    {
        return [
            'id' => $brand->id,
            'name' => $brand->name,
            'website_url' => $brand->website_url,
            'domains' => $brand->domains ?? [],
            'aliases' => $brand->aliases ?? [],
            'description' => $brand->description,
            'language' => $brand->language,
            'enabled' => (bool) $brand->enabled,
            'active_bank_version' => $brand->active_bank_version,
            'prompts_count' => (int) ($brand->prompts_count ?? $brand->prompts()->count()),
            'topics_count' => (int) ($brand->topics_count ?? $brand->topics()->count()),
            'competitors_count' => (int) ($brand->competitors_count ?? $brand->competitors()->count()),
            'created_at' => $brand->created_at?->toDateTimeString(),
            'updated_at' => $brand->updated_at?->toDateTimeString(),
        ];
    }
}
