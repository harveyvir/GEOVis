<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Services\GeoVis\BrandUnderstanding\BrandUnderstandingService;
use App\Services\GeoVis\BrandUnderstanding\TopicService;
use App\Services\GeoVis\BrandUnderstanding\WebsiteFetcher;
use App\Services\GeoVis\BrandUnderstanding\WebsiteFetchException;
use App\Services\GeoVis\Onboarding\BrandDeletionService;
use App\Services\GeoVis\Onboarding\BrandSetupService;
use App\Services\GeoVis\PromptBank\PromptBankService;
use App\Services\GeoVis\PromptBank\PromptCanonicalizer;
use App\Services\GeoVis\PromptBank\PromptTemplateSet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The 3-step onboarding wizard (P5 — the product's entry point; without
 * it the dashboard has no brand). Server-rendered Blade, no SPA
 * framework. The wizard calls the P4 services directly — the API stays
 * read-focused in v0.1.
 *
 * 1. Brand + website form → fetch + understand → topics derived.
 * 2. Terms/topics review (GEOly's "matching brand terms" step) →
 *    generate the bank.
 * 3. Bank review (the `exportBank` JSON shape, as a table) → activate.
 *
 * Step guards: step 2 requires an understanding (a brand whose fetch
 * never ran goes back to step 1); step 3 requires a generated bank
 * version (otherwise back to step 2). A failed fetch deletes the
 * half-created brand, mirroring `geovis:onboard`.
 *
 * A setup abandoned mid-wizard leaves a brand with no active bank
 * version. Step 1 lists those incomplete setups with a Continue
 * entry (BrandSetupService decides the resume target) and a Delete
 * for abandoned ones; a brand interrupted during the step-1 fetch
 * can retry the fetch in place instead of starting over.
 */
class OnboardingController extends Controller
{
    public function __construct(
        private readonly WebsiteFetcher $fetcher,
        private readonly BrandUnderstandingService $understanding,
        private readonly TopicService $topics,
        private readonly PromptBankService $bank,
        private readonly BrandSetupService $setup,
    ) {}

    public function create(): View
    {
        $incomplete = $this->setup->incompleteBrands()
            ->map(fn (Brand $brand): array => [
                'brand' => $brand,
                'state' => $this->setup->state($brand),
            ])
            ->all();

        return view('onboarding.step1', ['incompleteSetups' => $incomplete]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:brands,name'],
            'website' => ['required', 'string', 'url', 'max:2048'],
            'keywords' => ['nullable', 'string', 'max:2000'],
            'language' => ['nullable', 'string', 'max:20'],
        ]);

        $brand = Brand::query()->create([
            'name' => trim($validated['name']),
            'website_url' => trim($validated['website']),
            'language' => trim($validated['language'] ?? 'en'),
        ]);

        try {
            $fetched = $this->fetcher->fetch($brand->website_url);
            $result = $this->understanding->understand($brand, $fetched);
        } catch (WebsiteFetchException|InvalidArgumentException $e) {
            // A brand with no understanding is not onboardable.
            $brand->delete();

            return redirect()->back()
                ->withInput()
                ->withErrors(['website' => __('Website fetch failed: :message', ['message' => $e->getMessage()])]);
        }

        $keywords = array_values(array_filter(array_map(
            static fn (string $keyword): string => trim($keyword),
            explode(',', (string) ($validated['keywords'] ?? '')),
        )));
        $this->topics->deriveFromUnderstanding($brand->fresh(), $result, $keywords);

        return redirect()->route('onboarding.topics', ['brand' => $brand->id]);
    }

    public function editTopics(Brand $brand): View|RedirectResponse
    {
        if ($brand->brand_understanding_json === null) {
            return redirect()->route('onboarding.create')
                ->withErrors(['website' => __('Brand ":brand" has no website understanding yet — start onboarding from step 1.', ['brand' => $brand->name])]);
        }

        return view('onboarding.step2', [
            'brand' => $brand,
            'terms' => $brand->aliases ?? [],
            'topics' => $brand->topics()->orderBy('id')->get(),
            'intents' => TopicService::INTENTS,
        ]);
    }

    public function updateTopics(Brand $brand, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'terms' => ['nullable', 'string'],
            'topics' => ['nullable', 'array'],
            'topics.*.name' => ['nullable', 'string', 'max:255'],
            'topics.*.intent' => ['nullable', 'string', 'in:'.implode(',', TopicService::INTENTS)],
            'topics.*.remove' => ['nullable', 'boolean'],
            'new_topics' => ['nullable', 'array'],
            'new_topics.*.name' => ['nullable', 'string', 'max:255'],
            'new_topics.*.intent' => ['nullable', 'string', 'in:'.implode(',', TopicService::INTENTS)],
        ]);

        // Terms: one per line (GEOly's "matching brand terms" review).
        if ($request->has('terms')) {
            $terms = array_values(array_filter(array_map(
                static fn (string $term): string => trim($term),
                explode("\n", (string) ($validated['terms'] ?? '')),
            )));
            $this->understanding->updateTerms($brand, $terms);
        }

        // Existing topics: rename / re-intent / remove.
        foreach ((array) ($validated['topics'] ?? []) as $topicId => $attributes) {
            $topic = $brand->topics()->find($topicId);
            if ($topic === null) {
                continue;
            }
            if (! empty($attributes['remove'])) {
                $this->topics->deleteTopic($topic);

                continue;
            }
            $updates = [];
            if (isset($attributes['name']) && trim((string) $attributes['name']) !== '') {
                $updates['name'] = trim((string) $attributes['name']);
            }
            if (isset($attributes['intent']) && $attributes['intent'] !== '') {
                $updates['intent'] = $attributes['intent'];
            }
            if ($updates !== []) {
                $this->topics->updateTopic($topic, $updates);
            }
        }

        // New topics.
        foreach ((array) ($validated['new_topics'] ?? []) as $attributes) {
            $name = trim((string) ($attributes['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $this->topics->createTopic($brand, $name, $attributes['intent'] ?? null);
        }

        if ($brand->topics()->count() === 0) {
            return redirect()->back()->withErrors([
                'topics' => __('Keep at least one topic — the prompt bank is generated from topics.'),
            ]);
        }

        try {
            $this->bank->generateBank($brand->fresh());
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['topics' => $e->getMessage()]);
        }

        return redirect()->route('onboarding.bank', ['brand' => $brand->id]);
    }

    public function showBank(Brand $brand): View|RedirectResponse
    {
        $version = $this->bank->latestVersion($brand);
        if ($version === null) {
            return redirect()->route('onboarding.topics', ['brand' => $brand->id])
                ->withErrors(['topics' => __('No prompt bank yet — review the topics and generate one first.')]);
        }

        return view('onboarding.step3', [
            'brand' => $brand,
            'bank' => $this->bank->exportBank($brand, $version),
            'intents' => PromptTemplateSet::INTENTS,
            'languages' => $this->bank->languagesForBrand($brand),
            'maxPrompts' => max(1, (int) config('geovis.prompt_bank.max_prompts', 400)),
        ]);
    }

    public function updateBank(Brand $brand, Request $request): RedirectResponse
    {
        // One JSON field avoids PHP's max_input_vars truncating large banks.
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:100'],
            'prompts_json' => ['required', 'string', 'json', 'max:2097152'],
            'action' => ['required', Rule::in(['save', 'activate'])],
        ]);
        $rows = json_decode($validated['prompts_json'], true);
        if (is_array($rows)) {
            $rows = array_map(static function (mixed $row): mixed {
                if (is_array($row) && is_string($row['text'] ?? null)) {
                    $row['text'] = trim($row['text']);
                }

                return $row;
            }, $rows);
        }
        $topics = $brand->topics()->pluck('name')->all();
        $maxPrompts = max(1, (int) config('geovis.prompt_bank.max_prompts', 400));
        $data = Validator::make(['prompts' => $rows], [
            'prompts' => ['required', 'array', 'list', 'min:1', 'max:'.$maxPrompts],
            'prompts.*' => ['required', 'array:text,topic,intent,tier,language,country'],
            'prompts.*.text' => ['required', 'string', 'max:'.PromptBankService::MAX_PROMPT_CHARS],
            'prompts.*.topic' => ['nullable', 'string', Rule::in($topics)],
            'prompts.*.intent' => ['nullable', 'string', Rule::in(PromptTemplateSet::INTENTS)],
            'prompts.*.tier' => ['required', Rule::in(PromptBankService::TIERS)],
            'prompts.*.language' => ['required', 'string', Rule::in($this->bank->languagesForBrand($brand))],
            'prompts.*.country' => ['nullable', 'string', 'max:100'],
        ])->validate();
        $seen = [];
        foreach ($data['prompts'] as $index => $row) {
            $hash = PromptCanonicalizer::hash($row['text']);
            if (isset($seen[$hash])) {
                throw ValidationException::withMessages([
                    'prompts.'.$index.'.text' => __('Prompt :number duplicates another prompt. Edit or remove it before saving.', ['number' => $index + 1]),
                ]);
            }
            $seen[$hash] = true;
        }

        $version = DB::transaction(function () use ($brand, $validated, $data): string {
            $locked = Brand::query()->lockForUpdate()->findOrFail($brand->id);
            if ($this->bank->latestVersion($locked) !== $validated['version']) {
                throw ValidationException::withMessages([
                    'version' => __('The prompt bank changed in another tab. Reload the latest bank before saving.'),
                ]);
            }

            // Save a reviewed snapshot; previous prompts and their runs remain
            // intact. The bank stays a draft until explicitly activated.
            $result = $this->bank->importRows($locked, $data['prompts'], [
                'activate' => $validated['action'] === 'activate',
                'apply_terms' => false,
            ]);

            return $result['version'];
        });

        if ($validated['action'] === 'activate') {
            return redirect()->route('dashboard', ['brand' => $brand->id])
                ->with('status', __('Prompt bank :version saved and activated.', ['version' => $version]));
        }

        return redirect()->route('onboarding.bank', ['brand' => $brand->id])
            ->with('status', __('Prompt bank :version saved. Review it or activate it when ready.', ['version' => $version]));
    }

    public function activate(Brand $brand, Request $request): RedirectResponse
    {
        $version = $request->input('version') ?? $this->bank->latestVersion($brand);
        if (! is_string($version) || trim($version) === '') {
            return redirect()->route('onboarding.topics', ['brand' => $brand->id])
                ->withErrors(['topics' => __('No prompt bank to activate yet.')]);
        }

        try {
            $this->bank->activate($brand, $version);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['version' => $e->getMessage()]);
        }

        return redirect()->route('dashboard', ['brand' => $brand->id])
            ->with('status', __('Brand ":brand" is live — bank :version activated. Probe it from the dashboard to see the first answers.', ['brand' => $brand->name, 'version' => $version]));
    }

    /**
     * Resume a setup interrupted during the step-1 fetch: re-run
     * fetch + understand + topic derivation for the EXISTING brand
     * (stored website/language), never a duplicate. Seed keywords
     * from the original form are not stored, so none are re-applied.
     * A failed retry keeps the brand — it stays listed and deletable.
     */
    public function retryFetch(Brand $brand): RedirectResponse
    {
        if (! $brand->setupIncomplete()) {
            return redirect()->route('dashboard', ['brand' => $brand->id]);
        }

        if ($brand->brand_understanding_json !== null) {
            return redirect()->route('onboarding.topics', ['brand' => $brand->id]);
        }

        if ($brand->website_url === null || trim($brand->website_url) === '') {
            return redirect()->back()->with('setup_error', __(
                'Brand ":brand" has no website URL stored, so the fetch cannot be retried. Delete the setup and onboard it again.',
                ['brand' => $brand->name],
            ));
        }

        try {
            $fetched = $this->fetcher->fetch($brand->website_url);
            $result = $this->understanding->understand($brand, $fetched);
        } catch (WebsiteFetchException|InvalidArgumentException $e) {
            return redirect()->back()->with('setup_error', __(
                'Website fetch failed for ":brand": :message The incomplete setup was kept — retry again or delete it.',
                ['brand' => $brand->name, 'message' => $e->getMessage()],
            ));
        }

        $this->topics->deriveFromUnderstanding($brand->fresh(), $result);

        return redirect()->route('onboarding.topics', ['brand' => $brand->id]);
    }

    /**
     * Remove an abandoned incomplete setup with everything it created.
     * Activated brands are refused — this is not general brand
     * management. Cleanup is explicit and ordered (runs first, so
     * citations/mentions/detections cascade from them) rather than
     * relying on prompts.brand_id nullOnDelete, which would orphan
     * prompts and runs. Shared platform_posts stay; their citation
     * link nulls out when a cited run is deleted.
     */
    public function destroyIncomplete(Brand $brand, Request $request, BrandDeletionService $deletion): RedirectResponse
    {
        if (! $brand->setupIncomplete()) {
            return redirect()->back()->with('setup_error', __(
                'Brand ":brand" already has an activated bank, so it cannot be deleted here.',
                ['brand' => $brand->name],
            ));
        }

        $name = $brand->name;
        $brandId = $brand->id;

        try {
            $deletion->delete($brand);
        } catch (InvalidArgumentException $exception) {
            return redirect()->back()->with('setup_error', $exception->getMessage());
        }

        return $this->redirectAfterDelete($request, $brandId)
            ->with('status', __('Incomplete setup for ":brand" deleted.', ['brand' => $name]));
    }

    /**
     * Back to where the delete was clicked — except a dashboard URL
     * still selecting the deleted brand, which would 404 in
     * resolveBrand; that falls back to the plain dashboard (first
     * remaining brand, or onboarding when none are left).
     */
    private function redirectAfterDelete(Request $request, int $deletedBrandId): RedirectResponse
    {
        $previous = url()->previous();
        $query = [];
        parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);

        if (isset($query['brand']) && (int) $query['brand'] === $deletedBrandId) {
            unset($query['brand']);
            $path = (string) parse_url($previous, PHP_URL_PATH);

            return redirect()->to($path.($query === [] ? '' : '?'.http_build_query($query)));
        }

        return redirect()->back();
    }
}
