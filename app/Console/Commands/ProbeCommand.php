<?php

namespace App\Console\Commands;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Repeat sampling for API assistants (GEOVis probing).
 *
 * Probes the prompt bank — one prompt, one bank version, or (by default)
 * the latest bank version — via GPT, DeepSeek, and/or Doubao (Ark API),
 * dispatching one `ProbeRepeatJob` per (prompt × assistant × repeat).
 * Each repeat is a separate run row; the metrics engine's all-runs base
 * counts runs, so repeats are never deduplicated.
 *
 * With `--sync` the probes run in-process instead of being queued (for
 * verification and small manual runs). In fixture mode (no API key) the
 * command works end-to-end with no keys and no network, producing real
 * runs + sources + mentions the metrics engine can read; fixture runs
 * are marked `fixture: true` in `raw_response_json`.
 *
 * Doubao web-panel probing is Phase 7: `--assistant=doubao` probes via
 * the Ark API (`doubao_ark_responses`), honestly labeled as Ark, not
 * doubao.com.
 */
class ProbeCommand extends Command
{
    protected $signature = 'geovis:probe
                            {--assistant= : Assistant to probe: gpt, deepseek, doubao, or all (default: all)}
                            {--prompt-id= : Probe a single prompt-bank row by id}
                            {--bank-version= : Probe all prompts of this bank version (default: latest bank version)}
                            {--tier= : Only probe prompts of this tier (e.g. core)}
                            {--repeats=3 : Repeats per prompt per assistant (1-10)}
                            {--sync : Run probes synchronously instead of dispatching jobs}
                            {--account-cohort= : Account cohort label recorded on runs}';

    protected $description = 'Probe the GEOVis prompt bank via API assistants (GPT, Doubao, DeepSeek) with repeat sampling';

    public function handle(): int
    {
        $assistants = $this->resolveAssistants();
        if ($assistants === null) {
            return self::FAILURE;
        }

        $prompts = $this->resolvePrompts();
        if ($prompts === null) {
            return self::FAILURE;
        }
        if ($prompts->isEmpty()) {
            $this->error('No prompts found in the GEOVis prompt bank for the given selection.');

            return self::FAILURE;
        }

        $repeats = max(1, min(10, (int) $this->option('repeats')));
        $sync = (bool) $this->option('sync');
        $accountCohort = $this->option('account-cohort') !== null
            ? (string) $this->option('account-cohort')
            : null;

        $dispatched = 0;
        foreach ($prompts as $prompt) {
            foreach ($assistants as $assistant => $providerType) {
                for ($repeat = 1; $repeat <= $repeats; $repeat++) {
                    if ($sync) {
                        ProbeRepeatJob::dispatchSync(
                            (int) $prompt->id, $providerType, $repeat, $accountCohort,
                        );
                    } else {
                        ProbeRepeatJob::dispatch(
                            (int) $prompt->id, $providerType, $repeat, $accountCohort,
                        );
                    }
                    $dispatched++;
                }
            }
        }

        $this->info(sprintf(
            'GEOVis probing %s: prompts=%d, assistants=%s, repeats=%d, %s=%d',
            $sync ? 'complete' : 'dispatched',
            $prompts->count(),
            implode(',', array_keys($assistants)),
            $repeats,
            $sync ? 'runs' : 'jobs',
            $dispatched,
        ));

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>|null assistant name => provider type
     */
    private function resolveAssistants(): ?array
    {
        $requested = strtolower(trim((string) ($this->option('assistant') ?? 'all')));
        if ($requested === '' || $requested === 'all') {
            $assistants = [];
            foreach (ProbeRun::ASSISTANTS as $assistant) {
                $providerType = ProbeRun::providerForAssistant($assistant);
                if ($providerType !== null) {
                    $assistants[$assistant] = $providerType;
                }
            }

            return $assistants;
        }

        $providerType = ProbeRun::providerForAssistant($requested);
        if ($providerType === null) {
            $this->error(sprintf(
                'Unknown assistant "%s". Expected gpt, deepseek, doubao, or all.',
                $requested,
            ));

            return null;
        }

        return [$requested => $providerType];
    }

    /**
     * @return Collection<int, Prompt>|null
     */
    private function resolvePrompts(): ?Collection
    {
        $query = Prompt::query()->orderBy('id');

        if ($this->option('prompt-id') !== null) {
            $prompt = Prompt::query()->find((int) $this->option('prompt-id'));
            if (! $prompt instanceof Prompt) {
                $this->error(sprintf('Prompt-bank row not found: id %s.', $this->option('prompt-id')));

                return null;
            }

            return collect([$prompt]);
        }

        $bankVersion = $this->option('bank-version') !== null
            ? (string) $this->option('bank-version')
            : $this->latestBankVersion();
        if ($bankVersion === null) {
            $this->error('No prompts found in the GEOVis prompt bank.');

            return null;
        }

        $query->where('bank_version', $bankVersion);

        if ($this->option('tier') !== null) {
            $query->where('tier', (string) $this->option('tier'));
        }

        return $query->get();
    }

    /**
     * The default bank version: the most recently activated version
     * wins (P4 activation semantics — a generated-but-unreviewed
     * version must never be probed by default). With no activated
     * version anywhere (e.g. fixture-seeded banks), fall back to the
     * latest created version, as before.
     */
    private function latestBankVersion(): ?string
    {
        $active = Brand::query()
            ->whereNotNull('active_bank_version')
            ->where('active_bank_version', '!=', '')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->value('active_bank_version');
        if (is_string($active) && $active !== '') {
            return $active;
        }

        $version = Prompt::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('bank_version');

        return is_string($version) && $version !== '' ? $version : null;
    }
}
