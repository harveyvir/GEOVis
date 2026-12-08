<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use App\Models\Competitor;
use App\Services\GeoVis\Competitors\CompetitorAliasConflictException;
use App\Services\GeoVis\Competitors\CompetitorRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Competitor registry for a brand: the tracked set plus `suggested`
 * ones (P6 fills the suggestion mechanism — the list is ranked by
 * `mentions_30d` when filtered to `suggested`). An optional `status`
 * filter narrows to one state; anything else is a 400.
 *
 * The write endpoints are the ONLY path into the tracked set (GEOly's
 * boundary — the system proposes, the user decides):
 * - `POST /competitors` — manual add (name + domains[] + aliases[]);
 *   a name matching a suggested/removed row re-tracks it instead of
 *   minting a duplicate (201 for a new row, 200 for a re-track).
 * - `POST /competitors/{id}/accept` — `suggested`/`removed` → `tracked`
 *   on the same row (history + spellings preserved).
 * - `POST /competitors/{id}/remove` — `tracked`/`suggested` → `removed`
 *   (reversible via accept).
 *
 * A spelling already attached to another entity is refused with 422
 * (the alias no-steal rule), never moved.
 */
class CompetitorController extends Controller
{
    /** @var list<string> */
    private const STATUSES = ['tracked', 'suggested', 'removed'];

    public function __construct(
        private readonly CompetitorRegistry $registry,
    ) {}

    public function index(Brand $brand, Request $request): JsonResponse
    {
        $status = $request->query('status');
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            return response()->json([
                'detail' => "Invalid status '{$status}'; expected one of tracked, suggested, removed.",
            ], 400);
        }

        $query = $brand->competitors();
        if ($status !== null) {
            $query->where('status', $status);
        }
        // Suggested rows rank by 30-day mentions (the suggestion
        // ranking); everything else reads in creation order.
        if ($status === 'suggested') {
            $query->orderByDesc('mentions_30d')->orderBy('id');
        } else {
            $query->orderBy('id');
        }
        $competitors = $query->get();

        return response()->json([
            'brand' => $brand->name,
            'competitors' => $competitors->map(fn (Competitor $competitor): array => $this->payload($competitor))->all(),
            'total' => $competitors->count(),
        ]);
    }

    public function store(Brand $brand, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'domains' => ['nullable', 'array'],
            'domains.*' => ['string', 'max:255'],
            'aliases' => ['nullable', 'array'],
            'aliases.*' => ['string', 'max:120'],
        ]);

        try {
            $result = $this->registry->add(
                $brand,
                $validated['name'],
                $validated['domains'] ?? [],
                $validated['aliases'] ?? [],
            );
        } catch (CompetitorAliasConflictException $exception) {
            return response()->json(['detail' => $exception->getMessage()], 422);
        }

        return response()->json([
            'competitor' => $this->payload($result['competitor']),
            're_tracked' => $result['re_tracked'],
            'created' => $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    public function accept(Brand $brand, Competitor $competitor): JsonResponse
    {
        if ((int) $competitor->brand_id !== (int) $brand->id) {
            return response()->json(['detail' => 'Competitor not found'], 404);
        }

        $result = $this->registry->accept($brand, $competitor);

        return response()->json([
            'competitor' => $this->payload($result['competitor']),
            're_tracked' => $result['re_tracked'],
        ]);
    }

    public function remove(Brand $brand, Competitor $competitor): JsonResponse
    {
        if ((int) $competitor->brand_id !== (int) $brand->id) {
            return response()->json(['detail' => 'Competitor not found'], 404);
        }

        return response()->json([
            'competitor' => $this->payload($this->registry->remove($brand, $competitor)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Competitor $competitor): array
    {
        return [
            'id' => $competitor->id,
            'name' => $competitor->name,
            'aliases' => $competitor->aliases ?? [],
            'domains' => $competitor->domains ?? [],
            'status' => $competitor->status,
            'source' => $competitor->source,
            'mentions_30d' => (int) $competitor->mentions_30d,
            'is_active' => (bool) $competitor->is_active,
        ];
    }
}
