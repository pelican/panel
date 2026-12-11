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
        // Each step checks whether it already ran, so a migration that failed halfway can be run again.
        $this->addPrimary('backup_host_node', ['node_id']);
        $this->addPrimary('node_role', ['node_id', 'role_id']);
        $this->addPrimary('sessions', ['id']);

        if ($this->hasPrimary('password_resets')) {
            return;
        }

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

        $this->addPrimary('password_resets', ['email']);
    }

    public function down(): void
    {
        foreach (['backup_host_node', 'node_role', 'sessions', 'password_resets'] as $name) {
            if ($this->hasPrimary($name)) {
                Schema::table($name, fn (Blueprint $table) => $table->dropPrimary());
            }
        }
    }

    /** @param  string[]  $columns */
    private function addPrimary(string $table, array $columns): void
    {
        if ($this->hasPrimary($table)) {
            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->primary($columns));
    }

    private function hasPrimary(string $table): bool
    {
        return collect(Schema::getIndexes($table))->contains('primary', true);
    }
};
