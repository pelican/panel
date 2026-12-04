<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('language')->default('en')->change();
        });
    }

    public function down(): void
    {
        // No rollback: shrinking the column to 5 characters could truncate existing values.
    }
};
