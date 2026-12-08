<?php

namespace App\Services\GeoVis\Analysis;

/**
 * The analysis feature flags (`config/geovis.php` `analysis.*`). One
 * reader per flag so the config keys live in exactly one place.
 *
 * - gaps: the gap-analysis section + `/gaps` endpoint (404 when off).
 * - fanout: the query-fanout section (Doubao only); the `query_fanout`
 *   metric is absent from `/metrics` when off.
 * - persistence: the citation-persistence metric; absent from `/metrics`
 *   when off. Defaults true now that repeat sampling exists.
 * - panel_probing: the Doubao panel prober + scheduler (Phase 7; stays
 *   false until the M2 freeze + agreement gate pass). No P1 endpoint
 *   reads it yet — it exists so the flag is versioned from the start.
 */
final class AnalysisFeatures
{
    public function gapsEnabled(): bool
    {
        return (bool) config('geovis.analysis.gaps', true);
    }

    public function fanoutEnabled(): bool
    {
        return (bool) config('geovis.analysis.fanout', true);
    }

    public function persistenceEnabled(): bool
    {
        return (bool) config('geovis.analysis.persistence', true);
    }

    public function panelProbingEnabled(): bool
    {
        return (bool) config('geovis.analysis.panel_probing', false);
    }

    /**
     * @return array{gaps_enabled: bool, fanout_enabled: bool, persistence_enabled: bool, panel_probing_enabled: bool}
     */
    public function toArray(): array
    {
        return [
            'gaps_enabled' => $this->gapsEnabled(),
            'fanout_enabled' => $this->fanoutEnabled(),
            'persistence_enabled' => $this->persistenceEnabled(),
            'panel_probing_enabled' => $this->panelProbingEnabled(),
        ];
    }
}
