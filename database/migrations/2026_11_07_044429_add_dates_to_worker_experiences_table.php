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
        Schema::table('worker_experiences', function (Blueprint $table) {
            $table->string('start_date', 50)->nullable()->after('duration');
            $table->string('end_date', 50)->nullable()->after('start_date');
            $table->boolean('is_current')->default(false)->after('end_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('worker_experiences', function (Blueprint $table) {
            $table->dropColumn(['start_date', 'end_date', 'is_current']);
        });
    }
};
