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
        // 1. Deduplicate any existing duplicate reviews (keep the latest ID per application and reviewer)
        \Illuminate\Support\Facades\DB::statement("
            DELETE FROM reviews
            WHERE id NOT IN (
                SELECT MAX(id)
                FROM reviews
                GROUP BY application_id, reviewer_id
            )
        ");

        // 2. Enforce database-level unique constraint
        Schema::table('reviews', function (Blueprint $table) {
            $table->unique(['application_id', 'reviewer_id'], 'reviews_app_reviewer_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique('reviews_app_reviewer_unique');
        });
    }
};
