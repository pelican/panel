<?php

namespace Database\Factories;

use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

class NetworkInterfaceFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = NetworkInterface::class;

    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'node_id' => Node::factory(),
            'network' => 'pelican_nw',
            'ipv4_address' => $this->faker->unique()->ipv4(),
            'ipv6_address' => null,
        ];
    }

    /**
     * Attaches the network interface to a specific server model.
     */
    public function forServer(Server $server): self
    {
        return $this->for($server)->for($server->node);
    }
}
