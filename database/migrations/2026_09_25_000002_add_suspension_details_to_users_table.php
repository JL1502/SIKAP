<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'suspended_until')) {
                $table->timestamp('suspended_until')->nullable()->after('is_suspended');
            }
            if (!Schema::hasColumn('users', 'is_permanently_banned')) {
                $table->boolean('is_permanently_banned')->default(false)->after('suspended_until');
            }
            if (!Schema::hasColumn('users', 'suspension_reason')) {
                $table->string('suspension_reason', 500)->nullable()->after('is_permanently_banned');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'suspended_until')) {
                $table->dropColumn(['suspended_until', 'is_permanently_banned', 'suspension_reason']);
            }
        });
    }
};
