<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use DOMDocument;

/**
 * Shared HTML parsing for the website fetcher (link discovery) and the
 * understanding service (extraction): one libxml-error-suppressed load
 * so malformed real-world markup never raises a warning.
 */
final class HtmlParser
{
    public static function document(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            // The XML prolog forces UTF-8 so DOMDocument does not guess
            // the encoding from a possibly-missing <meta charset>.
            $document->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }
}
