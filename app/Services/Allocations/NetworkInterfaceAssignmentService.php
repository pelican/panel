<?php

namespace App\Services\Allocations;

use App\Exceptions\DisplayException;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;

class NetworkInterfaceAssignmentService
{
    /**
     * Validate and create a network interface on the given node (and optionally attach it to a server).
     *
     * @param  array{network?: ?string, ipv4_address?: ?string, ipv6_address?: ?string, notes?: ?string}  $data
     *
     * @throws DisplayException
     */
    public function handle(Node $node, array $data, ?Server $server = null): NetworkInterface
    {
        $network = trim((string) ($data['network'] ?? ''));
        throw_if($network === '', new DisplayException(trans('exceptions.network_interfaces.network_required')));

        $networks = $node->dockerNetworks();
        $networkInfo = $networks[$network] ?? null;

        $ipv4 = filled($data['ipv4_address'] ?? null) ? trim((string) $data['ipv4_address']) : null;
        $ipv6 = filled($data['ipv6_address'] ?? null) ? trim((string) $data['ipv6_address']) : null;

        if ($networkInfo !== null) {
            if (!$networkInfo['ipv4_enabled']) {
                $ipv4 = null;
            }
            if (!$networkInfo['ipv6_enabled']) {
                $ipv6 = null;
            }
        }

        throw_if($ipv4 === null && $ipv6 === null, new DisplayException(trans('exceptions.network_interfaces.ip_required')));

        if ($ipv4 !== null) {
            throw_unless(
                filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
                new DisplayException(trans('exceptions.network_interfaces.invalid_ipv4', ['ip' => $ipv4]))
            );

            $ipv4 = self::normalizeIp($ipv4);

            if ($networkInfo !== null) {
                if ($networkInfo['ipv4_gateway'] !== '' && self::sameIp($ipv4, $networkInfo['ipv4_gateway'])) {
                    throw new DisplayException(trans('exceptions.network_interfaces.ip_is_gateway', ['ip' => $ipv4, 'network' => $network]));
                }

                if ($networkInfo['ipv4_range'] !== '' && !self::ipInCidr($ipv4, $networkInfo['ipv4_range'])) {
                    throw new DisplayException(trans('exceptions.network_interfaces.ip_outside_subnet', [
                        'ip' => $ipv4,
                        'subnet' => $networkInfo['ipv4_range'],
                        'network' => $network,
                    ]));
                }
            }

            $exists = NetworkInterface::query()
                ->where('node_id', $node->id)
                ->where('network', $network)
                ->where('ipv4_address', $ipv4)
                ->exists();

            throw_if($exists, new DisplayException(trans('exceptions.network_interfaces.ip_in_use', ['ip' => $ipv4, 'network' => $network])));
        }

        if ($ipv6 !== null) {
            throw_unless(
                filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
                new DisplayException(trans('exceptions.network_interfaces.invalid_ipv6', ['ip' => $ipv6]))
            );

            $ipv6 = self::normalizeIp($ipv6);

            if ($networkInfo !== null) {
                if ($networkInfo['ipv6_gateway'] !== '' && self::sameIp($ipv6, $networkInfo['ipv6_gateway'])) {
                    throw new DisplayException(trans('exceptions.network_interfaces.ip_is_gateway', ['ip' => $ipv6, 'network' => $network]));
                }

                if ($networkInfo['ipv6_range'] !== '' && !self::ipInCidr($ipv6, $networkInfo['ipv6_range'])) {
                    throw new DisplayException(trans('exceptions.network_interfaces.ip_outside_subnet', [
                        'ip' => $ipv6,
                        'subnet' => $networkInfo['ipv6_range'],
                        'network' => $network,
                    ]));
                }
            }

            $exists = NetworkInterface::query()
                ->where('node_id', $node->id)
                ->where('network', $network)
                ->where('ipv6_address', $ipv6)
                ->exists();

            throw_if($exists, new DisplayException(trans('exceptions.network_interfaces.ip_in_use', ['ip' => $ipv6, 'network' => $network])));
        }

        if ($server !== null) {
            $serverAlreadyAttached = NetworkInterface::query()
                ->where('server_id', $server->id)
                ->where('network', $network)
                ->exists();

            throw_if($serverAlreadyAttached, new DisplayException(trans('exceptions.network_interfaces.server_already_attached', ['network' => $network])));
        }

        return NetworkInterface::query()->create([
            'node_id' => $node->id,
            'server_id' => $server?->id,
            'network' => $network,
            'ipv4_address' => $ipv4,
            'ipv6_address' => $ipv6,
            'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
        ]);
    }

    public static function normalizeIp(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }

        $unpacked = @inet_ntop($packed);

        return $unpacked !== false ? $unpacked : $ip;
    }

    public static function sameIp(string $a, string $b): bool
    {
        $packedA = @inet_pton($a);
        $packedB = @inet_pton($b);

        return $packedA !== false && $packedA === $packedB;
    }

    public static function ipInCidr(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return false;
        }

        [$subnet, $bits] = explode('/', $cidr, 2);
        if (!ctype_digit($bits)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $prefixLen = (int) $bits;
        $maxBits = strlen($ipBin) * 8;
        if ($prefixLen < 0 || $prefixLen > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($prefixLen, 8);
        $remainderBits = $prefixLen % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainderBits > 0) {
            $mask = (0xFF << (8 - $remainderBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
