<?php

namespace App\Services\Helpers;

/**
 * Resolves the host of a link to the address the Panel connects to, for links that
 * only lead to public addresses.
 */
class PublicAddressResolver
{
    /**
     * Whether a link only points at public addresses.
     */
    public function isPublic(string $url): bool
    {
        return $this->resolve($url) !== null;
    }

    /**
     * The curl resolve entries (host:port:address) for a link whose host only has
     * public addresses, or null when it has none or any of them is not public.
     * Connecting through them uses the address that was checked. A link to an
     * address rather than a host name needs no entry, there is nothing to look up.
     *
     * @return string[]|null
     */
    public function resolve(string $url): ?array
    {
        // Schemes are case-insensitive, HTTPS://example.com is the same link.
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = trim($host, '[]');
        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);

        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;

        // Only a plain name, curl has to connect to exactly the name that was checked. An encoded,
        // unicode or dot-terminated name may reach curl in another form and miss the entry.
        if (!$literal && !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i', $host)) {
            return null;
        }
        $addresses = $literal ? [$host] : $this->lookup($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            // Global addresses only, which also leaves out shared (100.64.0.0/10) and
            // benchmarking (198.18.0.0/15) ranges that are neither private nor reserved.
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                return null;
            }
        }

        if ($literal) {
            return [];
        }

        // Every checked address, so curl can fall back to the next one when one can't be reached.
        $addresses = array_map(fn (string $address) => str_contains($address, ':') ? "[$address]" : $address, $addresses);

        return ["$host:$port:" . implode(',', $addresses)];
    }

    /**
     * The IPv4 and IPv6 addresses of a host name.
     *
     * @return string[]
     */
    protected function lookup(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
    }
}
