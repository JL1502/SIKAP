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
        Schema::table('job_posts', function (Blueprint $table) {
            $table->json('categories')->nullable()->after('description');
            $table->integer('duration')->nullable()->after('municipality');
            $table->string('duration_unit')->nullable()->after('duration');
            $table->json('photos')->nullable()->after('status');
            $table->string('video_url')->nullable()->after('photos');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('job_posts', function (Blueprint $table) {
            $table->dropColumn(['categories', 'duration', 'duration_unit', 'photos', 'video_url']);
        });
    }
};
