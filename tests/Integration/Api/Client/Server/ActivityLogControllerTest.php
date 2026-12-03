<?php

namespace App\Tests\Integration\Api\Client\Server;

use App\Enums\SubuserPermission;
use App\Models\ActivityLog;
use App\Models\Filters\LimitedPartialFilter;
use App\Models\Role;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;
use App\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Spatie\Permission\Models\Permission;

class ActivityLogControllerTest extends ClientApiIntegrationTestCase
{
    /**
     * Test that activity from an admin with a custom role is hidden from the server's
     * activity log when the hide admin activity option is enabled.
     */
    public function test_custom_role_admin_activity_is_hidden_when_enabled(): void
    {
        config()->set('activity.hide_admin_activity', true);

        [$user, $server] = $this->generateTestAccount();

        /** @var User $admin */
        $admin = User::factory()->create();
        /** @var Role $role */
        $role = Role::factory()->create(['name' => 'Support', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::findOrCreate('view server', 'web'));
        $admin->syncRoles($role);

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $log = $this->createActivity($server, $admin);

        $response = $this->actingAs($user)->getJson($this->link($server, '/activity'));

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
        $response->assertJsonMissing(['id' => sha1((string) $log->id)]);
    }

    /**
     * Test that activity from a root admin is hidden from the server's activity
     * log when the hide admin activity option is enabled.
     */
    public function test_root_admin_activity_is_hidden_when_enabled(): void
    {
        config()->set('activity.hide_admin_activity', true);

        [$user, $server] = $this->generateTestAccount();

        /** @var User $admin */
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($server, $admin);

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * Test that activity from the server owner, a subuser (even one holding a role),
     * and the system is still shown when the hide admin activity option is enabled.
     */
    public function test_member_and_system_activity_is_shown_when_enabled(): void
    {
        config()->set('activity.hide_admin_activity', true);

        [$subuser, $server] = $this->generateTestAccount([SubuserPermission::ActivityRead]);
        /** @var Role $role */
        $role = Role::factory()->create(['name' => 'Support', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::findOrCreate('view server', 'web'));
        $subuser->syncRoles($role);

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($server, $server->user);
        $this->createActivity($server, $subuser);
        $this->createActivity($server, null);

        $this->actingAs($server->user)
            ->getJson($this->link($server, '/activity'))
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    /**
     * Test that admin activity is shown when the hide admin activity option is disabled.
     */
    public function test_admin_activity_is_shown_when_disabled(): void
    {
        config()->set('activity.hide_admin_activity', false);

        [$user, $server] = $this->generateTestAccount();

        /** @var User $admin */
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($server, $admin);

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    /**
     * Test that the actor of a log entry is described without the admin and two-factor
     * state of the account, which is only reported to the account itself.
     */
    public function test_actor_include_does_not_expose_admin_or_2fa_state(): void
    {
        config()->set('activity.hide_admin_activity', false);

        [$user, $server] = $this->generateTestAccount();

        /** @var User $admin */
        $admin = User::factory()->create(['mfa_app_secret' => 'JBSWY3DPEHPK3PXP']);
        $admin->syncRoles(Role::getRootAdmin());

        // As a subuser of the server, the actor is described in full rather than only named.
        Subuser::query()->create(['user_id' => $admin->id, 'server_id' => $server->id, 'permissions' => [SubuserPermission::ActivityRead->value]]);

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($server, $admin);

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?include=actor'))
            ->assertOk()
            ->assertJsonPath('data.0.attributes.relationships.actor.attributes.email', $admin->email)
            ->assertJsonMissingPath('data.0.attributes.relationships.actor.attributes.admin')
            ->assertJsonMissingPath('data.0.attributes.relationships.actor.attributes.root_admin')
            ->assertJsonMissingPath('data.0.attributes.relationships.actor.attributes.2fa_enabled');
    }

    /**
     * Test that an actor who is neither the owner nor a subuser of the server is only
     * named by username, like on the server's Activity page, unless the viewer is an admin.
     */
    public function test_actor_include_only_names_non_member_actors(): void
    {
        config()->set('activity.hide_admin_activity', false);

        [$user, $server] = $this->generateTestAccount();

        /** @var User $admin */
        $admin = User::factory()->create();
        $admin->syncRoles(Role::getRootAdmin());

        ActivityLog::query()->delete();

        $this->createActivity($server, $admin);

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?include=actor'))
            ->assertOk()
            ->assertJsonPath('data.0.attributes.relationships.actor.attributes', ['username' => $admin->username]);

        // Admins see the full actor, also when they are not the actor themselves.
        /** @var User $otherAdmin */
        $otherAdmin = User::factory()->create();
        $otherAdmin->syncRoles(Role::getRootAdmin());

        $this->actingAs($otherAdmin)
            ->getJson($this->link($server, '/activity?include=actor'))
            ->assertOk()
            ->assertJsonPath('data.0.attributes.relationships.actor.attributes.email', $admin->email);
    }

    /**
     * Test that the owner and subusers of the server are described in full as actors.
     */
    public function test_actor_include_describes_server_members(): void
    {
        [$subuser, $server] = $this->generateTestAccount([SubuserPermission::ActivityRead]);
        $owner = $server->user;

        ActivityLog::query()->delete();

        $this->createActivity($server, $owner);

        $this->actingAs($subuser)
            ->getJson($this->link($server, '/activity?include=actor'))
            ->assertOk()
            ->assertJsonPath('data.0.attributes.relationships.actor.attributes.email', $owner->email);
    }

    /**
     * Admin audit rows attach the server as subject but must stay out of its feed.
     */
    public function test_admin_audit_activity_is_never_shown(): void
    {
        [$user, $server] = $this->generateTestAccount();

        ActivityLog::query()->delete();

        $this->createActivity($server, null, 'audit:server.update');

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * Test that only the activity of the requested server is returned, with and without a filter.
     */
    public function test_activity_of_another_server_is_not_returned(): void
    {
        [$user, $server] = $this->generateTestAccount();
        [, $otherServer] = $this->generateTestAccount();

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $log = $this->createActivity($server, $user);
        $this->createActivity($otherServer, $user);
        $this->createActivity($otherServer, null, 'server:backup.start');

        foreach (['/activity', '/activity?filter[event]=file', '/activity?filter[event]=file,backup'] as $uri) {
            $this->actingAs($user)
                ->getJson($this->link($server, $uri))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.attributes.id', sha1((string) $log->id));
        }
    }

    /**
     * Test that the event filter accepts a handful of values, comma separated or as an array,
     * and rejects a request passing more of them than the limit instead of running the query.
     */
    public function test_event_filter_values_are_limited(): void
    {
        [$user, $server] = $this->generateTestAccount();

        // Building the fixtures above is audited; only count what this test logs.
        ActivityLog::query()->delete();

        $this->createActivity($server, $user, 'server:file.read');
        $this->createActivity($server, $user, 'server:backup.start');
        $this->createActivity($server, $user, 'server:power.start');

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?filter[event]=file'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?filter[event]=file,backup'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $allowed = array_fill(0, LimitedPartialFilter::MAX_VALUES, 'file');

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?filter[event]=' . implode(',', $allowed)))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $tooMany = [...$allowed, 'backup'];

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?filter[event]=' . implode(',', $tooMany)))
            ->assertBadRequest();

        $this->actingAs($user)
            ->getJson($this->link($server, '/activity?' . http_build_query(['filter' => ['event' => $tooMany]])))
            ->assertBadRequest();
    }

    private function createActivity(Server $server, ?User $actor, string $event = 'server:file.read'): ActivityLog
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

        $log->subjects()->create([
            'subject_id' => $server->id,
            'subject_type' => $server->getMorphClass(),
        ]);

        return $log;
    }
}
