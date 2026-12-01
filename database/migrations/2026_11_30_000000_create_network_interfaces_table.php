<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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

    public function down(): void
    {
        Schema::dropIfExists('network_interfaces');
    }
};
