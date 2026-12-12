<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worker_profiles', function (Blueprint $table) {
            if (!Schema::hasColumn('worker_profiles', 'custom_skills')) {
                $table->json('custom_skills')->nullable()->after('reputation_score');
            }
        });
    }

    public function down(): void
    {
        Schema::table('worker_profiles', function (Blueprint $table) {
            if (Schema::hasColumn('worker_profiles', 'custom_skills')) {
                $table->dropColumn('custom_skills');
            }
        });
    }
};
