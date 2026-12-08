<?php

namespace Tests\Feature\GeoVis\Api\V1;

use App\Models\Brand;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The export endpoint: CSV and JSON must round-trip the same data —
 * the same metric rows and the same run rows, in the same order.
 */
class ApiV1ExportTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();
        $this->token = User::factory()->create()->createToken('test')->plainTextToken;
    }

    private function api(): self
    {
        return $this->withToken($this->token);
    }

    public function test_export_requires_assistant_and_valid_format(): void
    {
        $this->api()->getJson(route('api.v1.brands.export', ['brand' => $this->brand->id]))
            ->assertStatus(400);
        $this->api()->getJson(route('api.v1.brands.export', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'format' => 'xlsx',
        ]))->assertStatus(400);
        $this->api()->getJson(route('api.v1.brands.export', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'base' => 'bogus',
        ]))->assertStatus(400);
    }

    public function test_export_json_shape(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.export', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'format' => 'json',
        ]));

        $response->assertOk();
        $data = $response->json();
        $this->assertSame('Lumina Air', $data['brand']);
        $this->assertSame('gpt', $data['assistant']);
        $this->assertSame('all_runs', $data['base']);
        $this->assertSame('all', $data['market']);
        $this->assertArrayHasKey('generated_at', $data);

        // Legacy metrics plus the documented visibility score and rank metrics.
        $this->assertSame(
            ['mention_rate', 'citation_share', 'share_of_model', 'citation_rate', 'citation_persistence', 'first_mention_position', 'visibility_score_v1', 'mean_explicit_rank', 'first_place_rate'],
            array_column($data['metrics'], 'metric'),
        );
        $this->assertSame('geovis-visibility-v1', $data['visibility_methodology']['version']);
        $this->assertSame('under_development', $data['sentiment']['status']);
        foreach ($data['metrics'] as $row) {
            $this->assertArrayHasKey('rate', $row);
            $this->assertArrayHasKey('count', $row);
            $this->assertArrayHasKey('n', $row);
        }
        $mentionRate = $data['metrics'][0];
        $this->assertSame(36, $mentionRate['n']);

        $this->assertCount(36, $data['runs']);
        $run = $data['runs'][0];
        foreach (['id', 'assistant', 'prompt_text', 'intent_class', 'status', 'completion_state', 'keyword', 'provider_type', 'started_at', 'completed_at', 'created_at'] as $key) {
            $this->assertArrayHasKey($key, $run, $key);
        }
        $this->assertSame('gpt', $run['assistant']);

        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.json', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_export_csv_json_round_trip(): void
    {
        $json = $this->api()->getJson(route('api.v1.brands.export', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'format' => 'json',
        ]))->json();

        $csvResponse = $this->api()->get(route('api.v1.brands.export', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'format' => 'csv',
        ]));
        $csvResponse->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvResponse->headers->get('Content-Type'));
        $this->assertStringContainsString('.csv', (string) $csvResponse->headers->get('Content-Disposition'));

        [$metricRows, $runRows] = $this->parseCsv((string) $csvResponse->getContent());

        // Same metric rows, in the same order.
        $this->assertCount(count($json['metrics']), $metricRows);
        foreach ($json['metrics'] as $i => $expected) {
            $actual = $metricRows[$i];
            $this->assertSame($expected['metric'], $actual['metric']);
            if ($expected['rate'] === null) {
                $this->assertSame('', $actual['rate']);
            } else {
                $this->assertEqualsWithDelta((float) $expected['rate'], (float) $actual['rate'], 1e-9);
            }
            $this->assertSame((int) $expected['count'], (int) $actual['count']);
            $this->assertSame((int) $expected['n'], (int) $actual['n']);
        }

        // Same run rows, in the same order, field for field.
        $this->assertCount(count($json['runs']), $runRows);
        foreach ($json['runs'] as $i => $expected) {
            $actual = $runRows[$i];
            foreach ($expected as $key => $value) {
                $this->assertSame((string) ($value ?? ''), (string) ($actual[$key] ?? ''), "run {$i} field {$key}");
            }
        }
    }

    public function test_export_respects_the_persistence_flag(): void
    {
        config(['geovis.analysis.persistence' => false]);

        $data = $this->api()->getJson(route('api.v1.brands.export', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'format' => 'json',
        ]))->json();

        $this->assertNotContains('citation_persistence', array_column($data['metrics'], 'metric'));
    }

    /**
     * Parse the export CSV into [metric rows, run rows] (associative,
     * keyed by the header row).
     *
     * @return array{0: list<array<string, string>>, 1: list<array<string, string>>}
     */
    private function parseCsv(string $csv): array
    {
        $lines = array_values(array_filter(
            explode("\n", trim($csv)),
            static fn (string $line): bool => trim($line) !== '',
        ));
        $this->assertNotEmpty($lines, 'CSV export is empty');

        $header = str_getcsv(array_shift($lines));
        $this->assertSame('section', $header[0]);

        $metrics = [];
        $runs = [];
        foreach ($lines as $line) {
            $row = array_combine($header, str_getcsv($line));
            if ($row['section'] === 'metric') {
                $metrics[] = $row;
            } elseif ($row['section'] === 'run') {
                $runs[] = $row;
            } else {
                $this->fail('Unexpected CSV section: '.$row['section']);
            }
        }

        return [$metrics, $runs];
    }
}
