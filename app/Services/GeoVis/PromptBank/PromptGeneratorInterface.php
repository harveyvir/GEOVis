<?php

namespace App\Services\GeoVis\PromptBank;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Topic;
use Illuminate\Support\Collection;

/**
 * Stage 1–3 prompt generation (intent expansion, entity/competitor
 * injection, demand shaping). The interface is the seam for a future
 * LLM-backed generator: it plugs in here, and PromptBankService's
 * stage 4 (dedup / tiering / versioning) applies unchanged. The v0.1
 * default is TemplatePromptGenerator — no API keys, no network.
 *
 * A candidate is a plain array; stage 4 (PromptBankService) owns
 * canonicalization, dedup, branded classification, tiering, and
 * persistence, so generators never touch the database.
 */
interface PromptGeneratorInterface
{
    /**
     * @param  Collection<int, Topic>  $topics
     * @param  Collection<int, Competitor>  $competitors  Tracked competitors only.
     * @param  list<string>  $languages
     * @return list<array{text: string, topic_id: int|null, topic_name: string|null, intent: string, language: string}>
     */
    public function generate(Brand $brand, Collection $topics, Collection $competitors, array $languages): array;
}
