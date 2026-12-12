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
            $table->dateTime('schedule_date')->nullable()->after('duration_type');
            $table->string('exact_location')->nullable()->after('municipality');
            $table->string('tools_required')->nullable()->after('description');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->date('date_of_birth')->nullable()->after('phone');
            $table->string('emergency_contact_name')->nullable()->after('date_of_birth');
            $table->string('emergency_contact_phone')->nullable()->after('emergency_contact_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('job_posts', function (Blueprint $table) {
            $table->dropColumn(['schedule_date', 'exact_location', 'tools_required']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['date_of_birth', 'emergency_contact_name', 'emergency_contact_phone']);
        });
    }
};
