<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each column is checked first, so a migration that failed halfway can be run again.
        Schema::table('nodes', function (Blueprint $table) {
            if (!Schema::hasColumn('nodes', 'last_heartbeat_at')) {
                $table->timestamp('last_heartbeat_at')->nullable();
            }
            if (!Schema::hasColumn('nodes', 'last_heartbeat_ip')) {
                $table->string('last_heartbeat_ip', 45)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropColumn(['last_heartbeat_at', 'last_heartbeat_ip']);
        });
    }
};
