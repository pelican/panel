<?php

namespace App\Tests\Integration\Services\Schedules;

use App\Enums\SubuserPermission;
use App\Exceptions\Http\HttpForbiddenException;
use App\Exceptions\Service\InvalidFileUploadException;
use App\Models\Schedule;
use App\Models\Task;
use App\Services\Schedules\Sharing\ScheduleImporterService;
use App\Tests\Integration\IntegrationTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

class ScheduleImporterServiceTest extends IntegrationTestCase
{
    /**
     * Test that a schedule and its tasks are imported when the user has the required permissions.
     */
    public function test_schedule_is_imported(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate, SubuserPermission::ControlConsole]);

        $schedule = $this->getService()->fromFile($this->makeFile('command', 'say Test'), $server, $user);

        $this->assertSame($server->id, $schedule->server_id);
        $this->assertSame(1, $schedule->tasks()->count());
    }

    /**
     * Test that a schedule containing a task the user does not have permission for is not imported.
     */
    public function test_schedule_with_forbidden_task_is_not_imported(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate]);

        try {
            $this->getService()->fromFile($this->makeFile('command', 'op attacker'), $server, $user);
            $this->fail('Expected an HttpForbiddenException to be thrown.');
        } catch (HttpForbiddenException) {
        }

        $this->assertSame(0, Schedule::query()->where('server_id', $server->id)->count());
        $this->assertSame(0, Task::query()->count());
    }

    /**
     * Test that a schedule containing an unknown task action is not imported.
     */
    public function test_schedule_with_unknown_task_action_is_not_imported(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->expectException(InvalidFileUploadException::class);

        $this->getService()->fromFile($this->makeFile('hodor', 'test'), $server, $user);
    }

    /**
     * Test that a schedule containing a task with a non-string payload is not imported.
     */
    public function test_schedule_with_invalid_payload_is_not_imported(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate, SubuserPermission::ControlConsole]);

        try {
            $this->getService()->fromFile($this->makeFile('command', ['say Test']), $server, $user);
            $this->fail('Expected an InvalidFileUploadException to be thrown.');
        } catch (InvalidFileUploadException) {
        }

        $this->assertSame(0, Schedule::query()->where('server_id', $server->id)->count());
        $this->assertSame(0, Task::query()->count());
    }

    /**
     * Test that a schedule is imported from a public link.
     */
    public function test_schedule_is_imported_from_public_url(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate, SubuserPermission::ControlConsole]);

        Http::fake(['https://93.184.215.14/schedule-test.json' => Http::response($this->makeJson('command', 'say Test'))]);

        $schedule = $this->getService()->fromUrl('https://93.184.215.14/schedule-test.json', $server, $user);

        $this->assertSame($server->id, $schedule->server_id);
        $this->assertSame(1, $schedule->tasks()->count());
    }

    /**
     * Test that links to the Panel's own network are not requested.
     */
    public function test_schedule_is_not_imported_from_internal_url(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate]);

        Http::fake();

        foreach (['http://127.0.0.1:9123/probe?x=.json', 'http://100.64.0.10/schedule.json', 'http://10.0.0.5/schedule.json', 'http://[::1]/schedule.json'] as $url) {
            try {
                $this->getService()->fromUrl($url, $server, $user);
                $this->fail("Expected an InvalidFileUploadException to be thrown for $url.");
            } catch (InvalidFileUploadException) {
            }
        }

        Http::assertNothingSent();
        $this->assertSame(0, Schedule::query()->where('server_id', $server->id)->count());
    }

    /**
     * Test that a redirect to the Panel's own network is not followed.
     */
    public function test_schedule_import_does_not_follow_redirect_to_internal_url(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate]);

        Http::fake([
            'https://93.184.215.14/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1:9123/after-redirect']),
            '*' => Http::response($this->makeJson('command', 'say Test')),
        ]);

        try {
            $this->getService()->fromUrl('https://93.184.215.14/redirect.json', $server, $user);
            $this->fail('Expected an InvalidFileUploadException to be thrown.');
        } catch (InvalidFileUploadException) {
        }

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '127.0.0.1'));
        $this->assertSame(0, Schedule::query()->where('server_id', $server->id)->count());
    }

    /**
     * Test that a schedule file larger than the limit is not imported.
     */
    public function test_schedule_is_not_imported_from_oversized_url(): void
    {
        [$user, $server] = $this->generateTestAccount([SubuserPermission::ScheduleCreate]);

        Http::fake(['*' => Http::response(str_repeat(' ', ScheduleImporterService::MAX_DOWNLOAD_BYTES + 10))]);

        $this->expectException(InvalidFileUploadException::class);

        $this->getService()->fromUrl('https://93.184.215.14/schedule-big.json', $server, $user);
    }

    private function makeFile(string $action, mixed $payload): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('schedule.json', $this->makeJson($action, $payload));
    }

    private function makeJson(string $action, mixed $payload): string
    {
        return json_encode([
            'name' => 'Test',
            'is_active' => true,
            'only_when_online' => false,
            'tasks' => [
                ['sequence_id' => 1, 'action' => $action, 'payload' => $payload, 'time_offset' => 0, 'continue_on_failure' => false],
            ],
        ]);
    }

    private function getService(): ScheduleImporterService
    {
        return $this->app->make(ScheduleImporterService::class);
    }
}
