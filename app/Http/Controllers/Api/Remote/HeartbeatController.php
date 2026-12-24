<?php

namespace App\Http\Controllers\Api\Remote;

use App\Events\Node\HeartbeatReceived;
use App\Http\Controllers\Controller;
use App\Models\Node;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

class HeartbeatController extends Controller
{
    /**
     * Records when Wings last reported in and the address it came from, and tells Wings that address.
     *
     * The address is not checked against the node's FQDN or applied to it: on a local network, or
     * behind a proxy, it is often not the one the node can be reached at.
     */
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('node');

        $node->timestamps = false;
        $node->forceFill([
            'last_heartbeat_at' => now(),
            'last_heartbeat_ip' => $request->ip(),
        ])->saveQuietly();

        Event::dispatch(new HeartbeatReceived($node));

        return new JsonResponse(['ip' => $request->ip()]);
    }
}
