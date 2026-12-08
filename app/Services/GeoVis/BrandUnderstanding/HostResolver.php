<?php

namespace App\Services\GeoVis\BrandUnderstanding;

/**
 * DNS resolution for the website fetcher's SSRF guard. A tiny seam so
 * tests can stub resolution (Http::fake intercepts the HTTP layer, not
 * DNS) without the fetcher ever touching a real resolver in tests.
 */
class HostResolver
{
    /**
     * @return list<string> All A + AAAA addresses for the host, or [] if unresolvable.
     */
    public function resolve(string $host): array
    {
        $addresses = [];

        $ipv4 = gethostbynamel($host);
        if (is_array($ipv4)) {
            $addresses = array_merge($addresses, $ipv4);
        }

        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
