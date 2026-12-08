<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\Competitor;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Loads the exported Python demo fixture for the P3 parity gate.
 * GEOVis has no other demo seeder — this is the only fixture loader.
 *
 * Source: `database/seeders/data/analysis/ai-visibility-analysis.json`
 * (exported from `code/data/geoflow.db` by `code/export_fixture.py`; 12
 * prompts, 72 runs, 72 answers, 381 citations, 154 mentions; brand
 * "Lumina Air" + 4 competitors; `account_cohort = "demo"`). The seeder
 * loads the export — it never re-implements the demo RNG.
 *
 * Identity mapping: the prototype's TEXT ids (`demo-p01`,
 * `demo-gpt-p01-r1`) are NOT valid Postgres `uuid` values, so they are
 * mapped to deterministic UUIDv5 values (`fixtureUuid()`) before being
 * stored in `uuid` columns. Same input, same UUID, on every driver — the
 * parity test translates the reference ids through the same function, so
 * identity fields still compare exactly. Citation ids (which fit the
 * `citation_key` string column) are stored verbatim.
 *
 * Position mapping (plan §3): the fixture's citation positions are
 * 1-based for GPT and 0-based for Doubao; the Laravel canonical
 * `position` is 0-based with legacy 1-based `rank` alongside. GPT rows:
 * `position = fixture - 1`, `rank = fixture`. Doubao rows:
 * `position = fixture`, `rank = fixture + 1`. (No metric reads citation
 * position, so the parity gate is unaffected — but the mapping must be
 * right for later phases.)
 *
 * Answers are folded into runs (`answer_text`); fanout lives in the
 * run's `analysis_json['fanout']`, carried over from the fixture
 * answer's `raw_capture_json` (implementation plan §6 Phase 1 decision).
 * The `fixture: true` marker is carried over too.
 *
 * Dates: fixture timestamps are Asia/Shanghai wall clock; they are
 * stored verbatim (offset stripped, no timezone conversion) so the
 * per-day base's `DATE(created_at)` grouping matches the fixture's
 * calendar days. The fixture already spans 3 days (Nov 10–12, 2026),
 * 2 days per assistant — no artificial spread is applied.
 *
 * Doubao provider type: the fixture's Doubao rows are web-panel probes,
 * but no panel provider constant exists until Phase 7, so they are
 * stored with the literal `doubao_panel` (kept distinct from the API
 * provider types on purpose). GPT rows use `gpt_responses`. `assistant`
 * is set explicitly either way.
 *
 * Insertion order is the fixture JSON's order (the Python DB's rowid
 * order) and must stay that way: the engine's fanout tie-breaking and
 * lost-answer ordering depend on it.
 *
 * Re-runnable: previous fixture rows (runs with a `fixture_analysis_*`
 * provider key, plus the fixture's prompt uuids) are wiped first, in a
 * transaction. Brand/competitor rows are left in place.
 */
class AnalysisFixtureSeeder extends Seeder
{
    /**
     * UUIDv5 namespace for the prototype-TEXT-id -> uuid mapping.
     * Arbitrary but fixed: changing it would change every fixture uuid.
     */
    public const FIXTURE_NAMESPACE = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    public const FIXTURE_PATH = 'seeders/data/analysis/ai-visibility-analysis.json';

    /**
     * Deterministic UUIDv5 for a prototype TEXT id (prompt/run id).
     */
    public static function fixtureUuid(string $pythonId): string
    {
        return Uuid::uuid5(self::FIXTURE_NAMESPACE, $pythonId)->toString();
    }

    public function run(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(database_path(self::FIXTURE_PATH)),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        DB::transaction(function () use ($fixture): void {
            $this->wipePreviousFixture($fixture);

            $brand = Brand::query()->firstOrCreate(
                ['name' => $fixture['meta']['brand']],
                ['language' => 'en', 'enabled' => true],
            );

            $competitorIds = [];
            foreach ($fixture['meta']['competitors'] as $name) {
                // competitors.brand_id is NOT NULL: fixture competitors
                // attach to the fixture brand. Domains come from the
                // fixture's `competitor_domains` map (P6: the 4th gap
                // needs them); updateOrCreate so a re-seed refreshes
                // them instead of leaving stale domain-less rows.
                $competitor = Competitor::query()->updateOrCreate(
                    ['name' => $name, 'brand_id' => (int) $brand->id],
                    [
                        'is_active' => true,
                        'source' => 'fixture',
                        'domains' => $fixture['meta']['competitor_domains'][$name] ?? [],
                    ],
                );
                $competitorIds[mb_strtolower($name)] = (int) $competitor->id;
            }

            $promptIds = $this->seedPrompts($fixture['prompts'], (int) $brand->id);
            $runIds = $this->seedRuns($fixture, $promptIds);
            $this->seedSources($fixture, $runIds);
            $this->seedMentions($fixture, $runIds, $competitorIds);

            $this->command?->info(sprintf(
                'AI visibility analysis fixture seeded: %d prompts, %d runs, %d sources, %d mentions.',
                count($promptIds),
                count($runIds),
                count($fixture['citations']),
                count($fixture['mentions']),
            ));
        });
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function wipePreviousFixture(array $fixture): void
    {
        $runIds = ProbeRun::query()
            ->where('provider_key', 'like', 'fixture_analysis_%')
            ->pluck('id')
            ->all();

        // Explicit deletes first (belt and braces next to the FK cascades,
        // which depend on the driver enforcing foreign keys).
        Mention::query()->whereIn('probe_run_id', $runIds)->delete();
        Citation::query()->whereIn('probe_run_id', $runIds)->delete();
        ProbeRun::query()->whereIn('id', $runIds)->delete();

        $promptUuids = array_map(
            fn (array $prompt): string => self::fixtureUuid((string) $prompt['id']),
            $fixture['prompts'],
        );
        Prompt::query()->whereIn('uuid', $promptUuids)->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $prompts
     * @return array<string, int> prototype prompt id -> Laravel prompt id
     */
    private function seedPrompts(array $prompts, int $brandId): array
    {
        $promptIds = [];
        foreach ($prompts as $prompt) {
            $entities = $prompt['entities'] !== null
                ? json_decode((string) $prompt['entities'], true, 512, JSON_THROW_ON_ERROR)
                : null;

            $row = Prompt::query()->create([
                'uuid' => self::fixtureUuid((string) $prompt['id']),
                'canonical_text' => $prompt['canonical_text'],
                'intent_class' => $prompt['intent_class'],
                'entities' => $entities,
                'bank_version' => $prompt['bank_version'],
                'tier' => $prompt['tier'],
                'language' => $prompt['language'],
                'brand_id' => $brandId,
            ]);
            // created_at/updated_at are not mass-assignable, so they are
            // set with a direct update (which also skips the timestamp
            // touch that a save() would apply).
            $this->setTimestamps('prompts', (int) $row->id, $this->wallClock($prompt['created_at']));
            $promptIds[(string) $prompt['id']] = (int) $row->id;
        }

        return $promptIds;
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, int>  $promptIds
     * @return array<string, int> prototype run id -> Laravel run id
     */
    private function seedRuns(array $fixture, array $promptIds): array
    {
        $answersByRun = [];
        foreach ($fixture['answers'] as $answer) {
            $answersByRun[(string) $answer['probe_run_id']] = $answer;
        }

        $runIds = [];
        foreach ($fixture['runs'] as $run) {
            $answer = $answersByRun[(string) $run['id']] ?? null;
            $promptText = $this->promptText($fixture, (string) $run['prompt_id']);

            // Fanout + the fixture marker ride in analysis_json; the
            // answer text folds into the run.
            $analysisJson = null;
            if ($answer !== null && $answer['raw_capture_json'] !== null) {
                $analysisJson = json_decode((string) $answer['raw_capture_json'], true, 512, JSON_THROW_ON_ERROR);
            }

            $row = ProbeRun::query()->create([
                'uuid' => self::fixtureUuid((string) $run['id']),
                'keyword' => mb_substr($promptText, 0, 255),
                'provider_type' => $run['assistant'] === 'gpt'
                    ? ProbeRun::PROVIDER_GPT_RESPONSES
                    : 'doubao_panel',
                'provider_key' => 'fixture_analysis_'.$run['assistant'],
                'model_id' => $run['model'],
                'assistant' => $run['assistant'],
                'prompt_id' => $promptIds[(string) $run['prompt_id']] ?? null,
                'account_cohort' => $run['account_cohort'],
                'device_profile' => $run['device_profile'],
                'parser_version' => $answer['parser_version'] ?? null,
                'completion_state' => $answer['completion_state'] ?? null,
                'status' => $run['status'],
                'answer_text' => $answer['full_text'] ?? null,
                'analysis_json' => $analysisJson,
                'error_message' => $run['error'],
                'started_at' => $this->wallClock($run['started_at']),
                'completed_at' => $this->wallClock($run['completed_at']),
            ]);
            // created_at is the per-day base's grouping key; set it from
            // the fixture's completion time via a direct update (timestamps
            // are not mass-assignable — see seedPrompts).
            $this->setTimestamps('probe_runs', (int) $row->id, $this->wallClock($run['completed_at']));
            $runIds[(string) $run['id']] = (int) $row->id;
        }

        return $runIds;
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, int>  $runIds
     */
    private function seedSources(array $fixture, array $runIds): void
    {
        $answerRun = [];
        $runAssistant = [];
        foreach ($fixture['answers'] as $answer) {
            $answerRun[(string) $answer['id']] = (string) $answer['probe_run_id'];
        }
        foreach ($fixture['runs'] as $run) {
            $runAssistant[(string) $run['id']] = (string) $run['assistant'];
        }

        foreach ($fixture['citations'] as $citation) {
            $runPythonId = $answerRun[(string) $citation['answer_id']] ?? null;
            if ($runPythonId === null || ! isset($runIds[$runPythonId])) {
                continue;
            }

            // Position normalization (see class docblock): GPT fixture
            // positions are 1-based, Doubao's are 0-based; canonical
            // `position` is 0-based, legacy `rank` 1-based.
            $fixturePosition = (int) $citation['position'];
            if ($runAssistant[$runPythonId] === 'gpt') {
                $position = $fixturePosition - 1;
                $rank = $fixturePosition;
            } else {
                $position = $fixturePosition;
                $rank = $fixturePosition + 1;
            }

            Citation::query()->create([
                'probe_run_id' => $runIds[$runPythonId],
                'source_type' => 'web',
                'citation_key' => (string) $citation['id'],
                'title' => $citation['title'],
                'url' => $citation['url'],
                'domain' => $citation['domain'],
                'snippet' => $citation['snippet'],
                'platform_id' => $citation['platform_id'],
                'media_type' => $citation['media_type'],
                'source_class' => $citation['source_class'],
                'source_platform' => $citation['source_platform'],
                'confidence' => $citation['confidence'],
                'failure_reason' => $citation['failure_reason'],
                'position' => $position,
                'rank' => $rank,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, int>  $runIds
     * @param  array<string, int>  $competitorIds  lowercase name -> id
     */
    private function seedMentions(array $fixture, array $runIds, array $competitorIds): void
    {
        $answerRun = [];
        foreach ($fixture['answers'] as $answer) {
            $answerRun[(string) $answer['id']] = (string) $answer['probe_run_id'];
        }

        foreach ($fixture['mentions'] as $mention) {
            $runPythonId = $answerRun[(string) $mention['answer_id']] ?? null;
            if ($runPythonId === null || ! isset($runIds[$runPythonId])) {
                continue;
            }

            Mention::query()->create([
                'probe_run_id' => $runIds[$runPythonId],
                'entity' => $mention['entity'],
                'entity_type' => $mention['entity_type'],
                'position' => $mention['position'],
                'linked' => (bool) $mention['linked'],
                'sentiment' => $mention['sentiment'],
                'claim_text' => $mention['claim_text'],
                'competitor_id' => $mention['entity_type'] === 'competitor'
                    ? ($competitorIds[mb_strtolower((string) $mention['entity'])] ?? null)
                    : null,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function promptText(array $fixture, string $promptId): string
    {
        foreach ($fixture['prompts'] as $prompt) {
            if ((string) $prompt['id'] === $promptId) {
                return (string) $prompt['canonical_text'];
            }
        }

        return '';
    }

    /**
     * Set a row's timestamps directly. Eloquent drops `created_at` /
     * `updated_at` from mass assignment (they are not in `$fillable`)
     * and a `save()` would re-touch `updated_at`, so the query builder
     * is the only reliable route.
     */
    private function setTimestamps(string $table, int $id, ?string $timestamp): void
    {
        if ($timestamp === null) {
            return;
        }

        DB::table($table)->where('id', $id)->update([
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }

    /**
     * Fixture ISO timestamp -> `Y-m-d H:i:s` wall clock, offset stripped
     * with NO timezone conversion: the fixture's calendar days are
     * Asia/Shanghai wall-clock days, and the per-day base groups on the
     * stored value.
     */
    private function wallClock(?string $iso): ?string
    {
        if ($iso === null || $iso === '') {
            return null;
        }

        return str_replace('T', ' ', substr($iso, 0, 19));
    }
}
