<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * System-generated (auto-moderator) records have no human actor, so
 * activity_logs.admin_id and reports.reporter_id must accept NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('activity_logs', 'admin_id')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('admin_id')->nullable()->change();
            });
        }

        if (Schema::hasColumn('reports', 'reporter_id')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->unsignedBigInteger('reporter_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Intentionally left nullable; reverting would break existing system records.
    }
};
