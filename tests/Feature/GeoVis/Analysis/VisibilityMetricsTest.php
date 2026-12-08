<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Http\Controllers\Concerns\ResolvesBrandMetrics;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\VisibilityMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

class VisibilityMetricsTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesBrandMetrics;

    private array $seeded;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seeded = MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');
    }

    private function compute(?Sample $sample = null, ?array $domains = MetricsFixture::BRAND_DOMAINS): array
    {
        return (new VisibilityMetrics)->compute($sample ?? new Sample('gpt'), MetricsFixture::BRAND, $domains);
    }

    public function test_formula_uses_all_eligible_answers_and_counts_each_answer_once(): void
    {
        $score = $this->compute()['visibility_score'];
        $this->assertSame(5, $score['n']);
        $this->assertSame(0, $score['excluded']);
        $this->assertEqualsWithDelta(0.4, $score['components']['mention_rate'], 1e-9);
        $this->assertEqualsWithDelta((0.95 + 0.75) / 5, $score['components']['prominence'], 1e-9);
        $this->assertEqualsWithDelta(0.4, $score['components']['citation_rate'], 1e-9);
        $this->assertEqualsWithDelta(38.5, $score['score'], 1e-9);
        $this->assertSame('geovis-visibility-v1', $score['version']);
        $this->assertSame(['status' => 'under_development', 'score' => null], $this->compute()['sentiment']);
    }

    public function test_incomplete_capture_is_excluded_instead_of_becoming_zero(): void
    {
        $this->seeded['runs']['g1']->update(['analysis_json' => ['reference_summary' => ['source_metric_eligible' => false]]]);
        $score = $this->compute()['visibility_score'];
        $this->assertSame(4, $score['n']);
        $this->assertSame(1, $score['excluded']);
        $this->assertEqualsWithDelta(23.4375, $score['score'], 1e-9);
    }

    public function test_web_capture_needs_explicit_completeness_but_rank_does_not(): void
    {
        $run = $this->seeded['runs']['g1'];
        $run->update(['channel' => ProbeRun::CHANNEL_WEB, 'answer_text' => '#1 Lumina Air']);
        $sample = new Sample('gpt', null, null, ProbeRun::CHANNEL_WEB);
        $result = $this->compute($sample);
        $this->assertNull($result['visibility_score']['score']);
        $this->assertSame(1, $result['recommendation_rank']['n']);
        $run->update(['analysis_json' => ['reference_summary' => ['source_metric_eligible' => true]]]);
        $this->assertSame(1, $this->compute($sample)['visibility_score']['n']);
    }

    public function test_fixtures_and_empty_answers_are_excluded(): void
    {
        $this->seeded['runs']['g1']->update(['raw_response_json' => ['fixture' => true]]);
        $this->seeded['runs']['g2']->update(['analysis_json' => ['fixture' => true]]);
        $this->seeded['runs']['g3']->update(['answer_text' => '   ']);
        $score = $this->compute()['visibility_score'];
        $this->assertSame(2, $score['n']);
        $this->assertSame(3, $score['excluded']);
        $this->assertEquals(0.0, $score['score']);
    }

    public function test_missing_domains_and_no_answers_have_no_score(): void
    {
        $score = $this->compute(domains: null)['visibility_score'];
        $this->assertNull($score['score']);
        $this->assertSame('missing_brand_domains', $score['status']);
        $score = $this->compute(new Sample('deepseek'))['visibility_score'];
        $this->assertSame('insufficient_evidence', $score['status']);
        $this->assertNull($score['score']);
        $this->assertNull($this->compute(new Sample('deepseek'))['recommendation_rank']['first_place_rate']);
    }

    public function test_own_domains_match_subdomains_but_not_similar_hosts(): void
    {
        $this->seeded['runs']['g1']->citations()->update(['domain' => 'reviews.luminaair.example.com']);
        $this->seeded['runs']['g2']->citations()->update(['domain' => 'luminaair.example.com.evil.test']);
        $this->assertEqualsWithDelta(0.2, $this->compute()['visibility_score']['components']['citation_rate'], 1e-9);
    }

    public function test_brand_website_supplies_a_domain_without_guessing_from_the_name(): void
    {
        $brand = new Brand(['name' => 'Unrelated Brand Name', 'website_url' => 'https://www.real-brand.test/about']);
        $this->assertSame(['real-brand.test'], $this->brandDomains($brand));
        $brand->domains = ['explicit-domain.test'];
        $this->assertSame(['explicit-domain.test'], $this->brandDomains($brand));
        $brand->domains = [];
        $brand->website_url = null;
        $this->assertNull($this->brandDomains($brand));
    }

    public function test_rank_mean_and_first_place_have_explicit_denominators(): void
    {
        $this->seeded['runs']['g1']->update(['answer_text' => "#1 Lumina Air\n#2 AeroPure"]);
        $this->seeded['runs']['g2']->update(['answer_text' => "#1 AeroPure\n#2 ClearWind"]);
        $this->seeded['runs']['g3']->update(['answer_text' => 'Lumina Air is an option.']);
        $this->seeded['runs']['g4']->update(['answer_text' => "#1 AeroPure\n#2 Lumina Air"]);
        $rank = $this->compute()['recommendation_rank'];
        $this->assertSame(3, $rank['n']);
        $this->assertSame(2, $rank['ranked_mentions']);
        $this->assertEquals(1.5, $rank['mean']);
        $this->assertEqualsWithDelta(1 / 3, $rank['first_place_rate'], 1e-9);
        $this->seeded['runs']['g1']->update(['answer_text' => "#1 Lumina Air\n#2 Lumina Air"]);
        $rank = $this->compute()['recommendation_rank'];
        $this->assertSame(2, $rank['n']);
        $this->assertEquals(0.0, $rank['first_place_rate']);
    }

    public function test_assistant_prompt_date_and_channel_filters_are_respected(): void
    {
        $sample = new Sample('gpt', [$this->seeded['prompt1']->id], '2026-11-10', ProbeRun::CHANNEL_API);
        $this->assertSame(3, $this->compute($sample)['visibility_score']['n']);
        $this->assertSame(0, $this->compute($sample->withDate('2026-11-11'))['visibility_score']['n']);
        foreach (['gpt', 'deepseek', 'doubao'] as $assistant) {
            $this->seeded['runs']['g1']->update(['assistant' => $assistant]);
            $only = new Sample($assistant, [$this->seeded['prompt1']->id], null, ProbeRun::CHANNEL_API);
            $this->assertGreaterThan(0, $this->compute($only)['visibility_score']['n']);
        }
    }

    public function test_answers_from_another_brand_do_not_dilute_the_score(): void
    {
        $brand = Brand::query()->create(['name' => MetricsFixture::BRAND]);
        $this->seeded['prompt1']->update(['brand_id' => $brand->id]);
        $this->seeded['prompt2']->update(['brand_id' => $brand->id]);
        $other = Brand::query()->create(['name' => 'Another Brand']);
        $prompt = Prompt::query()->create([
            'uuid' => (string) Str::uuid(), 'brand_id' => $other->id,
            'canonical_text' => 'Other category', 'bank_version' => 'v1', 'tier' => 'core', 'language' => 'en',
        ]);
        $run = $this->seeded['runs']['g1']->replicate();
        $run->uuid = (string) Str::uuid();
        $run->prompt_id = $prompt->id;
        $run->save();
        $score = $this->compute()['visibility_score'];
        $this->assertSame(5, $score['n']);
        $this->assertEqualsWithDelta(38.5, $score['score'], 1e-9);
    }

    public function test_daily_scores_weight_days_equally_and_keep_auditable_components(): void
    {
        ProbeRun::query()->where('id', '!=', $this->seeded['runs']['g1']->id)->update(['created_at' => '2026-11-11 09:00:00']);
        $metrics = app(MetricsService::class)->computeAll('gpt', MetricsFixture::BRAND, [], MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_PER_DAY);
        $score = $metrics['visibility_score'];
        $this->assertEqualsWithDelta((98.75 + 23.4375) / 2, $score['score'], 1e-9);
        $this->assertCount(2, $score['daily']);
        $this->assertSame('per_day', $score['base']);
        $this->assertSame(5, $score['n']);
        $expected = 100 * (0.5 * $score['components']['mention_rate'] + 0.25 * $score['components']['prominence'] + 0.25 * $score['components']['citation_rate']);
        $this->assertEqualsWithDelta($expected, $score['score'], 1e-9);
    }
}
