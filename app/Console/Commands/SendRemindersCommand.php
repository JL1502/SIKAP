<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Application;
use App\Jobs\SendHireReminderJob;
use App\Jobs\SendRatingReminderJob;
use Carbon\Carbon;

class SendRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sikap:send-reminders
                            {--dry-run : Preview reminders that would be sent without dispatching}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send automated reminders for pending hire offers and 7-day rating windows';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $isDryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();

        $this->info("Scanning pending reminders as of {$now->toIso8601String()}...");

        // 1. Pending Hire Offers (Worker action required, stage 3)
        // Remind worker if 24 hours have passed since employer confirmed
        $pendingOffers = Application::where('status', 'employer_confirmed')
            ->where('updated_at', '<=', $now->copy()->subHours(24))
            ->with(['job.employer', 'worker'])
            ->get();

        $hireCount = 0;
        foreach ($pendingOffers as $app) {
            if (!$app->worker) {
                continue;
            }
            $alreadyReminded = $app->worker->notifications()
                ->get(['data'])
                ->contains(function ($notification) use ($app) {
                    $data = is_array($notification->data)
                        ? $notification->data
                        : (json_decode((string) $notification->data, true) ?: []);

                    return ($data['type'] ?? null) === 'hire_offer_reminder'
                        && (int) ($data['application_id'] ?? 0) === (int) $app->id;
                });

            if (!$alreadyReminded) {
                $hireCount++;
                if (!$isDryRun) {
                    dispatch_sync(new SendHireReminderJob($app));
                }
            }
        }
        $this->info("Processed {$hireCount} pending hire offer reminder(s).");

        // 2. Rating Reminders (Stage 4, completed applications with active rating window)
        $completedApps = Application::where('status', 'completed')
            ->whereHas('job', function ($query) use ($now) {
                $query->whereNotNull('rating_window_expires_at')
                    ->where('rating_window_expires_at', '>', $now);
            })
            ->with(['job.employer', 'worker'])
            ->get();

        $standardRatingCount = 0;
        $finalRatingCount = 0;

        foreach ($completedApps as $app) {
            $windowExpiresAt = $app->job->rating_window_expires_at;

            // Check if final warning (expires within 24 hours)
            if ($windowExpiresAt && $windowExpiresAt <= $now->copy()->addHours(24)) {
                $finalRatingCount++;
                if (!$isDryRun) {
                    dispatch_sync(new SendRatingReminderJob($app, true));
                }
            } elseif ($app->updated_at <= $now->copy()->subHours(24)) {
                // Standard 24h follow-up
                $standardRatingCount++;
                if (!$isDryRun) {
                    dispatch_sync(new SendRatingReminderJob($app, false));
                }
            }
        }

        $this->info("Processed {$standardRatingCount} 24h rating reminder(s) and {$finalRatingCount} final rating expiration warning(s).");

        return Command::SUCCESS;
    }
}
