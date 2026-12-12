<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\ActivityLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ArchiveAuditLogs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sikap:archive-logs 
                            {--days=90 : Prune and archive logs older than this number of days} 
                            {--dry-run : Preview records that would be archived without modifying data}
                            {--export : Save archived logs to local disk storage before deletion}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Archive and purge historical activity/audit logs older than a threshold';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $days = (int) ($this->option('days') ?: 90);
        $isDryRun = (bool) $this->option('dry-run');
        $shouldExport = (bool) $this->option('export');
        $cutoff = Carbon::now()->subDays($days);

        $this->info("Scanning activity logs older than {$days} days (cutoff: {$cutoff->toIso8601String()})...");

        $query = ActivityLog::where('created_at', '<', $cutoff);
        $count = $query->count();

        if ($count === 0) {
            $this->info("No audit logs found older than {$days} days.");
            return 0;
        }

        $this->warn("Found {$count} audit log record(s) eligible for archival.");

        if ($isDryRun) {
            $this->line("<comment>[DRY RUN]</comment> {$count} records would be processed. No modifications made.");
            return 0;
        }

        // Export to storage if requested or default for safe record keeping
        if ($shouldExport) {
            $this->info("Exporting records to storage archive...");
            $filename = 'audit_archives/audit_log_' . now()->format('Y_m_d_His') . '.json';
            
            $records = $query->with('admin:id,name,email')->get();
            Storage::disk('local')->put($filename, $records->toJson(JSON_PRETTY_PRINT));
            
            $this->info("Archived records saved to: storage/app/{$filename}");
            Log::info("Audit logs exported to archive file {$filename}", ['record_count' => $count]);
        }

        // Delete the records in chunks to prevent transaction lock issues
        $deleted = 0;
        ActivityLog::where('created_at', '<', $cutoff)->chunkById(500, function ($chunk) use (&$deleted) {
            $ids = $chunk->pluck('id')->toArray();
            ActivityLog::whereIn('id', $ids)->delete();
            $deleted += count($ids);
        });

        $this->info("Successfully purged {$deleted} old audit log record(s).");
        Log::info("Audit logs pruned", ['count' => $deleted, 'days_threshold' => $days]);

        return 0;
    }
}
