<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use App\Services\GeoVis\Probing\ProbeTrigger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Trigger probe runs for a brand (`POST /brands/{brand}/probe`):
 * dispatches one `ProbeRepeatJob` per (prompt × repeat) via the shared
 * `ProbeTrigger` service — the same trigger the dashboard's probe form
 * uses. The jobs run on the queue, so this returns 202 with the dispatch
 * count, not results.
 *
 * Body: `assistant` (required), `prompt_ids` (optional uuids — the
 * active bank's `tier` is probed when omitted), `tier` (`core`|`full`,
 * default `core`), `repeats` (1–10, default 3).
 */
class ProbeController extends Controller
{
    public function __construct(
        private readonly ProbeTrigger $trigger,
    ) {}

    public function store(Brand $brand, Request $request): JsonResponse
    {
        $assistant = $this->requireAssistant($request);
        if ($assistant instanceof JsonResponse) {
            return $assistant;
        }

        try {
            $result = $this->trigger->trigger($brand, $assistant, [
                'prompt_ids' => $request->input('prompt_ids'),
                'tier' => $request->input('tier'),
                'repeats' => $request->input('repeats'),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['detail' => $e->getMessage()], 400);
        }

        return response()->json($result, 202);
    }
}
