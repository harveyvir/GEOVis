<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\GeoVis\BrandUnderstanding\BrandUnderstandingService;
use App\Services\GeoVis\BrandUnderstanding\FixtureWebsiteLoader;
use App\Services\GeoVis\BrandUnderstanding\TopicService;
use App\Services\GeoVis\BrandUnderstanding\WebsiteFetcher;
use App\Services\GeoVis\BrandUnderstanding\WebsiteFetchException;
use App\Services\GeoVis\PromptBank\PromptBankService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Brand-first onboarding (P4 — the no-UI gate surface; P5 owns the web
 * UI over the same services):
 *
 *   brand + website → fetch + understand → topics → generate bank
 *
 * With --auto-approve the generated bank activates immediately; without
 * it the bank is written to a review JSON file and the operator reviews
 * / edits it, then runs `geovis:bank import` to activate the reviewed
 * version. The review file also carries the extracted brand terms —
 * editing them there updates the brand on import (GEOly's "matching
 * brand terms" step).
 *
 * --fixture=<name> reads committed HTML from tests/Fixtures/website/
 * instead of the network (E2E gate + offline onboarding demos).
 */
class OnboardCommand extends Command
{
    protected $signature = 'geovis:onboard
                            {--name= : Brand name (required)}
                            {--website= : Brand website URL (required)}
                            {--keywords= : Comma-separated seed keywords (extra topics)}
                            {--language= : Brand language, e.g. en or zh-CN}
                            {--languages= : Comma-separated bank languages (default: en,zh-CN)}
                            {--auto-approve : Activate the generated bank immediately (skip the review file)}
                            {--fixture= : Fixture website name under tests/Fixtures/website/ (no network)}';

    protected $description = 'Onboard a brand: fetch + understand its website, derive topics, generate the prompt bank';

    public function handle(
        WebsiteFetcher $fetcher,
        FixtureWebsiteLoader $fixtureLoader,
        BrandUnderstandingService $understanding,
        TopicService $topics,
        PromptBankService $bank,
    ): int {
        $name = trim((string) $this->option('name'));
        $website = trim((string) $this->option('website'));
        if ($name === '' || $website === '') {
            $this->error('--name and --website are both required.');

            return self::FAILURE;
        }

        if (Brand::query()->where('name', $name)->exists()) {
            $this->error(sprintf('A brand named "%s" already exists.', $name));

            return self::FAILURE;
        }

        $brand = Brand::query()->create([
            'name' => $name,
            'website_url' => $website,
            'language' => trim((string) ($this->option('language') ?: 'en')),
        ]);

        // 1. Fetch (+ understand). A failed fetch rolls the brand back:
        // a brand with no understanding is not onboardable.
        try {
            $fixture = $this->fixtureName();
            $fetched = $fixture !== null
                ? $fixtureLoader->load(base_path('tests/Fixtures/website/'.$fixture), $website)
                : $fetcher->fetch($website);
        } catch (WebsiteFetchException $e) {
            $brand->delete();
            $this->error(sprintf('Website fetch failed: %s', $e->getMessage()));

            return self::FAILURE;
        } catch (\InvalidArgumentException $e) {
            $brand->delete();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $result = $understanding->understand($brand, $fetched);
        $this->info(sprintf(
            'Understood %s: %d pages, %d terms, %d topic seeds, domains: %s',
            $name,
            count($fetched->pages),
            count($result->terms),
            count($result->topicSeeds),
            implode(', ', $result->domains) ?: '(none)',
        ));
        $this->line(sprintf('  Terms: %s', implode(', ', $result->termStrings()) ?: '(none)'));

        // 2. Topics from seeds + seed keywords.
        $keywords = array_values(array_filter(array_map(
            static fn (string $keyword): string => trim($keyword),
            explode(',', (string) ($this->option('keywords') ?? '')),
        )));
        $derived = $topics->deriveFromUnderstanding($brand, $result, $keywords);
        $this->info(sprintf('Topics (%d): %s', $derived->count(), $derived->pluck('name')->implode(', ')));

        // 3. Generate the bank (new version, not yet active).
        $languages = $this->option('languages') !== null
            ? array_values(array_filter(array_map(
                static fn (string $language): string => trim($language),
                explode(',', (string) $this->option('languages')),
            )))
            : null;
        $generated = $bank->generateBank($brand->fresh(), $languages);
        $this->info(sprintf(
            'Bank %s: %d prompts (%d core / %d full), %d branded / %d unbranded, %d duplicates dropped',
            $generated['version'],
            $generated['total'],
            $generated['core'],
            $generated['full'],
            $generated['branded'],
            $generated['unbranded'],
            $generated['duplicates_dropped'],
        ));
        $this->line(sprintf(
            '  Intents: %s',
            collect($generated['intents'])->map(fn (int $count, string $intent): string => "{$intent}={$count}")->implode(', '),
        ));

        // 4. Activate now, or hand the bank over for review.
        if ((bool) $this->option('auto-approve')) {
            $bank->activate($brand->fresh(), $generated['version']);
            $this->info(sprintf('Bank %s activated for "%s".', $generated['version'], $name));

            return self::SUCCESS;
        }

        $reviewFile = $this->writeReviewFile($brand->fresh(), $bank, $generated['version']);
        $this->info(sprintf('Review file: %s', $reviewFile));
        $this->line('Edit the prompts and brand_terms, then activate with:');
        $this->line(sprintf('  php artisan geovis:bank import --brand=%d --file=%s', $brand->id, $reviewFile));

        return self::SUCCESS;
    }

    /**
     * --fixture=novahome → 'novahome'; a bare --fixture → 'novahome';
     * absent → null (live fetch).
     */
    private function fixtureName(): ?string
    {
        $value = $this->option('fixture');
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
        if ($this->input->hasParameterOption('--fixture')) {
            return 'novahome';
        }

        return null;
    }

    private function writeReviewFile(Brand $brand, PromptBankService $bank, string $version): string
    {
        $directory = storage_path('app/geovis/review');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $path = $directory.'/'.Str::slug($brand->name).'-'.$version.'.json';
        file_put_contents(
            $path,
            json_encode($bank->exportBank($brand, $version), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );

        return $path;
    }
}
