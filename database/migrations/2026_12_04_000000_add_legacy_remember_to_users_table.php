<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Checked first, so a migration that failed halfway can be run again.
        if (!Schema::hasColumn('users', 'legacy_remember')) {
            Schema::table('users', function (Blueprint $table) {
                // Set while this user may still hold a remember-me cookie from before device tracking.
                $table->boolean('legacy_remember')->default(false);
            });
        }

        // Users who never had a remember token can't hold a remember-me cookie.
        DB::table('users')->whereNotNull('remember_token')->update(['legacy_remember' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('legacy_remember');
        });
    }
};
