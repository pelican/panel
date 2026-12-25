<?php

namespace App\Events\Node;

use App\Events\Event;
use App\Models\Node;
use Illuminate\Queue\SerializesModels;

class HeartbeatReceived extends Event
{
    use SerializesModels;

    /**
     * The address is passed along because the heartbeat fields of the node are hidden, so webhooks don't get them.
     */
    public function __construct(public Node $node, public string $ip) {}
}
