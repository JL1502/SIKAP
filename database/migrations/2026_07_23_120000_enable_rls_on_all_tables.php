<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Only run on PostgreSQL — pg_tables does not exist on SQLite
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");

        foreach ($tables as $table) {
            $tableName = $table->tablename;
            if ($tableName === 'migrations') {
                continue;
            }
            DB::statement("ALTER TABLE \"{$tableName}\" ENABLE ROW LEVEL SECURITY;");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");

        foreach ($tables as $table) {
            $tableName = $table->tablename;
            if ($tableName === 'migrations') {
                continue;
            }
            DB::statement("ALTER TABLE \"{$tableName}\" DISABLE ROW LEVEL SECURITY;");
        }
    }
};
