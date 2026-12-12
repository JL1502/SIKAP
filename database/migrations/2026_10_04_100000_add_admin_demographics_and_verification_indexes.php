<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // users composite indexes for demographic aggregations & role/status filtering
        Schema::table('users', function (Blueprint $table) {
            if (!$this->indexExists('users', 'users_municipality_barangay_index')) {
                $table->index(['municipality', 'barangay'], 'users_municipality_barangay_index');
            }
            if (!$this->indexExists('users', 'users_role_verification_created_index')) {
                $table->index(['role', 'verification_status', 'created_at'], 'users_role_verification_created_index');
            }
            if (!$this->indexExists('users', 'users_role_registration_created_index')) {
                $table->index(['role', 'registration_status', 'created_at'], 'users_role_registration_created_index');
            }
        });

        // reports status & created_at composite index
        Schema::table('reports', function (Blueprint $table) {
            if (!$this->indexExists('reports', 'reports_status_created_index')) {
                $table->index(['status', 'created_at'], 'reports_status_created_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if ($this->indexExists('users', 'users_municipality_barangay_index')) {
                $table->dropIndex('users_municipality_barangay_index');
            }
            if ($this->indexExists('users', 'users_role_verification_created_index')) {
                $table->dropIndex('users_role_verification_created_index');
            }
            if ($this->indexExists('users', 'users_role_registration_created_index')) {
                $table->dropIndex('users_role_registration_created_index');
            }
        });

        Schema::table('reports', function (Blueprint $table) {
            if ($this->indexExists('reports', 'reports_status_created_index')) {
                $table->dropIndex('reports_status_created_index');
            }
        });
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $indexes = Schema::getIndexes($table);
        foreach ($indexes as $index) {
            if ($index['name'] === $indexName) {
                return true;
            }
        }
        return false;
    }
};
