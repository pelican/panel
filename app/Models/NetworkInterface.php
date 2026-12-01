<?php

namespace App\Models;

use App\Exceptions\Service\Allocation\ServerUsingAllocationException;
use App\Traits\HasValidation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * App\Models\NetworkInterface.
 *
 * @property int $id
 * @property int $node_id
 * @property int|null $server_id
 * @property string $network
 * @property string|null $ipv4_address
 * @property string|null $ipv6_address
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read string $label
 * @property-read Node $node
 * @property-read Server|null $server
 *
 * @method static \Database\Factories\NetworkInterfaceFactory factory($count = null, $state = [])
 * @method static Builder<static>|NetworkInterface newModelQuery()
 * @method static Builder<static>|NetworkInterface newQuery()
 * @method static Builder<static>|NetworkInterface query()
 * @method static Builder<static>|NetworkInterface whereCreatedAt($value)
 * @method static Builder<static>|NetworkInterface whereId($value)
 * @method static Builder<static>|NetworkInterface whereIpv4Address($value)
 * @method static Builder<static>|NetworkInterface whereIpv6Address($value)
 * @method static Builder<static>|NetworkInterface whereNetwork($value)
 * @method static Builder<static>|NetworkInterface whereNodeId($value)
 * @method static Builder<static>|NetworkInterface whereNotes($value)
 * @method static Builder<static>|NetworkInterface whereServerId($value)
 * @method static Builder<static>|NetworkInterface whereUpdatedAt($value)
 */
class NetworkInterface extends Model
{
    use HasFactory;
    use HasValidation;

    public const RESOURCE_NAME = 'network_interface';

    /**
     * Attribute resets applied whenever an interface is released back to the node pool.
     *
     * @var array<string, mixed>
     */
    public const RELEASE_ATTRIBUTES = [
        'server_id' => null,
        'notes' => null,
    ];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    /** @var array<array-key, string[]> */
    public static array $validationRules = [
        'node_id' => ['required', 'exists:nodes,id'],
        'server_id' => ['nullable', 'exists:servers,id'],
        'network' => ['required', 'string', 'max:255'],
        'ipv4_address' => ['nullable', 'ipv4', 'required_without:ipv6_address'],
        'ipv6_address' => ['nullable', 'ipv6', 'required_without:ipv4_address'],
        'notes' => ['nullable', 'string', 'max:256'],
    ];

    protected static function booted(): void
    {
        static::updating(function (self $interface) {
            if (is_null($interface->server_id)) {
                $interface->notes = null;
            }
        });

        static::deleting(function (self $interface) {
            throw_if($interface->server_id, new ServerUsingAllocationException(trans('exceptions.network_interfaces.server_using')));
        });
    }

    protected function casts(): array
    {
        return [
            'node_id' => 'integer',
            'server_id' => 'integer',
        ];
    }

    /** @return Attribute<string, never> */
    protected function label(): Attribute
    {
        return Attribute::make(
            get: function () {
                $ips = array_filter([$this->ipv4_address, $this->ipv6_address]);

                return empty($ips) ? $this->network : $this->network . ' (' . implode(', ', $ips) . ')';
            },
        );
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }
}
