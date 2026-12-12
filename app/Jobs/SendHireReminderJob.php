<?php

namespace App\Jobs;

use App\Models\Application;
use App\Services\ExpoPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendHireReminderJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Application $application
    ) {}

    public function handle(ExpoPushService $expoPushService): void
    {
        $app = $this->application->loadMissing(['job.employer', 'worker']);

        // Only remind if still awaiting worker action
        if ($app->status !== 'employer_confirmed') {
            return;
        }

        $jobTitle = $app->job?->title ?? 'Job';
        $employerName = $app->job?->employer?->name ?? 'Employer';

        // 1. Send push notification & in-app database notification to Worker
        if ($app->worker) {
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
                $expoPushService->sendToUser(
                    $app->worker,
                    'Action Required: Confirm Your Hire',
                    "{$employerName} confirmed your hire for \"{$jobTitle}\". Please confirm or decline your offer.",
                    [
                        'type' => 'hire_offer_reminder',
                        'application_id' => (int) $app->id,
                        'job_id' => (int) $app->job_post_id,
                    ]
                );
            }
        }
    }
}

