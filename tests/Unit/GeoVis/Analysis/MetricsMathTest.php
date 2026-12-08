<?php

namespace Tests\Unit\GeoVis\Analysis;

use App\Services\GeoVis\Analysis\MetricsMath;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the metrics math helpers. `test_wilson_interval` is the
 * port of `test_wilson_interval` in `code/tests/test_metrics.py`; the
 * mean/median/stdev tests pin the helpers the engine uses to mirror
 * Python's `statistics.fmean` / `statistics.median` / `statistics.stdev`.
 */
class MetricsMathTest extends TestCase
{
    public function test_wilson_interval(): void
    {
        // Port of test_wilson_interval (code/tests/test_metrics.py).
        $this->assertSame([0.0, 0.0], MetricsMath::wilsonInterval(0, 0));

        [$lo, $hi] = MetricsMath::wilsonInterval(5, 10);
        $this->assertGreaterThanOrEqual(0.0, $lo);
        $this->assertLessThan(0.5, $lo);
        $this->assertGreaterThan(0.5, $hi);
        $this->assertLessThanOrEqual(1.0, $hi);

        [$lo, $hi] = MetricsMath::wilsonInterval(0, 10);
        $this->assertSame(0.0, $lo);
        $this->assertGreaterThan(0.0, $hi);
    }

    public function test_wilson_interval_matches_python_reference_values(): void
    {
        // Wilson(2, 5, z=1.96) computed by the Python prototype:
        // (0.11761823115925325, 0.769280067791163).
        [$lo, $hi] = MetricsMath::wilsonInterval(2, 5);
        $this->assertEqualsWithDelta(0.11761823115925325, $lo, 1e-12);
        $this->assertEqualsWithDelta(0.769280067791163, $hi, 1e-12);
    }

    public function test_mean_returns_zero_for_empty_input(): void
    {
        $this->assertSame(0.0, MetricsMath::mean([]));
        $this->assertEqualsWithDelta(30.0, MetricsMath::mean([10, 50]), 1e-12);
        $this->assertEqualsWithDelta(0.15, MetricsMath::mean([0.05, 0.25]), 1e-12);
    }

    public function test_median_matches_python_statistics_median(): void
    {
        $this->assertSame(0.0, MetricsMath::median([]));
        // Odd n: the middle value, returned as-is (int stays int).
        $this->assertSame(30, MetricsMath::median([10, 30, 50]));
        // Even n: the mean of the two middle values (always a float).
        $this->assertSame(30.0, MetricsMath::median([10, 50]));
        $this->assertSame(25.0, MetricsMath::median([50, 10, 30, 20]));
    }

    public function test_sample_stdev_matches_python_statistics_stdev(): void
    {
        $this->assertSame(0.0, MetricsMath::sampleStdev([]));
        $this->assertSame(0.0, MetricsMath::sampleStdev([0.5]));
        // statistics.stdev([0.0, 1.0]) == 0.7071067811865476.
        $this->assertEqualsWithDelta(0.7071067811865476, MetricsMath::sampleStdev([0.0, 1.0]), 1e-12);
        // statistics.stdev([2, 4, 4, 4, 5, 5, 7, 9]) == 2.138089935299395.
        $this->assertEqualsWithDelta(2.138089935299395, MetricsMath::sampleStdev([2, 4, 4, 4, 5, 5, 7, 9]), 1e-12);
    }
}
