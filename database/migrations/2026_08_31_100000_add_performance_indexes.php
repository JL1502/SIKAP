<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // job_reactions composite index
        Schema::table('job_reactions', function (Blueprint $table) {
            if (!$this->indexExists('job_reactions', 'job_reactions_user_job_type_index')) {
                $table->index(['user_id', 'job_post_id', 'type'], 'job_reactions_user_job_type_index');
            }
        });

        // applications composite index
        Schema::table('applications', function (Blueprint $table) {
            if (!$this->indexExists('applications', 'applications_worker_status_index')) {
                $table->index(['worker_id', 'status'], 'applications_worker_status_index');
            }
        });

        // job_posts composite indexes
        Schema::table('job_posts', function (Blueprint $table) {
            if (!$this->indexExists('job_posts', 'job_posts_status_created_index')) {
                $table->index(['status', 'created_at'], 'job_posts_status_created_index');
            }
            if (!$this->indexExists('job_posts', 'job_posts_employer_id_index')) {
                $table->index('employer_id', 'job_posts_employer_id_index');
            }
        });

        // notifications index
        Schema::table('notifications', function (Blueprint $table) {
            if (!$this->indexExists('notifications', 'notifications_notifiable_read_index')) {
                $table->index(['notifiable_id', 'read_at'], 'notifications_notifiable_read_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('job_reactions', function (Blueprint $table) {
            $table->dropIndex('job_reactions_user_job_type_index');
        });
        Schema::table('applications', function (Blueprint $table) {
            $table->dropIndex('applications_worker_status_index');
        });
        Schema::table('job_posts', function (Blueprint $table) {
            $table->dropIndex('job_posts_status_created_index');
            $table->dropIndex('job_posts_employer_id_index');
        });
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_notifiable_read_index');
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
