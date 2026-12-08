<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use App\Models\Topic;
use Illuminate\Http\JsonResponse;

/**
 * Topic list for a brand, with each topic's prompt count (the GEOly
 * topic rail, as data).
 */
class TopicController extends Controller
{
    public function index(Brand $brand): JsonResponse
    {
        $topics = $brand->topics()->withCount('prompts')->orderBy('id')->get();

        return response()->json([
            'brand' => $brand->name,
            'topics' => $topics->map(fn (Topic $topic): array => [
                'id' => $topic->id,
                'name' => $topic->name,
                'intent' => $topic->intent,
                'prompts_count' => (int) $topic->prompts_count,
            ])->all(),
            'total' => $topics->count(),
        ]);
    }
}
