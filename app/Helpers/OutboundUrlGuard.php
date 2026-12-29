<?php

namespace App\Helpers;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Checks links entered by users before the Panel requests them, so they can't be used to
 * reach the Panel's own network.
 */
class OutboundUrlGuard
{
    /**
     * Returns CURLOPT_RESOLVE entries that keep the request on the addresses that were checked,
     * since the host could resolve to something else by then. Empty when nothing needs pinning,
     * null when the link must not be requested. Don't follow redirects without checking them too.
     *
     * @param  string[]  $allowed  hosts, addresses and CIDR ranges that may be requested although they are not public
     * @return string[]|null
     */
    public function resolve(string $url, array $allowed = []): ?array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if (in_array($host, array_map(strtolower(...), $allowed), true)) {
            return [];
        }

        $isAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;

        // cURL reads hosts like 127.1 or 0x7f000001 as addresses, and could look up a trailing dot past the pinned entry
        if (!$isAddress && (str_ends_with($host, '.') || preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/', $host))) {
            return null;
        }

        $addresses = $isAddress ? [$host] : $this->lookup($host);
        if ($addresses === []) {
            return null;
        }

        $ranges = array_values(array_filter($allowed, fn (string $entry): bool => filter_var(explode('/', $entry)[0], FILTER_VALIDATE_IP) !== false));
        foreach ($addresses as $address) {
            if (!$this->isPublic($address) && !IpUtils::checkIp($address, $ranges)) {
                return null;
            }
        }

        if ($isAddress) {
            return [];
        }

        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);
        $addresses = array_map(fn (string $address): string => str_contains($address, ':') ? "[$address]" : $address, $addresses);

        return ["$host:$port:" . implode(',', $addresses)];
    }

    private function isPublic(string $address): bool
    {
        // The global range also leaves out shared (100.64.0.0/10) and benchmarking (198.18.0.0/15)
        // addresses, isPrivateIp() looks at IPv4 addresses embedded in IPv6 ones.
        // SIIT (::ffff:0:0:0/96) translates to IPv4 addresses on the local network but is in neither list.
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && !IpUtils::isPrivateIp($address)
            && !IpUtils::checkIp($address, '::ffff:0:0:0/96');
    }

    /** @return string[] */
    protected function lookup(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = array_values(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records)));

        // The system resolver also knows /etc/hosts (e.g. Docker extra_hosts)
        return $addresses ?: (@gethostbynamel($host) ?: []);
    }
}
