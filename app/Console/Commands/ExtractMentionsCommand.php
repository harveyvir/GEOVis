<?php

namespace App\Console\Commands;

use App\Models\ProbeRun;
use App\Services\GeoVis\Analysis\MentionExtractor;
use Illuminate\Console\Command;

class ExtractMentionsCommand extends Command
{
    protected $signature = 'geovis:extract-mentions
                            {--run-id= : Only extract mentions for this run id}
                            {--assistant= : Only extract mentions for runs of this assistant (gpt, doubao, deepseek)}
                            {--limit= : Maximum number of runs to process}';

    protected $description = 'Extract brand and competitor mentions from completed probe runs (re-runnable)';

    public function handle(MentionExtractor $extractor): int
    {
        $query = ProbeRun::query()
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->with('prompt.brand')
            ->orderBy('id');

        if ($this->option('run-id') !== null) {
            $query->whereKey((int) $this->option('run-id'));
        }

        if ($this->option('assistant') !== null) {
            $query->where('assistant', (string) $this->option('assistant'));
        }

        $limited = $this->option('limit') !== null;
        if ($limited) {
            $query->limit(max(1, (int) $this->option('limit')));
        }

        // lazyById ignores limit(), so the bounded case reads eagerly.
        $runs = $limited ? $query->get() : $query->lazyById(200);

        $runCount = 0;
        $mentionCount = 0;
        foreach ($runs as $run) {
            $mentionCount += $extractor->extractForRun($run);
            $runCount++;
        }

        $this->info(sprintf('Mention extraction complete: runs=%d, mentions=%d', $runCount, $mentionCount));

        return self::SUCCESS;
    }
}
