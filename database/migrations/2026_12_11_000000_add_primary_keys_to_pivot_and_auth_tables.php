<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clustered MySQL setups (Galera, group replication) need a primary key on every table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_host_node', function (Blueprint $table) {
            $table->primary('node_id');
        });

        Schema::table('node_role', function (Blueprint $table) {
            $table->primary(['node_id', 'role_id']);
        });

        Schema::table('sessions', function (Blueprint $table) {
            $table->primary('id');
        });

        // Only the newest token per email is ever valid, so older duplicates can go.
        $duplicates = DB::table('password_resets')
            ->select('email')
            ->groupBy('email')
            ->havingRaw('count(*) > 1')
            ->pluck('email');

        foreach ($duplicates as $email) {
            $newest = DB::table('password_resets')->where('email', $email)->max('created_at');

            DB::table('password_resets')->where('email', $email)->where('created_at', '<', $newest)->delete();

            // Tokens created in the same second can't be told apart, so those have to be requested again.
            if (DB::table('password_resets')->where('email', $email)->count() > 1) {
                DB::table('password_resets')->where('email', $email)->delete();
            }
        }

        Schema::table('password_resets', function (Blueprint $table) {
            $table->primary('email');
        });
    }

    public function down(): void
    {
        foreach (['backup_host_node', 'node_role', 'sessions', 'password_resets'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropPrimary());
        }
    }
};
