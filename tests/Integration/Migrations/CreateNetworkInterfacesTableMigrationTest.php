<?php

namespace App\Tests\Integration\Migrations;

use App\Models\NetworkInterface;
use App\Tests\Integration\IntegrationTestCase;
use Illuminate\Support\Facades\Schema;

class CreateNetworkInterfacesTableMigrationTest extends IntegrationTestCase
{
    /**
     * A retry after a run that got all the way through must not drop what it created,
     * or interfaces already sitting on servers would vanish.
     */
    public function test_a_complete_table_keeps_its_rows_when_the_migration_runs_again(): void
    {
        $server = $this->createServerModel();
        $interface = NetworkInterface::factory()->forServer($server)->create(['ipv4_address' => '10.27.0.40']);

        $this->runMigration();

        $this->assertSame($interface->id, NetworkInterface::query()->where('ipv4_address', '10.27.0.40')->value('id'));
        $this->assertSame($server->id, $interface->refresh()->server_id);
    }

    /**
     * A run that died partway leaves a table missing pieces, so it is rebuilt rather than
     * left unusable.
     */
    public function test_a_half_built_table_is_rebuilt(): void
    {
        $server = $this->createServerModel();
        NetworkInterface::factory()->forServer($server)->create();

        Schema::table('network_interfaces', fn ($table) => $table->dropColumn('notes'));
        Schema::table('network_interfaces', fn ($table) => $table->dropUnique(['server_id', 'network']));

        $this->assertFalse(Schema::hasColumn('network_interfaces', 'notes'));

        $this->runMigration();

        $this->assertTrue(Schema::hasColumn('network_interfaces', 'notes'));
        $this->assertTrue(Schema::hasIndex('network_interfaces', ['server_id', 'network'], 'unique'));
    }

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_11_30_000000_create_network_interfaces_table.php');

        $migration->up();
    }
}
