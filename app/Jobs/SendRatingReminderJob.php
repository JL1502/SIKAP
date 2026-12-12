<?php

namespace App\Jobs;

use App\Models\Application;
use App\Models\Review;
use App\Services\ExpoPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendRatingReminderJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Application $application,
        public bool $isFinalWarning = false
    ) {}

    public function handle(ExpoPushService $expoPushService): void
    {
        $app = $this->application->loadMissing(['job.employer', 'worker']);

        // Check if rating window is still open
        if ($app->job->rating_window_expires_at && $app->job->rating_window_expires_at <= now()) {
            return;
        }

        $reminderTypeSuffix = $this->isFinalWarning ? '_final' : '_standard';

        // Remind Worker if not yet reviewed
        $workerReviewed = Review::where('application_id', $app->id)
            ->where('reviewer_id', $app->worker_id)
            ->exists();

        if (!$workerReviewed && $app->worker) {
            $alreadyRemindedWorker = $app->worker->notifications()
                ->get(['data'])
                ->contains(function ($notification) use ($app) {
                    $data = is_array($notification->data)
                        ? $notification->data
                        : (json_decode((string) $notification->data, true) ?: []);

                    return ($data['type'] ?? null) === 'rate_employer_reminder'
                        && (int) ($data['application_id'] ?? 0) === (int) $app->id
                        && (bool) ($data['is_final_warning'] ?? false) === $this->isFinalWarning;
                });

            if (!$alreadyRemindedWorker) {
                $title = $this->isFinalWarning
                    ? 'Urgent: 24 Hours Left to Rate Employer'
                    : 'Reminder: Rate Your Employer';

                $body = $this->isFinalWarning
                    ? "The 7-day rating window for \"{$app->job->title}\" closes in 24 hours. Rate {$app->job->employer?->name} before it expires!"
                    : "Don't forget to rate {$app->job->employer?->name} for \"{$app->job->title}\". Your feedback builds a trusted community.";

                $expoPushService->sendToUser(
                    $app->worker,
                    $title,
                    $body,
                    [
                        'type' => 'rate_employer_reminder',
                        'application_id' => (int) $app->id,
                        'job_id' => (int) $app->job_post_id,
                        'is_final_warning' => $this->isFinalWarning,
                    ]
                );
            }
        }

        // Remind Employer if not yet reviewed
        $employerReviewed = Review::where('application_id', $app->id)
            ->where('reviewer_id', $app->job->employer_id)
            ->exists();

        if (!$employerReviewed && $app->job->employer) {
            $alreadyRemindedEmployer = $app->job->employer->notifications()
                ->get(['data'])
                ->contains(function ($notification) use ($app) {
                    $data = is_array($notification->data)
                        ? $notification->data
                        : (json_decode((string) $notification->data, true) ?: []);

                    return ($data['type'] ?? null) === 'rate_worker_reminder'
                        && (int) ($data['application_id'] ?? 0) === (int) $app->id
                        && (bool) ($data['is_final_warning'] ?? false) === $this->isFinalWarning;
                });

            if (!$alreadyRemindedEmployer) {
                $title = $this->isFinalWarning
                    ? 'Urgent: 24 Hours Left to Rate Worker'
                    : 'Reminder: Rate Your Worker';

                $body = $this->isFinalWarning
                    ? "The 7-day rating window for \"{$app->job->title}\" closes in 24 hours. Submit your review for {$app->worker?->name} before it expires!"
                    : "Don't forget to submit a review for {$app->worker?->name} for \"{$app->job->title}\".";

                $expoPushService->sendToUser(
                    $app->job->employer,
                    $title,
                    $body,
                    [
                        'type' => 'rate_worker_reminder',
                        'application_id' => (int) $app->id,
                        'job_id' => (int) $app->job_post_id,
                        'is_final_warning' => $this->isFinalWarning,
                    ]
                );
            }
        }
    }
}
