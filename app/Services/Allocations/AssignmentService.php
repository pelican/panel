<?php

namespace App\Services\Allocations;

use App\Enums\AllocationProtocol;
use App\Exceptions\DisplayException;
use App\Exceptions\Service\Allocation\CidrOutOfRangeException;
use App\Exceptions\Service\Allocation\InvalidPortMappingException;
use App\Exceptions\Service\Allocation\PortOutOfRangeException;
use App\Exceptions\Service\Allocation\TooManyPortsInRangeException;
use App\Models\Allocation;
use App\Models\Node;
use App\Models\Server;
use Exception;
use Illuminate\Database\ConnectionInterface;
use IPTools\Network;

class AssignmentService
{
    public const CIDR_MAX_BITS = 25;

    public const CIDR_MIN_BITS = 32;

    public const PORT_FLOOR = 1024;

    public const PORT_CEIL = 65535;

    public const PORT_RANGE_LIMIT = 1000;

    public const PORT_RANGE_REGEX = '/^(\d{4,5})-(\d{4,5})$/';

    public function __construct(protected ConnectionInterface $connection) {}

    /**
     * Insert allocations into the database and link them to a specific node.
     *
     * @param  array{allocation_ip: string, allocation_ports: array<int|string>, allocation_alias?: string|null, is_locked?: bool, protocol?: AllocationProtocol|string|null}  $data
     * @return array<int>
     *
     * @throws DisplayException
     * @throws CidrOutOfRangeException
     * @throws InvalidPortMappingException
     * @throws PortOutOfRangeException
     * @throws TooManyPortsInRangeException
     */
    public function handle(Node $node, array $data, ?Server $server = null): array
    {
        $explode = explode('/', $data['allocation_ip']);
        if (count($explode) !== 1) {
            throw_if(!ctype_digit($explode[1]) || ($explode[1] > self::CIDR_MIN_BITS || $explode[1] < self::CIDR_MAX_BITS), new CidrOutOfRangeException());
        }

        try {
            $parsed = Network::parse($data['allocation_ip']);
        } catch (Exception $exception) {
            throw new DisplayException("Could not parse provided allocation IP address ({$data['allocation_ip']}): {$exception->getMessage()}", $exception);
        }

        $ports = $this->parsePorts($data['allocation_ports']);
        $protocol = $data['protocol'] ?? null;
        $protocol = $protocol instanceof AllocationProtocol ? $protocol : (AllocationProtocol::tryFrom($protocol ?? '') ?? AllocationProtocol::Both);

        return $this->connection->transaction(function () use ($node, $data, $server, $parsed, $ports, $protocol) {
            $ids = [];
            foreach ($parsed as $ip) {
                foreach ($ports as $port) {
                    $ids[] = Allocation::query()->create([
                        'node_id' => $node->id,
                        'ip' => $ip->__toString(),
                        'port' => $port,
                        'protocol' => $protocol->value,
                        'ip_alias' => array_get($data, 'allocation_alias'),
                        'server_id' => $server->id ?? null,
                        'is_locked' => array_get($data, 'is_locked', false),
                    ])->id;
                }
            }

            if ($server && !$server->allocation_id) {
                $server->update(['allocation_id' => $ids[0]]);
            }

            return $ids;
        });
    }

    /**
     * Expand the given port entries, which are single ports or ranges such as `25565-25570`, into a list of ports.
     *
     * @param  array<int|string>  $entries
     * @return array<int>
     *
     * @throws InvalidPortMappingException
     * @throws PortOutOfRangeException
     * @throws TooManyPortsInRangeException
     */
    private function parsePorts(array $entries): array
    {
        $ports = [];

        foreach ($entries as $port) {
            throw_if(!is_digit($port) && !preg_match(self::PORT_RANGE_REGEX, $port), new InvalidPortMappingException($port));

            if (preg_match(self::PORT_RANGE_REGEX, $port, $matches)) {
                throw_if(abs((int) $matches[2] - (int) $matches[1]) + 1 > self::PORT_RANGE_LIMIT, new TooManyPortsInRangeException());
                throw_if(min((int) $matches[1], (int) $matches[2]) < self::PORT_FLOOR || max((int) $matches[1], (int) $matches[2]) > self::PORT_CEIL, new PortOutOfRangeException());

                array_push($ports, ...range((int) $matches[1], (int) $matches[2]));

                continue;
            }

            throw_if((int) $port < self::PORT_FLOOR || (int) $port > self::PORT_CEIL, new PortOutOfRangeException());

            $ports[] = (int) $port;
        }

        return $ports;
    }
}
