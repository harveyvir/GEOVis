<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use InvalidArgumentException;

/**
 * Loads a brand website from committed fixture HTML instead of the
 * network: the `--fixture` path for `geovis:onboard` and the E2E gate.
 * A fixture directory holds `index.html` (the homepage) plus one file
 * per subpage (`about.html`, `products.html`, …); page URLs are the
 * brand website URL joined with the file name, so understanding sees
 * the same URL shapes it would from a live fetch.
 */
final class FixtureWebsiteLoader
{
    /**
     * @throws InvalidArgumentException when the directory or index.html is missing.
     */
    public function load(string $directory, string $baseUrl): FetchedWebsite
    {
        $directory = rtrim($directory, '/');
        $indexPath = $directory.'/index.html';
        if (! is_file($indexPath)) {
            throw new InvalidArgumentException(sprintf(
                'Fixture website directory "%s" has no index.html.',
                $directory,
            ));
        }

        $baseUrl = rtrim(trim($baseUrl), '/');
        $pages = [new FetchedPage($baseUrl.'/', 200, (string) file_get_contents($indexPath))];

        $files = glob($directory.'/*.html') ?: [];
        sort($files);
        foreach ($files as $file) {
            if (basename($file) === 'index.html') {
                continue;
            }
            $slug = basename($file, '.html');
            $pages[] = new FetchedPage(
                $baseUrl.'/'.$slug,
                200,
                (string) file_get_contents($file),
            );
        }

        return new FetchedWebsite($baseUrl.'/', $pages);
    }
}
