<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ($this->alreadyCreated()) {
            return;
        }

        // Not recorded yet, so a table left here is from an earlier run that failed halfway.
        Schema::dropIfExists('network_interfaces');

        Schema::create('network_interfaces', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('node_id');
            $table->unsignedInteger('server_id')->nullable();
            $table->string('network');
            $table->string('ipv4_address')->nullable();
            $table->string('ipv6_address')->nullable();
            $table->string('notes', 256)->nullable();
            $table->timestamps();

            $table->unique(['node_id', 'network', 'ipv4_address']);
            $table->unique(['node_id', 'network', 'ipv6_address']);
            $table->unique(['server_id', 'network']);
            $table->index(['server_id', 'node_id']);

            $table->foreign('node_id')->references('id')->on('nodes')->cascadeOnDelete();
            $table->foreign('server_id')->references('id')->on('servers')->nullOnDelete();
        });
    }

    /**
     * Whether the table already exists with every column, index and foreign key this
     * migration creates, so an earlier run got all the way through and its rows can stay.
     */
    private function alreadyCreated(): bool
    {
        if (!Schema::hasTable('network_interfaces')) {
            return false;
        }

        return Schema::hasColumns('network_interfaces', [
            'id', 'node_id', 'server_id', 'network', 'ipv4_address', 'ipv6_address', 'notes', 'created_at', 'updated_at',
        ])
            && Schema::hasIndex('network_interfaces', ['node_id', 'network', 'ipv4_address'], 'unique')
            && Schema::hasIndex('network_interfaces', ['node_id', 'network', 'ipv6_address'], 'unique')
            && Schema::hasIndex('network_interfaces', ['server_id', 'network'], 'unique')
            && Schema::hasIndex('network_interfaces', ['server_id', 'node_id'])
            && Schema::hasForeignKey('network_interfaces', ['node_id'])
            && Schema::hasForeignKey('network_interfaces', ['server_id']);
    }

    public function down(): void
    {
        Schema::dropIfExists('network_interfaces');
    }
};
