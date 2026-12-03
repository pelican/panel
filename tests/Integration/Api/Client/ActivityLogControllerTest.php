<?php

namespace App\Tests\Integration\Api\Client;

use App\Models\ActivityLog;
use App\Models\Filters\LimitedPartialFilter;
use App\Models\User;

class ActivityLogControllerTest extends ClientApiIntegrationTestCase
{
    /**
     * Test that the event filter accepts a handful of values, comma separated or as an array,
     * and rejects a request passing more of them than the limit instead of running the query.
     */
    public function test_event_filter_values_are_limited(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->createActivity($user, 'user:account.email-changed');
        $this->createActivity($user, 'user:api-key.create');
        $this->createActivity($user, 'user:ssh-key.create');

        $this->actingAs($user)
            ->getJson('/api/client/account/activity?filter[event]=api-key')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($user)
            ->getJson('/api/client/account/activity?filter[event]=api-key,ssh-key')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $allowed = array_fill(0, LimitedPartialFilter::MAX_VALUES, 'api-key');

        $this->actingAs($user)
            ->getJson('/api/client/account/activity?filter[event]=' . implode(',', $allowed))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $tooMany = [...$allowed, 'ssh-key'];

        $this->actingAs($user)
            ->getJson('/api/client/account/activity?filter[event]=' . implode(',', $tooMany))
            ->assertBadRequest();

        $this->actingAs($user)
            ->getJson('/api/client/account/activity?' . http_build_query(['filter' => ['event' => $tooMany]]))
            ->assertBadRequest();
    }

    private function createActivity(User $user, string $event): ActivityLog
    {
        $log = new ActivityLog([
            'event' => $event,
            'ip' => '127.0.0.1',
            'properties' => [],
        ]);

        $log->actor()->associate($user);
        $log->save();

        $log->subjects()->create([
            'subject_id' => $user->id,
            'subject_type' => $user->getMorphClass(),
        ]);

        return $log;
    }
}
