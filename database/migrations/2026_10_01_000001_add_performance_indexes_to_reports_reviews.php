<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // reports polymorphic and status lookup indexes
        Schema::table('reports', function (Blueprint $table) {
            if (!$this->indexExists('reports', 'reports_reportable_lookup_index')) {
                $table->index(['reportable_type', 'reportable_id'], 'reports_reportable_lookup_index');
            }
            if (!$this->indexExists('reports', 'reports_status_created_index')) {
                $table->index(['status', 'created_at'], 'reports_status_created_index');
            }
            if (!$this->indexExists('reports', 'reports_reporter_id_index')) {
                $table->index('reporter_id', 'reports_reporter_id_index');
            }
        });

        // reviews lookups for worker/employer profiles and application duplicates
        Schema::table('reviews', function (Blueprint $table) {
            if (!$this->indexExists('reviews', 'reviews_reviewee_created_index')) {
                $table->index(['reviewee_id', 'created_at'], 'reviews_reviewee_created_index');
            }
            if (!$this->indexExists('reviews', 'reviews_reviewer_id_index')) {
                $table->index('reviewer_id', 'reviews_reviewer_id_index');
            }
        });

        // conversations participant lookups
        Schema::table('conversations', function (Blueprint $table) {
            if (!$this->indexExists('conversations', 'conversations_participants_index')) {
                $table->index(['employer_id', 'worker_id'], 'conversations_participants_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropIndex('reports_reportable_lookup_index');
            $table->dropIndex('reports_status_created_index');
            $table->dropIndex('reports_reporter_id_index');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex('reviews_reviewee_created_index');
            $table->dropIndex('reviews_reviewer_id_index');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_participants_index');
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
