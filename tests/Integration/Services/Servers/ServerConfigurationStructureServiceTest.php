<?php

namespace App\Tests\Integration\Services\Servers;

use App\Services\Servers\ServerConfigurationStructureService;
use App\Tests\Integration\IntegrationTestCase;
use Illuminate\Support\Facades\Storage;

class ServerConfigurationStructureServiceTest extends IntegrationTestCase
{
    private const ICON_LABEL = 'net.unraid.docker.icon';

    public function test_icon_is_sent_as_container_label(): void
    {
        Storage::fake('public');

        $server = $this->createServerModel(['docker_labels' => ['proxy.auth' => 'user:hash']]);
        $service = $this->app->make(ServerConfigurationStructureService::class);

        $this->assertSame(['proxy.auth' => 'user:hash'], $service->handle($server)['labels']);

        $server->egg->writeIcon('png', 'egg');
        $this->assertSame($server->egg->icon, $service->handle($server)['labels'][self::ICON_LABEL]);

        $server->writeIcon('png', 'server');
        $this->assertSame(['proxy.auth' => 'user:hash', self::ICON_LABEL => $server->icon], $service->handle($server)['labels']);

        // A label that was set for the server is kept.
        $server->docker_labels = [self::ICON_LABEL => 'https://example.com/icon.png'];
        $this->assertSame([self::ICON_LABEL => 'https://example.com/icon.png'], $service->handle($server)['labels']);
    }

    public function test_labels_are_left_out_without_icon(): void
    {
        Storage::fake('public');

        $server = $this->createServerModel(['docker_labels' => []]);

        $this->assertArrayNotHasKey('labels', $this->app->make(ServerConfigurationStructureService::class)->handle($server));
    }
}
