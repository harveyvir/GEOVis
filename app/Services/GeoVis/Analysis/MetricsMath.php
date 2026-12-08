<?php

namespace App\Services\GeoVis\Analysis;

/**
 * Small numeric helpers for the metrics engine, mirroring the Python
 * prototype's `statistics` usage (`code/geoflow/metrics.py`):
 * `wilsonInterval` ports `wilson_interval` exactly (z=1.96, `(0.0, 0.0)`
 * when n=0); `mean` / `median` / `sampleStdev` mirror `statistics.fmean` /
 * `statistics.median` / `statistics.stdev`.
 *
 * `median` reproduces Python's return-type quirk: an odd-length input
 * returns the middle value as-is (an int stays an int), an even-length
 * input returns the mean of the two middle values (always a float).
 */
final class MetricsMath
{
    /**
     * Wilson 95% confidence interval for a rate k/n.
     *
     * @return array{0: float, 1: float}
     */
    public static function wilsonInterval(int $k, int $n, float $z = 1.96): array
    {
        if ($n <= 0) {
            return [0.0, 0.0];
        }

        $p = $k / $n;
        $denom = 1.0 + $z * $z / $n;
        $centre = $p + $z * $z / (2.0 * $n);
        $margin = $z * sqrt(($p * (1.0 - $p) + $z * $z / (4.0 * $n)) / $n);

        return [max(0.0, ($centre - $margin) / $denom), min(1.0, ($centre + $margin) / $denom)];
    }

    /**
     * @param  list<int|float>  $values
     */
    public static function mean(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        return (float) (array_sum($values) / count($values));
    }

    /**
     * @param  list<int|float>  $values
     */
    public static function median(array $values): int|float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values, SORT_NUMERIC);
        $n = count($values);
        $mid = intdiv($n, 2);

        if ($n % 2 === 1) {
            return $values[$mid];
        }

        return (float) (($values[$mid - 1] + $values[$mid]) / 2);
    }

    /**
     * Sample standard deviation (n-1 denominator), mirroring
     * `statistics.stdev`. Returns 0.0 for fewer than two values.
     *
     * @param  list<int|float>  $values
     */
    public static function sampleStdev(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }

        $mean = self::mean($values);
        $sumSq = 0.0;
        foreach ($values as $value) {
            $sumSq += ($value - $mean) ** 2;
        }

        return sqrt($sumSq / ($n - 1));
    }
}
