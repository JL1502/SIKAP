<?php

/**
 * ============================================================================
 * Application & Hiring Pipeline Domain Service (ApplicationService.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Encapsulates the core state machine for SIKAP's job application and hiring
 *     lifecycle, coordinating database transactions, row-level slot locking,
 *     in-app chat action cards, push notifications, and SMS alerts.
 *
 * (b) Key Business Rules Enforced — 4-Stage Progressive Data Disclosure:
 *     To protect both Worker and Employer privacy under the Data Privacy Act of 2012
 *     (RA 10173), sensitive personal and contact data is revealed progressively as
 *     mutual trust is established across 4 stages:
 *     - Stage 1 (`pending` — Initial Application):
 *       Worker applies to an open job (`slots` available, max 50 applicants/job, no self-apply).
 *       Employer sees only the worker's public profile, skills, experiences, and cover note.
 *       Phone numbers, references, and emergency contacts remain hidden (`contact_revealed = false`,
 *       `references_revealed = false`).
 *     - Stage 2 (`pending_negotiation` — Shortlist / Job Request):
 *       Employer shortlists the worker (`sendJobRequest`). This unlocks worker character references
 *       (`references_revealed = true`, while `contact_revealed` remains `false` until Stage 4), creates
 *       an in-app `Conversation` with a `job_request` action card, and sends an SMS via Semaphore.
 *     - Stage 3 (`employer_confirmed` — Confirm Hire & Pessimistic Slot Lock):
 *       Employer confirms the hire with a `final_agreed_price`. Uses `lockForUpdate()` inside a
 *       `DB::transaction` to prevent race conditions when checking `accepted_count < slots`,
 *       stamps `slot_locked_at`, schedules a 24-hour `SendHireReminderJob`, and posts
 *       `accept_or_reject` / `cancel_hire` action cards in chat.
 *     - Stage 4 (`accepted` -> `completed` — Worker Acceptance & Emergency Contact Unlock):
 *       Worker accepts the offer (`acceptOffer`). When `accepted_count >= slots`, the job
 *       automatically transitions to `closed_in_progress`. Full contact and emergency contact
 *       details are unlocked (`worker_contact_reveal` card), and active job controls
 *       (`mark_complete`, `flag_offline`) are injected. Upon `markJobComplete`, a 7-day
 *       mutual rating window (`rating_window_expires_at = now()->addDays(7)`) opens.
 *
 * (c) Data Flow:
 *     Controller Action -> `ApplicationService` Guard Checks & `DB::transaction` (`lockForUpdate`)
 *     -> `Application` & `JobPost` State Updates -> `MessageService` (System Messages & Action Cards)
 *     + `ExpoPushService` + `SemaphoreService` + Queued Reminder Jobs (`SendHireReminderJob`,
 *     `SendRatingReminderJob`) -> `AnalyticsService::clearCache()`.
 * ============================================================================
 */

namespace App\Services;

use App\Models\Application;
use App\Models\JobPost;
use App\Models\User;
use App\Jobs\SendHireReminderJob;
use App\Jobs\SendRatingReminderJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\SemaphoreService;
use App\Services\ExpoPushService;
use App\Services\MessageService;

class ApplicationService
{
    protected SemaphoreService $semaphoreService;
    protected ExpoPushService $expoPushService;
    protected MessageService $messageService;

    public function __construct(SemaphoreService $semaphoreService, ExpoPushService $expoPushService, MessageService $messageService)
    {
        $this->semaphoreService = $semaphoreService;
        $this->expoPushService = $expoPushService;
        $this->messageService = $messageService;
    }

    /**
     * Stage 1 of Progressive Data Disclosure (`pending`):
     * Submits a worker's application after verifying job openness, slot availability,
     * anti-self-application, 50-applicant cap, and duplicate-application guards.
     */
    /**
     * Find any active ('accepted') hired job for this worker whose scheduled date range
     * overlaps with $targetJob (strict 1 active hired job per overlapping calendar day).
     * Completed, cancelled, or withdrawn jobs are excluded so finishing early immediately
     * frees up remaining dates.
     */
    protected function findScheduleConflict(int $workerId, JobPost $targetJob, ?int $excludeApplicationId = null): ?JobPost
    {
        if (!$targetJob->schedule_date) {
            return null;
        }

        $targetStart = $targetJob->schedule_date->copy()->startOfDay();
        $targetEnd = $targetJob->getExpectedEndDate() ?? $targetStart;

        $activeApps = Application::query()
            ->where('worker_id', $workerId)
            ->where('status', 'accepted')
            ->when($excludeApplicationId, fn($q) => $q->where('id', '!=', $excludeApplicationId))
            ->with('job')
            ->get();

        foreach ($activeApps as $existingApp) {
            $existingJob = $existingApp->job;
            if (
                !$existingJob ||
                $existingJob->trashed() ||
                !$existingJob->schedule_date ||
                in_array($existingJob->status, ['completed', 'cancelled', 'archived', 'suspended'])
            ) {
                continue;
            }

            $existingStart = $existingJob->schedule_date->copy()->startOfDay();
            $existingEnd = $existingJob->getExpectedEndDate() ?? $existingStart;

            if ($targetStart->lte($existingEnd) && $targetEnd->gte($existingStart)) {
                return $existingJob;
            }
        }

        return null;
    }

    protected function assertNoScheduleConflict(int $workerId, JobPost $targetJob, ?int $excludeApplicationId = null): void
    {
        $conflictJob = $this->findScheduleConflict($workerId, $targetJob, $excludeApplicationId);
        if (!$conflictJob) {
            return;
        }

        $startDay = $conflictJob->schedule_date->copy()->startOfDay();
        $endDay = $conflictJob->getExpectedEndDate() ?? $startDay;
        $startStr = $startDay->format('M j, Y');
        $endStr = $endDay->format('M j, Y');

        $message = $startDay->equalTo($endDay)
            ? "Schedule conflict: you are already hired for \"{$conflictJob->title}\" on {$startStr}. Finish that job first before taking another job on the same date."
            : "Schedule conflict: you are already hired for \"{$conflictJob->title}\" ({$startStr} – {$endStr}). Finish that job first before taking an overlapping job.";

        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'message' => $message,
            'code' => 'schedule_conflict',
            'conflicting_job_id' => $conflictJob->id,
            'conflicting_job_title' => $conflictJob->title,
            'conflict_start_date' => $startDay->toDateString(),
            'conflict_end_date' => $endDay->toDateString(),
        ], 422));
    }

    public function apply(User $worker, JobPost $job, ?string $coverNote): Application
    {
        // Guard: job->status === 'open'
        if ($job->status !== 'open') {
            abort(422, 'Job is no longer accepting applications.', []);
        }

        // Guard: check if all slots are already filled
        if ($job->accepted_count >= $job->slots) {
            abort(422, 'All slots for this job have already been filled.', []);
        }

        // Guard: cannot apply to own job post
        if ($job->employer_id === $worker->id) {
            abort(422, 'You cannot apply to your own job post.', []);
        }

        // Guard: applications count < 50
        if ($job->applications()->count() >= 50) {
            abort(422, 'Application limit reached.', []);
        }

        // Guard: no duplicate active application
        if ($job->applications()
            ->where('worker_id', $worker->id)
            ->whereNotIn('status', ['withdrawn', 'rejected'])
            ->exists()) {
            abort(422, 'Already applied to this job.', []);
        }

        // Guard: prevent double-booking against an already-accepted job on overlapping dates
        $this->assertNoScheduleConflict($worker->id, $job);

        $application = Application::query()->create([
            'job_post_id' => $job->id,
            'worker_id' => $worker->id,
            'cover_note' => $coverNote,
            'status' => 'pending',
            'applied_at' => now()
        ]);

        $this->expoPushService->sendToUser(
            $job->employer,
            'New Application',
            "{$worker->name} has applied for {$job->title}.",
            [
                'application_id' => $application->id,
                'job_id'         => $job->id,
                'worker_name'    => $worker->name,
                'job_title'      => $job->title,
            ]
        );

        return $application;
    }

    /**
     * Stage 2 of Progressive Data Disclosure (`pending_negotiation` — Job Request / Shortlist):
     * Unlocks worker character references (`references_revealed = true`),
     * initializes the in-app `Conversation` with a `job_request` card, and dispatches SMS/Push notifications.
     */
    public function sendJobRequest(Application $app): void
    {
        // Guard: app->status === 'pending'
        if ($app->status !== 'pending') {
            abort(422, 'Invalid application status for job request.', []);
        }

        $app->update([
            'status' => 'pending_negotiation',
            'references_revealed' => true,
            'shortlisted_at' => now(),
        ]);

        $conversation = $this->messageService->createConversation($app);

        // SMS to worker: Stage 2 template
        $message = "SIKAP: {$app->job->employer->name} has shortlisted your application for [{$app->job->title}]. Open the app to discuss details and negotiate terms.";
        $this->semaphoreService->send((string)$app->worker->phone, (string)$message, null);
        $this->expoPushService->sendToUser(
            $app->worker, 
            'Application Shortlisted', 
            $message,
            [
                'application_id'  => $app->id,
                'job_id'          => $app->job_post_id,
                'conversation_id' => $conversation->id,
            ]
        );
    }

    /**
     * Stage 3 of Progressive Data Disclosure (`employer_confirmed` — Confirm Hire & Slot Lock):
     * Acquires a pessimistic row-level lock (`lockForUpdate()`) on the `JobPost` inside a DB transaction
     * to prevent over-hiring beyond `job->slots`, records `final_agreed_price` and `slot_locked_at`,
     * schedules a 24-hour `SendHireReminderJob`, and injects `accept_or_reject` / `cancel_hire` chat cards.
     */
    public function confirmHire(Application $app, float $price): void
    {
        // Guard: app->status === 'pending_negotiation'
        if ($app->status !== 'pending_negotiation') {
            abort(422, 'Invalid application status for hire confirmation.', []);
        }

        DB::transaction(function () use ($app, $price) {
            // Lock the job for update
            $job = JobPost::query()->lockForUpdate()->findOrFail($app->job_post_id);

            // Check job->accepted_count < job->slots
            if ($job->accepted_count >= $job->slots || in_array($job->status, ['closed_in_progress', 'filled', 'completed', 'cancelled'])) {
                abort(422, 'All slots for this job have already been filled.', []);
            }

            $app->update([
                'status' => 'employer_confirmed',
                'final_agreed_price' => $price,
                'slot_locked_at' => now(),
                'employer_confirmed_at' => now()
            ]);
        });

        // Dispatch reminder job (safe dispatch so queue failures never break API)
        try {
            SendHireReminderJob::dispatch($app)->delay(now()->addHours(24));
        } catch (\Throwable $e) {
            Log::warning('SendHireReminderJob dispatch failed: ' . $e->getMessage());
        }

        $conversation = $app->conversation;
        if (!$conversation) {
            $conversation = $this->messageService->createConversation($app);
        }

        $this->expoPushService->sendToUser(
            $app->worker,
            'Hire Confirmed',
            "Your hire for {$app->job->title} has been confirmed. Please accept the offer.",
            [
                'application_id'  => $app->id,
                'job_id'          => $app->job_post_id,
                'conversation_id' => $conversation?->id,
            ]
        );

        if ($conversation) {
            $user = auth()->user() ?? $app->job->employer;
            // Resolve the job_request or confirm_hire card with the price
            $confirmCard = $conversation->messages()
                ->whereIn('card_type', ['job_request', 'confirm_hire'])
                ->where('card_resolved', false)
                ->first();
            if ($confirmCard && $user) {
                $this->messageService->resolveCard($confirmCard, $user, [
                    'price' => $price,
                    'final_agreed_price' => $price,
                ]);
            }
            
            // Insert system message
            $this->messageService->insertSystemMessage($conversation, 'Offer confirmed at ₱' . number_format($price, 2) . '. Waiting for worker to accept.');
            
            // Insert accept/reject card for worker
            $this->messageService->insertActionCard($conversation, 'accept_or_reject', [
                'application_id'     => $app->id,
                'job_id'             => $app->job_post_id,
                'job_title'          => $app->job?->title,
                'price'              => $price,
                'final_agreed_price' => $price,
                'compensation'       => $app->job?->compensation ? (float) $app->job->compensation : null,
                'rate_unit'          => $app->job?->rate_unit,
                'duration'           => $app->job?->duration,
                'duration_unit'      => $app->job?->duration_unit,
            ]);

            // Insert cancel_hire card for employer
            $this->messageService->insertActionCard($conversation, 'cancel_hire', [
                'application_id'     => $app->id,
                'job_id'             => $app->job_post_id,
                'price'              => $price,
                'compensation'       => $app->job?->compensation ? (float) $app->job->compensation : null,
                'rate_unit'          => $app->job?->rate_unit,
                'duration'           => $app->job?->duration,
                'duration_unit'      => $app->job?->duration_unit,
            ]);
        }
    }

    /**
     * Stage 4 of Progressive Data Disclosure (`accepted` — Offer Acceptance & Full Contact Unlock):
     * Transitions the application to `accepted`, auto-transitions the `JobPost` to `closed_in_progress`
     * once `accepted_count >= slots`, unlocks emergency contact details (`worker_contact_reveal`),
     * and inserts active execution cards (`mark_complete`, `flag_offline`).
     */
    public function acceptOffer(Application $app): void
    {
        // Guard: app->status === 'employer_confirmed'
        if ($app->status !== 'employer_confirmed') {
            abort(422, 'Invalid application status for offer acceptance.', []);
        }

        DB::transaction(function () use ($app) {
            $job = JobPost::query()->lockForUpdate()->findOrFail($app->job_post_id);
            $otherFilledCount = $job->applications()
                ->where('id', '!=', $app->id)
                ->whereIn('status', ['employer_confirmed', 'accepted', 'completed'])
                ->count();

            if ($otherFilledCount >= $job->slots || in_array($job->status, ['filled', 'completed', 'cancelled', 'suspended']) || $job->trashed()) {
                abort(422, 'All available slots for this job have already been filled.', []);
            }

            // Guard: prevent accepting a second job that overlaps an already-accepted job
            $this->assertNoScheduleConflict((int) $app->worker_id, $job, (int) $app->id);

            $app->update([
                'status' => 'accepted',
                'contact_revealed' => true,
                'responded_at' => now()
            ]);

            // Sync slot counts and update status (open -> closed_in_progress if all slots filled)
            $job->syncSlotCounts();
            Log::info("Job {$job->id} status synced to {$job->status}. Accepted: {$job->accepted_count}, Slots: {$job->slots}", []);
        });

        $syncedJob = JobPost::find($app->job_post_id);
        if ($syncedJob) {
            $this->handleSlotsFilled($syncedJob);
        }

        $this->expoPushService->sendToUser(
            $app->job->employer,
            'Offer Accepted',
            "{$app->worker->name} has accepted the offer for {$app->job->title}.",
            ['application_id' => $app->id, 'job_id' => $app->job_post_id]
        );

        $conversation = $app->conversation;
        if (!$conversation) {
            $conversation = $this->messageService->createConversation($app);
        }
        if ($conversation) {
            $user = auth()->user() ?? $app->worker;
            $acceptCard = $conversation->messages()->where('card_type', 'accept_or_reject')->first();
            if ($acceptCard && $user) {
                $this->messageService->resolveCard($acceptCard, $user, [
                    'price' => $app->final_agreed_price,
                    'final_agreed_price' => $app->final_agreed_price,
                ]);
            }

            $conversation->messages()->where('card_type', 'cancel_hire')->delete();
            
            $this->messageService->insertSystemMessage(
                $conversation,
                "🎉 You are hired! The job is officially in progress. Work hard, stay safe, and communicate here.",
                [
                    'system_event' => 'worker_hired',
                    'worker_name'  => (string) $app->worker->name,
                ]
            );
            
            // Cards for active job
            $this->messageService->insertActionCard($conversation, 'mark_complete', [
                'application_id'     => $app->id,
                'job_id'             => $app->job_post_id,
                'job_title'          => (string) $app->job->title,
                'worker_name'        => (string) $app->worker->name,
                'employer_name'      => (string) ($app->job->employer?->name ?? 'Employer'),
                'final_agreed_price' => $app->final_agreed_price,
            ]);
            $this->messageService->insertActionCard($conversation, 'flag_offline', [
                'application_id'     => $app->id,
                'job_id'             => $app->job_post_id,
                'job_title'          => (string) $app->job->title,
                'worker_name'        => (string) $app->worker->name,
                'employer_name'      => (string) ($app->job->employer?->name ?? 'Employer'),
                'is_flagged'         => false,
                'final_agreed_price' => $app->final_agreed_price,
            ]);
            $this->messageService->insertActionCard($conversation, 'worker_contact_reveal', [
                'worker_id'   => $app->worker_id,
                'worker_name' => $app->worker->name,
                'phone'       => $app->worker->phone,
            ]);
        }
    }

    public function rejectOffer(Application $app): void
    {
        // Guard: app->status === 'employer_confirmed'
        if ($app->status !== 'employer_confirmed') {
            abort(422, 'Invalid application status for offer rejection.', []);
        }

        $oldPrice = $app->final_agreed_price;

        DB::transaction(function () use ($app) {
            $app->update([
                'status' => 'pending_negotiation',
                'final_agreed_price' => null,
                'slot_locked_at' => null,
                'employer_confirmed_at' => null,
                'responded_at' => now(),
            ]);
        });

        // SMS to employer: Worker declined rate
        $priceText = $oldPrice ? ' of ₱' . number_format($oldPrice, 2) : '';
        $message = "SIKAP: Worker {$app->worker->name} declined the proposed rate{$priceText} for [{$app->job->title}]. You can renegotiate and send a new offer.";
        $this->semaphoreService->send((string)$app->job->employer->phone, (string)$message, null);
        $this->expoPushService->sendToUser(
            $app->job->employer, 
            'Offer Rate Declined', 
            $message,
            ['application_id' => $app->id, 'job_id' => $app->job_post_id]
        );

        $conversation = $app->conversation;
        if ($conversation) {
            $user = auth()->user() ?? $app->worker;
            $conversation->messages()
                ->where('card_resolved', false)
                ->whereNotNull('card_type')
                ->get()
                ->each(fn($card) => $this->messageService->resolveCard($card, $user));

            $this->messageService->insertSystemMessage(
                $conversation,
                "Worker {$app->worker->name} declined the proposed rate{$priceText}. The conversation remains open so you may continue discussing and send a revised offer."
            );

            // Re-insert confirm_hire card for employer to submit a revised offer
            $this->messageService->insertActionCard($conversation, 'confirm_hire', [
                'application_id' => $app->id,
                'job_title'      => $app->job->title,
            ]);
        }
    }

    public function withdraw(Application $app): void
    {
        // Guard: app->status === 'pending'
        if ($app->status !== 'pending') {
            abort(422, 'Can only withdraw a pending application.', []);
        }
        $app->update(['status' => 'withdrawn']);

        $conversation = $app->conversation;
        if ($conversation) {
            $user = auth()->user() ?? $app->worker;
            $conversation->messages()
                ->where('card_resolved', false)
                ->whereNotNull('card_type')
                ->get()
                ->each(fn($card) => $this->messageService->resolveCard($card, $user));

            $this->messageService->lockConversation($conversation, 'Application withdrawn. This conversation has been closed.');
        }
    }

    public function declineApplicant(Application $app): void
    {
        DB::transaction(function () use ($app) {
            $app->update([
                'status' => 'rejected',
                'contact_revealed' => false,
                'references_revealed' => false,
                'responded_at' => now(),
            ]);
        });

        $conversation = $app->conversation;
        if ($conversation) {
            $user = auth()->user() ?? $app->job->employer;
            $conversation->messages()
                ->where('card_resolved', false)
                ->whereNotNull('card_type')
                ->get()
                ->each(fn($card) => $this->messageService->resolveCard($card, $user));

            $this->messageService->lockConversation($conversation, 'The employer has decided not to proceed with this application. This conversation has been closed.');
        }

        $this->expoPushService->sendToUser(
            $app->worker,
            'Application Update',
            "Thank you for applying to {$app->job->title}. Keep your spirits up! New opportunities in Bulan are posted every day — check them out on SIKAP.",
            [
                'application_id' => $app->id,
                'job_id' => $app->job_post_id,
                'type' => 'application_declined'
            ]
        );
    }

    public function cancelHire(Application $app): void
    {
        // Guard: app->status in [employer_confirmed, pending_negotiation, accepted]
        if (!in_array($app->status, ['employer_confirmed', 'pending_negotiation', 'accepted'])) {
            abort(422, 'Cannot cancel hire at this stage.', []);
        }

        DB::transaction(function () use ($app) {
            $app->update([
                'status' => 'rejected',
                'responded_at' => now()
            ]);
        });

        // SMS to worker: Employer Cancelled template
        $message = "SIKAP: Your hire for [{$app->job->title}] has been cancelled by the employer.";
        $this->semaphoreService->send((string)$app->worker->phone, (string)$message, null);
        $this->expoPushService->sendToUser(
            $app->worker, 
            'Hire Cancelled', 
            $message,
            ['application_id' => $app->id, 'job_id' => $app->job_post_id]
        );

        $conversation = $app->conversation;
        if ($conversation) {
            $user = auth()->user() ?? $app->job->employer;
            $conversation->messages()
                ->where('card_resolved', false)
                ->whereNotNull('card_type')
                ->get()
                ->each(fn($card) => $this->messageService->resolveCard($card, $user));

            $this->messageService->lockConversation($conversation, 'This hire was cancelled. This conversation has been closed.');
        }
    }

    /**
     * Enforce tiered completion timing rules:
     * 1. Before scheduled start date -> block completion (direct employer to Cancel Hire).
     * 2. Multi-day job before expected end date -> require an explicit early_completion_reason
     *    ('finished_early', 'mutual_agreement', or 'terminated') for audit transparency.
     */
    protected function validateCompletionTiming(JobPost $job, ?string $earlyReason = null, ?string $earlyNote = null): ?string
    {
        $eligibility = $job->getCompletionEligibility();

        if ($eligibility['before_start']) {
            $startFormatted = $job->schedule_date
                ? $job->schedule_date->format('M j, Y')
                : $eligibility['schedule_date'];

            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => "This job is scheduled to start on {$startFormatted} and cannot be marked complete yet. Use Cancel Hire if the job was called off.",
                'code' => 'job_not_started',
                'schedule_date' => $eligibility['schedule_date'],
            ], 422));
        }

        if ($eligibility['is_early']) {
            $allowedReasons = [
                'finished_early' => 'Work finished ahead of schedule',
                'mutual_agreement' => 'Mutual agreement to end early',
                'terminated' => 'Ended early / terminated',
            ];

            if (!$earlyReason || !isset($allowedReasons[$earlyReason])) {
                $endDate = $job->getExpectedEndDate();
                $endFormatted = $endDate ? $endDate->format('M j, Y') : $eligibility['expected_end_date'];

                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => "This multi-day job is scheduled until {$endFormatted}. Please select a reason for ending it early.",
                    'code' => 'early_completion_reason_required',
                    'expected_end_date' => $eligibility['expected_end_date'],
                ], 422));
            }

            $label = $allowedReasons[$earlyReason];
            if ($earlyNote && trim($earlyNote) !== '') {
                $label .= ' — ' . trim($earlyNote);
            }
            return $label;
        }

        return null;
    }

    public function markJobComplete(JobPost $job, ?string $earlyReason = null, ?string $earlyNote = null): void
    {
        // 1. If already completed, return early (idempotent)
        if ($job->status === 'completed') {
            return;
        }

        // 2. A job is considered in progress and eligible to be marked complete if:
        //    a) Its status is 'closed_in_progress' or 'in_progress', OR
        //    b) It has active hired/accepted applications (e.g. multi-slot job where slots aren't all filled yet, or status remained open)
        $hasAcceptedApplications = $job->applications()
            ->whereIn('status', ['accepted', 'completed'])
            ->exists();
        $isInProgressStatus = in_array($job->status, ['closed_in_progress', 'in_progress']);

        if (!$isInProgressStatus && !$hasAcceptedApplications) {
            abort(422, 'Job must be in progress to be marked complete.', []);
        }

        $earlyReasonSummary = $this->validateCompletionTiming($job, $earlyReason, $earlyNote);

        $job->update([
            'status' => 'completed',
            'rating_window_expires_at' => now()->addDays(7)
        ]);

        if ($earlyReasonSummary) {
            try {
                \App\Models\ActivityLog::create([
                    'admin_id' => $job->employer_id,
                    'action' => $earlyReason === 'terminated' ? 'job_ended_early_terminated' : 'job_completed_early',
                    'description' => "Job \"{$job->title}\" was ended before its scheduled end date. Reason: {$earlyReasonSummary}.",
                    'target_id' => $job->id,
                    'target_type' => JobPost::class,
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('ActivityLog failed on early markJobComplete: ' . $e->getMessage());
            }
        }

        // Find all accepted applications to complete and notify
        $acceptedApplications = $job->applications()->where('status', 'accepted')->with('worker')->get();

        foreach ($acceptedApplications as $application) {
            $application->update(['status' => 'completed']);

            // 1. Notify Worker to rate the employer
            if ($application->worker) {
                $this->expoPushService->sendToUser(
                    $application->worker,
                    'Rate Your Employer',
                    "\"{$job->title}\" is marked complete! Please rate {$job->employer?->name} to help the community.",
                    [
                        'type' => 'rate_employer_reminder',
                        'application_id' => (int) $application->id,
                        'job_id' => (int) $job->id,
                    ]
                );
            }

            // 2. Notify Employer to rate the worker
            if ($job->employer) {
                $workerName = $application->worker?->name ?: 'your worker';
                $this->expoPushService->sendToUser(
                    $job->employer,
                    'Rate Your Worker',
                    "\"{$job->title}\" is complete. Please submit a review for {$workerName}.",
                    [
                        'type' => 'rate_worker_reminder',
                        'application_id' => (int) $application->id,
                        'job_id' => (int) $job->id,
                    ]
                );
            }

            // 3. Queue follow-up reminder in 24 hours if unrated
            try {
                SendRatingReminderJob::dispatch($application)->delay(now()->addHours(24));
            } catch (\Throwable $e) {
                Log::warning('SendRatingReminderJob dispatch failed: ' . $e->getMessage());
            }

            // Resolve any open flag_offline or mark_complete action cards for this conversation
            $conversation = $application->conversation;
            if (!$conversation) {
                $conversation = $this->messageService->createConversation($application);
            }
            if ($conversation) {
                $user = auth()->user() ?? $job->employer;
                if ($user) {
                    $conversation->messages()
                        ->whereIn('card_type', ['flag_offline', 'mark_complete'])
                        ->where('card_resolved', false)
                        ->get()
                        ->each(fn($card) => $this->messageService->resolveCard($card, $user));
                }

                $this->messageService->insertSystemMessage(
                    $conversation,
                    "Job marked as complete! The contract is fulfilled. You can now submit your review and rating."
                );
            }
        }

        // Auto-close any remaining non-hired applications for this completed job
        $job->applications()
            ->whereIn('status', ['pending', 'shortlisted', 'employer_requested', 'pending_negotiation', 'employer_confirmed'])
            ->update([
                'status' => 'rejected',
                'responded_at' => now(),
            ]);

        AnalyticsService::clearCache();
    }

    /**
     * Marks a single worker's application as completed (`status = 'completed'`)
     * without prematurely closing the overall `JobPost` when other slots remain
     * open, shortlisted, offered, or actively in progress.
     *
     * Only transitions the parent `JobPost` to `completed` once all `job->slots`
     * have reached `completed`.
     */
    public function completeApplication(Application $application, ?string $earlyReason = null, ?string $earlyNote = null): void
    {
        // 1. Idempotency guard: if already completed, return early without side effects
        if ($application->status === 'completed') {
            return;
        }

        if ($application->status !== 'accepted') {
            abort(422, 'Application must be accepted to be marked complete.', []);
        }

        $job = $application->job;
        if (!$job) {
            abort(422, 'Job post not found for this application.', []);
        }

        $earlyReasonSummary = $this->validateCompletionTiming($job, $earlyReason, $earlyNote);

        DB::transaction(function () use ($application, $job) {
            $lockedJob = JobPost::query()->lockForUpdate()->findOrFail($job->id);

            $application->update(['status' => 'completed']);

            // Open or extend the 7-day rating window so this completed worker can be reviewed immediately
            $lockedJob->rating_window_expires_at = now()->addDays(7);
            $lockedJob->saveQuietly();
            $lockedJob->syncSlotCounts();

            // Only mark the whole job completed when every slot on the job has reached 'completed'
            $completedCount = $lockedJob->applications()->where('status', 'completed')->count();
            $totalSlots = (int) ($lockedJob->slots ?? 1);

            if ($completedCount >= $totalSlots) {
                $lockedJob->update([
                    'status' => 'completed',
                    'rating_window_expires_at' => now()->addDays(7),
                ]);

                $lockedJob->applications()
                    ->whereIn('status', ['pending', 'shortlisted', 'employer_requested', 'pending_negotiation', 'employer_confirmed'])
                    ->update([
                        'status' => 'rejected',
                        'responded_at' => now(),
                    ]);
            }
        });

        $job->refresh();
        $application->loadMissing('worker');

        if ($earlyReasonSummary) {
            try {
                \App\Models\ActivityLog::create([
                    'admin_id' => $job->employer_id,
                    'action' => $earlyReason === 'terminated' ? 'job_ended_early_terminated' : 'job_completed_early',
                    'description' => "Application #{$application->id} for \"{$job->title}\" was ended before its scheduled end date. Reason: {$earlyReasonSummary}.",
                    'target_id' => $application->id,
                    'target_type' => Application::class,
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('ActivityLog failed on early completeApplication: ' . $e->getMessage());
            }
        }

        // 1. Notify Worker to rate the employer
        if ($application->worker) {
            $this->expoPushService->sendToUser(
                $application->worker,
                'Rate Your Employer',
                "\"{$job->title}\" is marked complete! Please rate {$job->employer?->name} to help the community.",
                [
                    'type' => 'rate_employer_reminder',
                    'application_id' => (int) $application->id,
                    'job_id' => (int) $job->id,
                ]
            );
        }

        // 2. Notify Employer to rate the worker
        if ($job->employer) {
            $workerName = $application->worker?->name ?: 'your worker';
            $this->expoPushService->sendToUser(
                $job->employer,
                'Rate Your Worker',
                "\"{$job->title}\" is complete. Please submit a review for {$workerName}.",
                [
                    'type' => 'rate_worker_reminder',
                    'application_id' => (int) $application->id,
                    'job_id' => (int) $job->id,
                ]
            );
        }

        // 3. Queue follow-up reminder in 24 hours if unrated
        try {
            SendRatingReminderJob::dispatch($application)->delay(now()->addHours(24));
        } catch (\Throwable $e) {
            Log::warning('SendRatingReminderJob dispatch failed: ' . $e->getMessage());
        }

        // Resolve any open flag_offline or mark_complete action cards for this worker's conversation
        $conversation = $application->conversation;
        if (!$conversation) {
            $conversation = $this->messageService->createConversation($application);
        }
        if ($conversation) {
            $user = auth()->user() ?? $job->employer;
            if ($user) {
                $conversation->messages()
                    ->whereIn('card_type', ['flag_offline', 'mark_complete'])
                    ->where('card_resolved', false)
                    ->get()
                    ->each(fn($card) => $this->messageService->resolveCard($card, $user));
            }

            $this->messageService->insertSystemMessage(
                $conversation,
                "Job marked as complete! The contract is fulfilled. You can now submit your review and rating."
            );
        }

        AnalyticsService::clearCache();
    }

    public function flagOffline(Application $app): void
    {
        // Guard: app->status === 'accepted'
        if ($app->status !== 'accepted') {
            abort(422, 'Application must be accepted to flag as completed offline.', []);
        }

        // Keep job in closed_in_progress until employer confirms completion
        $job = $app->job;

        // Notify Employer that worker has completed the work
        if ($job->employer) {
            $this->expoPushService->sendToUser(
                $job->employer,
                'Work Finished by Worker',
                "\"{$app->worker->name}\" flagged \"{$job->title}\" as finished. Please confirm and rate the worker.",
                [
                    'type' => 'job_flagged_offline',
                    'application_id' => (int) $app->id,
                    'job_id' => (int) $job->id,
                ]
            );
        }

        $conversation = $app->conversation;
        if ($conversation) {
            $user = auth()->user() ?? $app->worker;
            // Delete mark_complete cards so "Mark Job as Complete" disappears from employer's view
            $conversation->messages()
                ->where('card_type', 'mark_complete')
                ->delete();

            // Resolve any previous un-resolved flag_offline cards
            $conversation->messages()
                ->where('card_type', 'flag_offline')
                ->where('card_resolved', false)
                ->get()
                ->each(fn($card) => $this->messageService->resolveCard($card, $user));

            $this->messageService->insertSystemMessage(
                $conversation,
                "Worker {$app->worker->name} has flagged this job as completed. Awaiting employer confirmation to complete the contract and open ratings."
            );

            $this->messageService->insertActionCard($conversation, 'flag_offline', [
                'application_id' => (int) $app->id,
                'job_id'         => (int) $job->id,
                'job_title'      => (string) $job->title,
                'worker_name'    => (string) $app->worker->name,
                'employer_name'  => (string) ($job->employer?->name ?? 'Employer'),
                'is_flagged'     => true,
            ]);
        }
    }

    /**
     * Batch 2: When all job slots are filled, notify any remaining shortlisted
     * workers who weren't hired with an encouraging message, once only.
     * Hired workers must not receive it.
     */
    public function handleSlotsFilled(JobPost $job): void
    {
        $totalSlots = (int) ($job->slots ?? 1);
        $hiredWorkerIds = $job->applications()
            ->whereIn('status', ['accepted', 'completed'])
            ->pluck('worker_id')
            ->toArray();

        // Only notify remaining shortlisted workers once all slots are actually accepted/hired
        // (not when a slot is merely reserved by a pending offer that could still be declined).
        if (count($hiredWorkerIds) < $totalSlots) {
            return;
        }

        // Find shortlisted workers who were NOT hired (including any with pending unaccepted offers)
        $unhiredShortlistedApps = $job->applications()
            ->whereIn('status', ['shortlisted', 'pending_negotiation', 'employer_requested', 'employer_confirmed'])
            ->whereNotIn('worker_id', $hiredWorkerIds)
            ->whereNull('slots_filled_notified_at')
            ->with(['worker', 'conversation'])
            ->get();

        foreach ($unhiredShortlistedApps as $app) {
            $worker = $app->worker;
            if (!$worker) continue;

            // Stamp slots_filled_notified_at and update status to rejected so worker's screen updates
            $app->update([
                'status' => 'rejected',
                'responded_at' => now(),
                'slots_filled_notified_at' => now(),
            ]);

            // Resolve any open cards in their conversation and close it
            $conversation = $app->conversation;
            if ($conversation) {
                $user = $job->employer;
                $conversation->messages()
                    ->where('card_resolved', false)
                    ->whereNotNull('card_type')
                    ->get()
                    ->each(fn($card) => $this->messageService->resolveCard($card, $user));

                $this->messageService->lockConversation(
                    $conversation,
                    "All slots for this job have been filled by the employer. Thank you for your time and communication. Keep your spirits up — new opportunities are posted daily on SIKAP!"
                );
            }

            // Send encouraging push notification and in-app alert (once only)
            $title = "Job Update: Slots Filled";
            $message = "All slots for [{$job->title}] have been filled. Thank you for your interest and effort! Keep your spirits up — new opportunities in Sorsogon are posted every day on SIKAP. Keep applying!";

            $this->expoPushService->sendToUser(
                $worker,
                $title,
                $message,
                [
                    'job_id' => $job->id,
                    'application_id' => $app->id,
                    'type' => 'slots_filled_encouragement',
                ]
            );

            // Send Semaphore SMS if worker phone is present
            if (!empty($worker->phone)) {
                $this->semaphoreService->send((string) $worker->phone, "SIKAP: " . $message, null);
            }
        }
    }
}
