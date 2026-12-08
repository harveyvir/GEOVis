<?php

namespace Tests\Unit\GeoVis\Analysis;

use PHPUnit\Framework\TestCase;

/**
 * The module-boundary enforcement (plan §4 — BINDING): the analysis
 * module depends only on probing data + its own engine, never on
 * publishing. GEOVis v0.1 has no publishing module at all, so this test
 * is the guard for when publishing arrives: it scans every PHP file the
 * analysis feature owns and fails on any `use` statement or
 * fully-qualified reference to a forbidden (publishing) namespace/class.
 * It also fails if the old GEOFlow service namespace leaks into the
 * analysis module — the rename must be complete.
 *
 * Scanned roots:
 * - `app/Services/GeoVis/Analysis/` (taxonomy, mention extraction, brand
 *   context, feature flags; the metrics engine joins in P3)
 * - the `geovis:extract-mentions` command (the analysis backfill entry)
 *
 * What this test does NOT flag (by design): the string "douyin" as a
 * platform label in `SourceTaxonomy` (a data value, not a code
 * dependency), and prose mentions of GEOFlow in comments — a `use` or
 * fully-qualified name is required to actually depend on a class.
 */
class AnalysisModuleBoundaryTest extends TestCase
{
    /**
     * Forbidden class-name prefixes. A referenced class is forbidden if
     * ANY segment of its fully-qualified name starts with one of these
     * prefixes.
     *
     * @var list<string>
     */
    private const FORBIDDEN_PREFIXES = [
        'Distribution',
        'Douyin',
        'Xiaohongshu',
        'Article',
        'Social',
        'Campaign',
        'ContentPackage',
        'ManualPublication',
        'HostedSite',
        'WordPress',
        'Title',
        'Knowledge',
        'AiWorkspace',
    ];

    public function test_analysis_module_does_not_reference_publishing_code(): void
    {
        $files = $this->scannedFiles();

        // The scan must actually cover the module — a silently empty scan
        // passing would be worse than no test at all.
        $this->assertGreaterThanOrEqual(5, count($files), 'Expected the analysis module to own at least 5 PHP files.');

        $violations = [];
        foreach ($files as $file) {
            foreach ($this->referencedClasses((string) file_get_contents($file)) as $fqcn) {
                $prefix = self::forbiddenPrefix($fqcn);
                if ($prefix !== null) {
                    $violations[] = "{$file}: references forbidden {$fqcn} (prefix '{$prefix}')";
                }
            }
        }

        $this->assertSame([], $violations, "Analysis module boundary violations:\n".implode("\n", $violations));
    }

    public function test_analysis_module_does_not_reference_the_old_geoflow_namespace(): void
    {
        $violations = [];
        foreach ($this->scannedFiles() as $file) {
            foreach ($this->referencedClasses((string) file_get_contents($file)) as $fqcn) {
                if (str_starts_with($fqcn, 'App\\Services\\GeoFlow')) {
                    $violations[] = "{$file}: references old namespace {$fqcn}";
                }
            }
        }

        $this->assertSame([], $violations, "Old-namespace leaks:\n".implode("\n", $violations));
    }

    public function test_forbidden_matcher_flags_known_publishing_classes(): void
    {
        // Positive: publishing classes must be flagged.
        foreach ([
            'App\\Services\\GeoVis\\DouyinApiClient',
            'App\\Services\\GeoVis\\DistributionOrchestrator',
            'App\\Services\\GeoVis\\XiaohongshuPublisher',
            'App\\Services\\GeoVis\\ArticleContentGenerationService',
            'App\\Services\\GeoVis\\SocialCampaignLifecycleService',
            'App\\Services\\GeoVis\\CampaignReadinessScorer',
            'App\\Services\\GeoVis\\ContentPackageValidator',
            'App\\Services\\GeoVis\\ManualPublicationService',
            'App\\Services\\GeoVis\\HostedSitePublisher',
            'App\\Services\\GeoVis\\WordPressRestPublisher',
            'App\\Services\\GeoVis\\TitleGenerationCoordinator',
            'App\\Services\\GeoVis\\KnowledgeRetrievalService',
            'App\\Services\\AiWorkspace\\AiWorkspaceService',
            'App\\Models\\Article',
            'App\\Models\\Campaign',
            'App\\Models\\KnowledgeBase',
            'App\\Http\\Controllers\\Admin\\ArticleController',
        ] as $fqcn) {
            $this->assertNotNull(self::forbiddenPrefix($fqcn), "Expected {$fqcn} to be forbidden.");
        }

        // Negative: allowed references must pass — probing data, the
        // engine itself, framework classes, and near-miss names.
        foreach ([
            'App\\Services\\GeoVis\\Analysis\\SourceTaxonomy',
            'App\\Services\\GeoVis\\Analysis\\MentionExtractor',
            'App\\Services\\GeoVis\\Probing\\ResultNormalizer',
            'App\\Models\\ProbeRun',
            'App\\Models\\Brand',
            'App\\Models\\Competitor',
            'App\\Console\\Commands\\ExtractMentionsCommand',
            'Illuminate\\Support\\Facades\\DB',
            'Ramsey\\Uuid\\Uuid',
        ] as $fqcn) {
            $this->assertNull(self::forbiddenPrefix($fqcn), "Expected {$fqcn} to be allowed.");
        }
    }

    /**
     * @return list<string> absolute paths of the scanned PHP files
     */
    private function scannedFiles(): array
    {
        $root = realpath(__DIR__.'/../../../../app');
        $this->assertNotFalse($root);

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root.'/Services/GeoVis/Analysis'),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        foreach ([
            $root.'/Console/Commands/ExtractMentionsCommand.php',
        ] as $file) {
            $this->assertFileExists($file, "Boundary scan target is missing: {$file}");
            $files[] = (string) realpath($file);
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * Extract the fully-qualified class names a PHP file references: its
     * `use` imports plus inline fully-qualified references
     * (`\App\Foo\Bar` / `App\Foo\Bar::...`). Plain strings and comments
     * are not references — a `use` or FQ name is required to actually
     * depend on a class.
     *
     * @return list<string>
     */
    private function referencedClasses(string $source): array
    {
        $classes = [];

        if (preg_match_all('/^\s*use\s+([A-Za-z0-9_\\\\]+)\s*;/m', $source, $matches) === 1) {
            foreach ($matches[1] as $import) {
                // Skip `use function` / `use const` imports (the regex
                // captures the keyword as the name).
                if ($import === 'function' || $import === 'const') {
                    continue;
                }
                $classes[] = trim($import, '\\');
            }
        }

        if (preg_match_all('/(?<![A-Za-z0-9_\\\\])App\\\\[A-Za-z0-9_\\\\]+/', $source, $matches) === 1) {
            foreach ($matches[0] as $fqcn) {
                $classes[] = trim($fqcn, '\\');
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * The forbidden prefix a class matches, or null if it is allowed.
     */
    private static function forbiddenPrefix(string $fqcn): ?string
    {
        $segments = explode('\\', trim($fqcn, '\\'));
        foreach ($segments as $segment) {
            foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                if (str_starts_with($segment, $prefix)) {
                    return $prefix;
                }
            }
        }

        return null;
    }
}
