<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use App\Models\Brand;
use App\Models\Topic;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Topic mapping: topics are derived from the website content (topic
 * seeds) + optional seed keywords, and stay user-editable (P5 wires
 * the UI onto create/update/delete here).
 *
 * A topic's `intent` is its PRIMARY intent label — the generation
 * pipeline still expands every topic across all four intents; the
 * label records what the topic is mostly about (comparison topics get
 * comparison-flavoured seeds, branded topics name the brand, …).
 * Dedupe is by normalized name per brand.
 */
class TopicService
{
    public const INTENTS = ['discovery', 'comparison', 'use-case', 'branded'];

    /**
     * Derive topics from understanding seeds + seed keywords.
     *
     * @param  list<string>  $seedKeywords
     * @return Collection<int, Topic> The brand's topics after derivation (existing + new).
     */
    public function deriveFromUnderstanding(Brand $brand, BrandUnderstandingResult $understanding, array $seedKeywords = []): Collection
    {
        foreach ($understanding->topicSeeds as $seed) {
            $this->createTopic($brand, $seed, $this->inferIntent($seed, $brand));
        }

        foreach ($seedKeywords as $keyword) {
            $keyword = trim((string) $keyword);
            if ($keyword === '') {
                continue;
            }
            $this->createTopic($brand, $keyword, $this->inferIntent($keyword, $brand));
        }

        return $brand->topics()->orderBy('id')->get();
    }

    /**
     * Create a topic, or return the existing one when the normalized
     * name already exists for this brand.
     */
    public function createTopic(Brand $brand, string $name, ?string $intent = null): Topic
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw new InvalidArgumentException('Topic name must not be empty.');
        }
        if ($intent !== null && ! in_array($intent, self::INTENTS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown topic intent "%s". Expected one of: %s.',
                $intent,
                implode(', ', self::INTENTS),
            ));
        }

        $existing = $brand->topics()->get()->first(
            fn (Topic $topic): bool => $this->normalizeName($topic->name) === $this->normalizeName($name)
        );
        if ($existing !== null) {
            return $existing;
        }

        return $brand->topics()->create([
            'name' => $name,
            'intent' => $intent ?? 'discovery',
        ]);
    }

    /**
     * @param  array{name?: string, intent?: string|null}  $attributes
     */
    public function updateTopic(Topic $topic, array $attributes): Topic
    {
        if (array_key_exists('name', $attributes)) {
            $name = trim((string) $attributes['name']);
            if ($name === '') {
                throw new InvalidArgumentException('Topic name must not be empty.');
            }
            // Renaming onto an existing sibling is a merge-by-delete:
            // refuse it and let the caller delete explicitly.
            $collision = $topic->brand->topics()
                ->where('id', '!=', $topic->id)
                ->get()
                ->first(fn (Topic $other): bool => $this->normalizeName($other->name) === $this->normalizeName($name));
            if ($collision !== null) {
                throw new InvalidArgumentException(sprintf(
                    'A topic named "%s" already exists for this brand.',
                    $name,
                ));
            }
            $topic->name = $name;
        }

        if (array_key_exists('intent', $attributes)) {
            $intent = $attributes['intent'];
            if ($intent !== null && ! in_array($intent, self::INTENTS, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown topic intent "%s". Expected one of: %s.',
                    (string) $intent,
                    implode(', ', self::INTENTS),
                ));
            }
            $topic->intent = $intent;
        }

        $topic->save();

        return $topic;
    }

    public function deleteTopic(Topic $topic): void
    {
        // Prompts keep their rows: topic_id is nullable with
        // nullOnDelete, so deleting a topic orphans its prompts
        // instead of deleting history.
        $topic->delete();
    }

    public function normalizeName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }

    /**
     * Heuristic primary-intent inference for a derived topic. The
     * generation pipeline expands all intents per topic anyway; this
     * label is the topic rail's display/prioritization hint.
     */
    public function inferIntent(string $seed, Brand $brand): string
    {
        $lower = mb_strtolower($seed);

        if (str_contains($lower, ' vs ') || str_contains($lower, 'versus')
            || str_contains($lower, 'compar') || str_contains($lower, '比较')
            || str_contains($lower, '对比')) {
            return 'comparison';
        }

        if (str_contains($lower, 'how') || str_contains($lower, 'use')
            || str_contains($lower, 'setup') || str_contains($lower, 'set up')
            || str_contains($lower, 'install') || str_contains($lower, '如何')
            || str_contains($lower, '怎么') || str_contains($lower, '使用')) {
            return 'use-case';
        }

        foreach (array_merge([$brand->name], $brand->aliases ?? []) as $term) {
            $term = trim((string) $term);
            if ($term !== '' && mb_stripos($seed, $term) !== false) {
                return 'branded';
            }
        }

        return 'discovery';
    }
}
