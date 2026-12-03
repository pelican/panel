<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each step checks whether it already ran, so a migration that failed halfway can be run again.
        if (!Schema::hasColumn('roles', 'restricted_to_nodes')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->boolean('restricted_to_nodes')->default(false);
            });
        }

        // A role that already lost all of its nodes cannot be told apart from one that never had any.
        DB::table('roles')
            ->whereIn('id', DB::table('node_role')->select('role_id'))
            ->update(['restricted_to_nodes' => true]);
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('restricted_to_nodes');
        });
    }
};
