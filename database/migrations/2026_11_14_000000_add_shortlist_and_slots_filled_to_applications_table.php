<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            if (!Schema::hasColumn('applications', 'shortlisted_at')) {
                $table->timestamp('shortlisted_at')->nullable()->after('status');
            }
            if (!Schema::hasColumn('applications', 'slots_filled_notified_at')) {
                $table->timestamp('slots_filled_notified_at')->nullable()->after('responded_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $drop = [];
            if (Schema::hasColumn('applications', 'shortlisted_at')) {
                $drop[] = 'shortlisted_at';
            }
            if (Schema::hasColumn('applications', 'slots_filled_notified_at')) {
                $drop[] = 'slots_filled_notified_at';
            }
            if (!empty($drop)) {
                $table->dropColumn($drop);
            }
        });
    }
};
