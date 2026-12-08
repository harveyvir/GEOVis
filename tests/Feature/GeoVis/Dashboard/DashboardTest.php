<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Jobs\AgentCollectionJob;
use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\Competitor;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The dashboard: every route returns 200 and renders its key content
 * on fixture data ("Lumina Air", 12 prompts / 72 runs).
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());
    }

    public function test_overview_renders_matrix_cards_and_rail(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('Lumina Air');
        // Component metrics, transparent visibility score, and explicit ranks.
        $response->assertSee('GEOVis visibility (0-100)');
        $response->assertSee('Mean explicit rank');
        $response->assertSee('First-place rate (ranked answers)');
        $response->assertSee('Under development');
        $response->assertSee('Mention rate');
        $response->assertSee('Citation share');
        $response->assertSee('Share of Model');
        $response->assertSee('Citation rate');
        $response->assertSee('First-mention position');
        $response->assertDontSee('AIGVR');
        // Per-assistant side by side, with n stated.
        $response->assertSee('GPT');
        $response->assertSee('Doubao');
        $response->assertSee('DeepSeek');
        $response->assertSee('36 answers');
        // The per-assistant × per-market matrix.
        $response->assertSee('Per-assistant');
        $response->assertSee('All markets');
        // Gap summary + competitor rail + probe form + recent answers.
        $response->assertSee('Lost answers');
        $response->assertSee('Competitors');
        $response->assertSee('AeroPure');
        $response->assertSee('Run now');
        $response->assertSee('href="#run-now"', false);
        $response->assertSee('id="run-now"', false);
        $response->assertSee('View answers and citations');
        $response->assertSee('Doubao · Ark API');
        $response->assertSee('value="doubao_web"', false);
        $response->assertSee('Doubao web');
        $response->assertSee('Recent answers');
        // Export buttons hit the API export endpoint (HTML-escaped &).
        $exportUrl = route('api.v1.brands.export', ['brand' => $this->brand->id, 'assistant' => 'gpt', 'format' => 'csv']);
        $response->assertSee(e($exportUrl), false);
    }

    public function test_overview_matrix_shows_markets(): void
    {
        Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->limit(2)
            ->update(['country' => 'US']);

        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('US');
        $response->assertSee('data-market-filter="US"', false);
    }

    public function test_overview_shows_one_card_per_present_pair(): void
    {
        // Fixture data is all channel='api' and has no deepseek runs:
        // exactly 2 cards (gpt:api, doubao:api), no web card anywhere,
        // and no n=0 deepseek card.
        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $this->assertSame(2, substr_count($response->getContent(), 'data-metric-card='));
        $response->assertDontSee('data-channel="web"');
    }

    public function test_overview_redirects_to_onboarding_without_brands(): void
    {
        // Wipe the fixture brand (and its dependents) — the dashboard
        // has nothing to show, so it sends the user to onboarding.
        $this->brand->competitors()->delete();
        $this->brand->prompts()->delete();
        $this->brand->delete();

        $this->get(route('dashboard'))->assertRedirect(route('onboarding.create'));
    }

    public function test_dashboard_requires_auth(): void
    {
        auth()->logout();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('dashboard.answers', ['brand' => $this->brand->id]))->assertRedirect(route('login'));
    }

    public function test_root_redirects_authed_users_to_dashboard(): void
    {
        $this->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_answers_index_and_filters(): void
    {
        $response = $this->get(route('dashboard.answers', ['brand' => $this->brand->id]));
        $response->assertOk();
        $response->assertSee('72 answers');

        $gpt = $this->get(route('dashboard.answers', ['brand' => $this->brand->id, 'assistant' => 'gpt']));
        $gpt->assertOk();
        $gpt->assertSee('36 answers');

        // The by-prompt filter shows only that prompt's runs (3 GPT + 3
        // Doubao) and names the prompt in the filter note. (The
        // unfiltered list is newest-first, so the earliest prompt's runs
        // are not on page 1.)
        $firstPrompt = Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->firstOrFail();
        $byPrompt = $this->get(route('dashboard.answers', [
            'brand' => $this->brand->id, 'prompt_id' => $firstPrompt->uuid,
        ]));
        $byPrompt->assertOk();
        $byPrompt->assertSee('6 answers');
        $byPrompt->assertSee($firstPrompt->canonical_text);

        $this->get(route('dashboard.answers', ['brand' => $this->brand->id, 'assistant' => 'bogus']))
            ->assertStatus(400);
    }

    public function test_answer_show_renders_full_text_citations_and_mentions(): void
    {
        // A run that mentions the brand, so the first-mention position renders.
        $run = ProbeRun::query()
            ->where('assistant', 'gpt')
            ->whereNotNull('answer_text')
            ->whereHas('mentions', static fn ($q) => $q->where('entity', 'Lumina Air'))
            ->orderBy('id')
            ->firstOrFail();

        $response = $this->get(route('dashboard.answers.show', ['brand' => $this->brand->id, 'run' => $run->uuid]));

        $response->assertOk();
        $response->assertSee($run->prompt->canonical_text);
        $response->assertSee('Full answer text');
        // A slice of the real answer text (the fixture text is long).
        $response->assertSee(mb_substr((string) $run->answer_text, 0, 80), false);
        $response->assertSee('Brands named');
        $response->assertSee('Citations (');
        $response->assertSee('first mentioned at position');

        $this->get(route('dashboard.answers.show', ['brand' => $this->brand->id, 'run' => 'not-a-uuid']))
            ->assertStatus(404);
    }

    public function test_sources_board(): void
    {
        $response = $this->get(route('dashboard.sources', ['brand' => $this->brand->id]));

        $response->assertOk();
        $response->assertSee('Cited-sources board');
        $response->assertSee('rtings.com');
        $response->assertSee('Source mix by class');
        $response->assertSee('Source mix by platform');
        $response->assertSee('Brands funnelled');

        $doubao = $this->get(route('dashboard.sources', ['brand' => $this->brand->id, 'assistant' => 'doubao']));
        $doubao->assertOk();

        $this->get(route('dashboard.sources', ['brand' => $this->brand->id, 'assistant' => 'bogus']))
            ->assertStatus(400);
    }

    public function test_gaps_page_shows_all_four_gaps(): void
    {
        $response = $this->get(route('dashboard.gaps', ['brand' => $this->brand->id]));

        $response->assertOk();
        $response->assertSee('Lost answers');
        $response->assertSee('Topic gaps');
        $response->assertSee('Source gaps');
        // The 4th gap (P6) is real data now: on the fixture every
        // competitor is cited from its own domains, so the section
        // renders its empty state — never fake data.
        $response->assertSee('Recommended but never cited');
        $response->assertSee('No tracked competitor is recommended-but-never-cited for this assistant.');
    }

    public function test_gaps_page_when_disabled(): void
    {
        config(['geovis.analysis.gaps' => false]);

        $response = $this->get(route('dashboard.gaps', ['brand' => $this->brand->id]));

        $response->assertOk();
        $response->assertSee('Gap analysis is disabled');
    }

    public function test_competitors_rail_with_honest_suggested_empty_state(): void
    {
        $response = $this->get(route('dashboard.competitors', ['brand' => $this->brand->id]));

        $response->assertOk();
        $response->assertSee('Tracked (4)');
        $response->assertSee('AeroPure');
        $response->assertSee('Suggested (0)');
        $response->assertSee('No suggestions yet');

        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'Suggested Co',
            'status' => 'suggested',
            'source' => 'auto',
            'mentions_30d' => 7,
            'is_active' => false,
        ]);

        $withSuggested = $this->get(route('dashboard.competitors', ['brand' => $this->brand->id]));
        $withSuggested->assertOk();
        $withSuggested->assertSee('Suggested (1)');
        $withSuggested->assertSee('Suggested Co');
        $withSuggested->assertSee('7 mentions in the last 30 days');
    }

    public function test_prompts_page(): void
    {
        $response = $this->get(route('dashboard.prompts', ['brand' => $this->brand->id]));

        $response->assertOk();
        $response->assertSee('12 prompts in the bank');
        $response->assertSee('GPT runs');
        $response->assertSee('Brand mentions');
        $firstPrompt = Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->firstOrFail();
        $response->assertSee($firstPrompt->canonical_text);
    }

    public function test_probe_form_dispatches_jobs(): void
    {
        Queue::fake();

        $response = $this->post(route('dashboard.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'gpt',
            'tier' => 'core',
            'repeats' => 1,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('probe_status');
        Queue::assertPushed(ProbeRepeatJob::class, 12);
    }

    public function test_answer_shows_rank_evidence_and_sentiment_development_status(): void
    {
        $run = ProbeRun::query()->whereHas('prompt', fn ($query) => $query->where('brand_id', $this->brand->id))->firstOrFail();
        $run->update(['answer_text' => "#1 AeroPure\n#2 Lumina Air"]);
        $response = $this->get(route('dashboard.answers.show', ['brand' => $this->brand->id, 'run' => $run->uuid]));
        $response->assertOk();
        $response->assertSee('Explicit recommendation rank');
        $response->assertSee('#2 Lumina Air');
        $response->assertSee('Under development');
    }

    public function test_probe_form_doubao_web_dispatches_agent_collection(): void
    {
        Queue::fake();
        Http::fake([
            rtrim((string) config('collectors.agent.url'), '/').'/health' => Http::response([
                'status' => 'ok', 'version' => 'agent-v1',
                'accounts' => ['account-0'], 'current_job' => null,
            ], 200),
        ]);

        $response = $this->post(route('dashboard.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'doubao_web',
            'account_id' => 'account-1',
            'limit' => 5,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('probe_status');
        Queue::assertPushed(AgentCollectionJob::class, fn ($job) => $job->brandId === $this->brand->id
            && $job->accountId === 'account-1'
            && $job->limit === 5);
        Queue::assertNotPushed(ProbeRepeatJob::class);
    }

    public function test_probe_form_doubao_web_offline_dispatches_nothing(): void
    {
        Queue::fake();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $response = $this->post(route('dashboard.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'doubao_web',
            'account_id' => 'account-0',
            'limit' => 3,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('probe_error');
        Queue::assertNotPushed(AgentCollectionJob::class);
    }

    public function test_probe_form_validates_assistant(): void
    {
        $this->post(route('dashboard.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'bogus',
        ])->assertSessionHasErrors('assistant');
    }
}
