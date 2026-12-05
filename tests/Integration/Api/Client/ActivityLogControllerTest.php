<?php

namespace App\Tests\Integration\Api\Client;

use App\Enums\SubuserPermission;
use App\Models\ActivityLog;
use App\Models\Filters\LimitedPartialFilter;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;

class ActivityLogControllerTest extends ClientApiIntegrationTestCase
{
    /**
     * Test that an admin's activity on a server they are not a part of is hidden from the
     * account activity of the user it is about when the hide admin activity option is enabled.
     */
    public function test_admin_activity_on_a_server_is_hidden_when_enabled(): void
    {
        config()->set('activity.hide_admin_activity', true);

        [$subuser, $server] = $this->generateTestAccount([SubuserPermission::ActivityRead]);

        /** @var User $admin */
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $shown = $this->createActivity($subuser, $server->user, 'server:subuser.create', $server);
        $hidden = $this->createActivity($subuser, $admin, 'server:subuser.update', $server);

        $this->actingAs($subuser)
            ->getJson('/api/client/account/activity?include=actor')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.id', sha1((string) $shown->id))
            ->assertJsonMissing(['id' => sha1((string) $hidden->id)])
            ->assertJsonMissing(['uuid' => $admin->uuid]);
    }

    /**
     * Test that activity from the server's owner and subusers (even ones holding a role), from
     * the system, and activity that is not about a server is still shown when the option is enabled.
     */
    public function test_member_system_and_account_activity_is_shown_when_enabled(): void
    {
        config()->set('activity.hide_admin_activity', true);

        [$subuser, $server] = $this->generateTestAccount([SubuserPermission::ActivityRead]);
        $server->user->syncRoles(Role::getRootAdmin());
        $subuser->syncRoles(Role::getRootAdmin());

        /** @var User $admin */
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($subuser, $server->user, 'server:subuser.create', $server);
        $this->createActivity($subuser, $subuser, 'server:subuser.update', $server);
        $this->createActivity($subuser, null, 'server:subuser.update', $server);
        $this->createActivity($subuser, $admin, 'user:api-key.delete');

        $this->actingAs($subuser)
            ->getJson('/api/client/account/activity')
            ->assertOk()
            ->assertJsonCount(4, 'data');
    }

    /**
     * Test that admin activity is shown when the hide admin activity option is disabled.
     */
    public function test_admin_activity_on_a_server_is_shown_when_disabled(): void
    {
        config()->set('activity.hide_admin_activity', false);

        [$subuser, $server] = $this->generateTestAccount([SubuserPermission::ActivityRead]);

        /** @var User $admin */
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($subuser, $admin, 'server:subuser.update', $server);

        $this->actingAs($subuser)
            ->getJson('/api/client/account/activity')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    /**
     * Test that the event filter accepts a handful of values, comma separated or as an array,
     * and rejects a request passing more of them than the limit instead of running the query.
     */
    public function test_event_filter_values_are_limited(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->createActivity($user, $user, 'user:account.email-changed');
        $this->createActivity($user, $user, 'user:api-key.create');
        $this->createActivity($user, $user, 'user:ssh-key.create');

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

    private function createActivity(User $user, ?User $actor, string $event, ?Server $server = null): ActivityLog
    {
        $log = new ActivityLog([
            'event' => $event,
            'ip' => '127.0.0.1',
            'properties' => [],
        ]);

        if ($actor) {
            $log->actor()->associate($actor);
        }

        $log->save();

        foreach (array_filter([$user, $server]) as $subject) {
            $log->subjects()->create([
                'subject_id' => $subject->id,
                'subject_type' => $subject->getMorphClass(),
            ]);
        }

        return $log;
    }
}
