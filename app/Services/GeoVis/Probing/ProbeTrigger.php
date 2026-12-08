<?php

namespace App\Services\GeoVis\Probing;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The shared probe trigger (P5): dispatches `ProbeRepeatJob` for a
 * brand's prompts via one assistant's API provider. Used by both the
 * REST API (`POST /api/v1/brands/{brand}/probe`) and the dashboard's
 * probe form, so the two callers can never drift apart.
 *
 * Prompt selection (first hit wins):
 * 1. Explicit `prompt_ids` (prompt uuids, max 50) — every id must exist
 *    and belong to the brand, otherwise the whole trigger is refused
 *    (no partial dispatch).
 * 2. Otherwise the active bank's `tier` (`core` by default, `full` on
 *    request) — the active version, falling back to the latest version
 *    when nothing is activated (the same fallback `geovis:probe` uses).
 *
 * Unlike GEOFlow's `collect` (which refuses Doubao — its Ark client was
 * never wired into the repeat job), GEOVis wires Ark in, so all three
 * assistants are triggerable here.
 *
 * The jobs run on the queue, so this returns the dispatch count, not
 * results. Validation failures throw `InvalidArgumentException` with a
 * display-safe message; callers translate it to a 400 / a form error.
 */
final class ProbeTrigger
{
    public const MAX_PROMPT_IDS = 50;

    /**
     * @param  array{prompt_ids?: list<string>, tier?: string|null, repeats?: int, bank_version?: string|null}  $options
     * @return array{dispatched: int, assistant: string, provider_type: string, prompts: list<string>, repeats: int, tier: string|null, bank_version: string|null}
     */
    public function trigger(Brand $brand, string $assistant, array $options = []): array
    {
        $assistant = strtolower(trim($assistant));
        if (! in_array($assistant, ProbeRun::ASSISTANTS, true)) {
            throw new InvalidArgumentException(
                "Invalid assistant '{$assistant}'; expected one of gpt, doubao, deepseek.",
            );
        }

        $providerType = ProbeRun::providerForAssistant($assistant);
        if ($providerType === null) {
            // Unreachable while ASSISTANTS and providerForAssistant agree,
            // but fail loudly rather than dispatching into the void.
            throw new InvalidArgumentException(
                "Assistant '{$assistant}' has no API probe provider in v0.1.",
            );
        }

        $repeats = max(1, min(10, (int) ($options['repeats'] ?? config('geovis.probing.repeats', 3))));

        $promptUuids = $options['prompt_ids'] ?? null;
        if ($promptUuids !== null) {
            [$prompts, $tier, $version] = $this->resolveExplicitPrompts($brand, $promptUuids);
        } else {
            [$prompts, $tier, $version] = $this->resolveBankPrompts($brand, $options['tier'] ?? null, $options['bank_version'] ?? null);
        }

        $dispatched = 0;
        foreach ($prompts as $prompt) {
            for ($repeat = 1; $repeat <= $repeats; $repeat++) {
                ProbeRepeatJob::dispatch((int) $prompt->id, $providerType, $repeat);
                $dispatched++;
            }
        }

        return [
            'dispatched' => $dispatched,
            'assistant' => $assistant,
            'provider_type' => $providerType,
            'prompts' => $prompts->pluck('uuid')->all(),
            'repeats' => $repeats,
            'tier' => $tier,
            'bank_version' => $version,
        ];
    }

    /**
     * @return array{0: Collection<int, Prompt>, 1: string|null, 2: string|null}
     */
    private function resolveExplicitPrompts(Brand $brand, mixed $promptUuids): array
    {
        if (! is_array($promptUuids) || $promptUuids === [] || count($promptUuids) > self::MAX_PROMPT_IDS) {
            throw new InvalidArgumentException(
                "Missing or invalid 'prompt_ids': expected a non-empty array of prompt uuids (max ".self::MAX_PROMPT_IDS.').',
            );
        }

        $uuids = array_map(static fn ($id): string => trim((string) $id), $promptUuids);
        // Only well-formed UUIDs reach the query — Postgres rejects
        // malformed values in a `uuid IN (...)` comparison outright.
        $queryable = array_values(array_filter($uuids, static fn (string $uuid): bool => Str::isUuid($uuid)));
        $prompts = $queryable === []
            ? collect()
            : $brand->prompts()->whereIn('uuid', $queryable)->orderBy('id')->get();
        $found = $prompts->pluck('uuid')->all();
        $missing = array_values(array_diff($uuids, $found));
        if ($missing !== []) {
            throw new InvalidArgumentException('Unknown prompt ids: '.implode(', ', $missing));
        }

        return [$prompts, null, null];
    }

    /**
     * @return array{0: Collection<int, Prompt>, 1: string, 2: string}
     */
    private function resolveBankPrompts(Brand $brand, mixed $tier, ?string $bankVersion = null): array
    {
        $tier = $tier !== null ? strtolower(trim((string) $tier)) : 'core';
        if (! in_array($tier, ['core', 'full'], true)) {
            throw new InvalidArgumentException("Invalid tier '{$tier}'; expected 'core' or 'full'.");
        }

        // Active version first; otherwise the latest version, compared
        // numerically (v10 > v2 — a plain string sort gets this wrong).
        $version = $bankVersion ?? $brand->active_bank_version;
        if (! is_string($version) || trim($version) === '') {
            $versions = $brand->prompts()->distinct()->pluck('bank_version')->all();
            usort($versions, static fn (string $a, string $b): int => self::versionNumber($b) <=> self::versionNumber($a));
            $version = $versions[0] ?? null;
        }
        if (! is_string($version) || trim($version) === '') {
            throw new InvalidArgumentException(
                sprintf('Brand "%s" has no prompt bank to probe — onboard it first.', $brand->name),
            );
        }

        $prompts = $brand->prompts()
            ->where('bank_version', $version)
            ->when($tier === 'core', fn ($query) => $query->where('tier', 'core'))
            ->orderBy('id')
            ->get();
        if ($prompts->isEmpty()) {
            throw new InvalidArgumentException(
                sprintf('Bank version %s has no %s-tier prompts for brand "%s".', $version, $tier, $brand->name),
            );
        }

        return [$prompts, $tier, $version];
    }

    /**
     * The numeric part of a bank version (`v3` → 3); unparseable
     * versions sort as 0. Mirrors `PromptBankService::versionNumber`.
     */
    private static function versionNumber(string $version): int
    {
        return preg_match('/^v(\d+)$/', trim($version), $matches) === 1 ? (int) $matches[1] : 0;
    }
}
