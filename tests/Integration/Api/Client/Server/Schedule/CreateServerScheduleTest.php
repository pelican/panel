<?php

namespace App\Tests\Integration\Api\Client\Server\Schedule;

use App\Enums\SubuserPermission;
use App\Models\Schedule;
use App\Models\Subuser;
use App\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;

class CreateServerScheduleTest extends ClientApiIntegrationTestCase
{
    /**
     * Test that a schedule can be created for the server.
     */
    #[DataProvider('permissionsDataProvider')]
    public function test_schedule_can_be_created_for_server(array $permissions): void
    {
        [$user, $server] = $this->generateTestAccount($permissions);

        $response = $this->actingAs($user)->postJson("/api/client/servers/$server->uuid/schedules", [
            'name' => 'Test Schedule',
            'is_active' => false,
            'minute' => '0',
            'hour' => '*/2',
            'day_of_week' => '2',
            'month' => '1',
            'day_of_month' => '*',
        ]);

        $response->assertOk();

        $this->assertNotNull($id = $response->json('attributes.id'));

        /** @var Schedule $schedule */
        $schedule = Schedule::query()->findOrFail($id);
        $this->assertFalse($schedule->is_active);
        $this->assertFalse($schedule->is_processing);
        $this->assertSame('0', $schedule->cron_minute);
        $this->assertSame('*/2', $schedule->cron_hour);
        $this->assertSame('2', $schedule->cron_day_of_week);
        $this->assertSame('1', $schedule->cron_month);
        $this->assertSame('*', $schedule->cron_day_of_month);
        $this->assertSame('Test Schedule', $schedule->name);
        $this->assertSame('UTC', $schedule->timezone);

        $this->assertJsonTransformedWith($response->json('attributes'), $schedule);
        $response->assertJsonCount(0, 'attributes.relationships.tasks.data');
    }

    /**
     * Test that the cron of a new schedule is evaluated in the given timezone.
     */
    public function test_schedule_can_be_created_with_timezone(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $data = [
            'name' => 'Test Schedule',
            'minute' => '0',
            'hour' => '5',
            'day_of_month' => '*',
            'month' => '*',
            'day_of_week' => '*',
        ];

        $response = $this->actingAs($user)
            ->postJson("/api/client/servers/$server->uuid/schedules", array_merge($data, ['timezone' => 'America/New_York']))
            ->assertOk()
            ->assertJsonPath('attributes.timezone', 'America/New_York');

        /** @var Schedule $schedule */
        $schedule = Schedule::query()->findOrFail($response->json('attributes.id'));
        $this->assertSame('America/New_York', $schedule->timezone);
        $this->assertSame('05:00', $schedule->next_run_at->timezone('America/New_York')->format('H:i'));

        $this->actingAs($user)
            ->postJson("/api/client/servers/$server->uuid/schedules", array_merge($data, ['timezone' => 'Not/AZone']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.meta.source_field', 'timezone');
    }

    /**
     * Test that the validation rules for scheduling work as expected.
     */
    public function test_schedule_validation_rules(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $response = $this->actingAs($user)->postJson("/api/client/servers/$server->uuid/schedules", []);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
        foreach (['name', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week'] as $i => $field) {
            $response->assertJsonPath("errors.$i.code", 'ValidationException');
            $response->assertJsonPath("errors.$i.meta.rule", 'required');
            $response->assertJsonPath("errors.$i.meta.source_field", $field);
        }

        $this->actingAs($user)
            ->postJson("/api/client/servers/$server->uuid/schedules", [
                'name' => 'Testing',
                'is_active' => 'no',
                'only_when_online' => 'false',
                'minute' => '*',
                'hour' => '*',
                'day_of_month' => '*',
                'month' => '*',
                'day_of_week' => '*',
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonPath('errors.0.meta.rule', 'boolean');
    }

    /**
     * Test that a subuser without required permissions cannot create a schedule.
     */
    public function test_subuser_cannot_create_schedule_without_permissions(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleUpdate]);

        $this->actingAs($user)
            ->postJson("/api/client/servers/$server->uuid/schedules", [])
            ->assertForbidden();
    }

    /**
     * Test that the requests of a subuser that is not allowed to create schedules do not
     * use up the creation limit that everyone else on the server shares.
     */
    public function test_subuser_without_permissions_cannot_use_up_the_shared_limit(): void
    {
        config()->set('http.rate_limit.default', 2);

        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleRead]);

        $this->actingAs($user)->postJson("/api/client/servers/$server->uuid/schedules", [])->assertForbidden();
        $this->actingAs($user)->postJson("/api/client/servers/$server->uuid/schedules", [])->assertForbidden();
        $this->actingAs($user)->postJson("/api/client/servers/$server->uuid/schedules", [])->assertTooManyRequests();

        // Everyone that is allowed to create schedules still shares one limit for the server.
        [$other] = $this->generateTestAccount();
        Subuser::factory()->create(['server_id' => $server->id, 'user_id' => $other->id, 'permissions' => [SubuserPermission::ScheduleCreate->value]]);

        $this->actingAs($server->user)->postJson("/api/client/servers/$server->uuid/schedules", [])->assertUnprocessable();
        $this->actingAs($other)->postJson("/api/client/servers/$server->uuid/schedules", [])->assertUnprocessable();
        $this->actingAs($server->user)->postJson("/api/client/servers/$server->uuid/schedules", [])->assertTooManyRequests();
    }

    public static function permissionsDataProvider(): array
    {
        return [[[]], [[SubuserPermission::ScheduleCreate]]];
    }
}
