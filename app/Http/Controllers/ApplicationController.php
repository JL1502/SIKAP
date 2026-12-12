<?php

/**
 * ============================================================================
 * Job Application HTTP Controller (ApplicationController.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Exposes RESTful endpoints for Workers and Employers to interact with the
 *     4-Stage Progressive Data Disclosure hiring pipeline (`apply`, `jobRequest`,
 *     `confirmHire`, `accept`, `reject`, `withdraw`, `decline`, `cancelHire`,
 *     `flagOffline`, and `getContact`).
 *
 * (b) Key Business Rules Enforced:
 *     - Role-Strict Endpoint Guards: Ensures only Workers can apply, withdraw, accept/reject
 *       offers, or flag work completed offline, and only the owning Employer can shortlist,
 *       confirm hires, cancel hires, decline applicants, or fetch unlocked contacts.
 *     - 2-Tier Profanity Filtering on Cover Notes:
 *       * Tier 1 (`block`): Rejected immediately by the `no_profanity` validation rule (HTTP 422).
 *       * Tier 2 (`flag`): Permitted to save so legitimate applications aren't lost, but
 *         automatically generates a system moderation `Report` via `ProfanityService::createFlagReport()`
 *         and returns `content_warnings` in the response payload.
 *     - Deleted Counterparty Privacy & Audit Preservation: If the other party deleted their
 *       account before an agreement (`employer_confirmed`, `accepted`, `completed`) was reached,
 *       returns HTTP 404 (`user_deleted`); if an agreement was reached, preserves historical access.
 *     - Progressive Contact Gate (`getContact`): Only reveals worker phone and emergency contact
 *       details if `contact_revealed` is true and the application has not been rejected or withdrawn.
 *
 * (c) Data Flow:
 *     HTTP Request -> Role & Ownership Authorization -> Validator (`no_profanity`)
 *     -> `ApplicationService` State Transition -> `ProfanityService` (Tier-2 Auto-Flag)
 *     + `ActivityLog` Audit Trail -> `ApplicationResource` / JSON Response.
 * ============================================================================
 */

namespace App\Http\Controllers;

use App\Http\Resources\ApplicationResource;
use App\Models\Application;
use App\Models\JobPost;
use App\Models\ActivityLog;
use App\Services\ApplicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ApplicationController extends Controller
{
    protected ApplicationService $applicationService;

    public function __construct(ApplicationService $applicationService)
    {
        $this->applicationService = $applicationService;
    }

    /**
     * Lists paginated job applications submitted by the authenticated Worker,
     * enriched with whether the worker has already submitted a post-job review.
     */
    public function myApplications(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can view applications.'], 403);
        }

        $query = Application::query()
            ->with([
                'job.employer' => function ($q) {
                    $q->select('id', 'name', 'avatar_url', 'barangay', 'municipality', 'reputation_score', 'verification_badge');
                },
                'reviews' => function ($q) use ($user) {
                    $q->where('reviewer_id', $user->id);
                }
            ])
            ->where('worker_id', $user->id);

        if ($request->has('status')) {
            $statuses = explode(',', $request->query('status'));
            $query->whereIn('status', $statuses);
        }

        $applications = $query->latest()->paginate(15);

        $applications->through(function ($app) {
            $userReview = $app->reviews->first();
            $app->has_reviewed = (bool) $userReview;
            $app->user_review = $userReview ? [
                'id' => $userReview->id,
                'overall_rating' => (float) $userReview->overall_rating,
                'created_at' => $userReview->created_at?->toISOString(),
            ] : null;
            return $app;
        });

        return response()->json($applications);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $application = Application::with([
            'worker' => function ($q) {
                $q->withTrashed()->with(['workerProfile.skills', 'workerProfile.experiences', 'workerProfile.references']);
            },
            'job' => function ($q) {
                $q->withTrashed()->with('employer');
            }
        ])->find($id);

        if (!$application) {
            return response()->json([
                'message' => 'This application details may no longer be available.',
                'error' => 'not_found'
            ], 404);
        }

        if ($user->role === 'worker' && $application->worker_id !== $user->id) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }
        if ($user->role === 'employer' && (!$application->job || $application->job->employer_id !== $user->id)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        // If other party's account was deleted and the application never reached an agreement:
        $otherPartyDeleted = false;
        if ($user->role === 'employer' && (!$application->worker || $application->worker->deleted_at)) {
            $otherPartyDeleted = true;
        } elseif ($user->role === 'worker' && (!$application->job || !$application->job->employer || $application->job->employer->deleted_at)) {
            $otherPartyDeleted = true;
        }

        $isAgreementReached = in_array($application->status, ['employer_confirmed', 'accepted', 'completed']);

        if ($otherPartyDeleted && !$isAgreementReached) {
            return response()->json([
                'message' => 'This account no longer exists.',
                'error' => 'user_deleted'
            ], 404);
        }

        return new ApplicationResource($application);
    }

    public function apply(Request $request, int $jobId)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can apply for jobs.'], 403);
        }

        $job = JobPost::query()->whereNull('deleted_at')->findOrFail($jobId);

        $validator = Validator::make($request->all(), [
            'cover_note' => 'nullable|string|max:1000|no_profanity'
        ], [
            'cover_note.no_profanity' => 'The cover note contains inappropriate language.'
        ], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $application = $this->applicationService->apply($user, $job, $request->cover_note);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'application_submitted',
            'description' => "Submitted application for job \"{$job->title}\".",
            'target_id' => $application->id,
            'target_type' => Application::class,
        ]);

        // Check for flagged words in cover note (context review tier)
        $contentWarnings = [];
        if ($request->filled('cover_note')) {
            $profanityCheck = \App\Services\ProfanityService::check($request->cover_note);
            if ($profanityCheck && $profanityCheck['action'] === 'flag') {
                \App\Services\ProfanityService::createFlagReport($application, $profanityCheck['word'], $request->cover_note);
                $contentWarnings[] = $profanityCheck['word'];
            }
        }

        $responsePayload = [
            'message' => 'Application submitted.',
            'application_id' => $application->id
        ];
        if (!empty($contentWarnings)) {
            $responsePayload['content_warnings'] = $contentWarnings;
        }

        return response()->json($responsePayload, 201);
    }

    public function withdraw(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can withdraw applications.'], 403);
        }

        $application = Application::query()->where('worker_id', $user->id)->findOrFail($id);
        $this->applicationService->withdraw($application);

        return response()->json(['message' => 'Application withdrawn.']);
    }

    public function accept(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can accept offers.'], 403);
        }

        $application = Application::query()->where('worker_id', $user->id)->findOrFail($id);
        $this->applicationService->acceptOffer($application);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'application_accepted',
            'description' => "Accepted job offer for job \"{$application->job->title}\".",
            'target_id' => $application->id,
            'target_type' => Application::class,
        ]);

        return response()->json(['message' => 'Offer accepted.']);
    }

    public function reject(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can reject offers.'], 403);
        }

        $application = Application::query()->where('worker_id', $user->id)->findOrFail($id);
        $this->applicationService->rejectOffer($application);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'application_rejected',
            'description' => "Rejected job offer for job \"{$application->job->title}\".",
            'target_id' => $application->id,
            'target_type' => Application::class,
        ]);

        return response()->json(['message' => 'Offer rejected.']);
    }

    public function flagOffline(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can flag jobs as complete.'], 403);
        }

        $job = JobPost::query()->whereNull('deleted_at')->findOrFail($id);
        $application = Application::query()->where('worker_id', $user->id)
            ->where('job_post_id', $job->id)
            ->where('status', 'accepted')
            ->firstOrFail();

        $this->applicationService->flagOffline($application);

        return response()->json(['message' => 'Job marked as completed offline.']);
    }

    public function flagOfflineByApplication(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can flag jobs as complete.'], 403);
        }

        $application = Application::query()->where('worker_id', $user->id)
            ->where('id', $id)
            ->where('status', 'accepted')
            ->firstOrFail();

        $this->applicationService->flagOffline($application);

        return response()->json(['message' => 'Job marked as completed offline.']);
    }

    public function jobApplications(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can view job applications.'], 403);
        }

        $job = JobPost::query()->where('employer_id', $user->id)
            ->whereNull('deleted_at')
            ->findOrFail($id);

        $applications = Application::query()->with([
            'worker.workerProfile.skills',
            'worker.workerProfile.experiences',
            'worker.workerProfile.references',
            'conversation',
        ])
            ->where('job_post_id', $job->id)
            ->get()
            ->sort(function ($a, $b) {
                // Shortlist stage priority or rating ordering
                $isShortlistedA = in_array($a->status, ['shortlisted', 'pending_negotiation', 'employer_requested']);
                $isShortlistedB = in_array($b->status, ['shortlisted', 'pending_negotiation', 'employer_requested']);

                if ($isShortlistedA && $isShortlistedB) {
                    $scoreA = (float) ($a->worker?->reputation_score ?? 0);
                    $scoreB = (float) ($b->worker?->reputation_score ?? 0);
                    if ($scoreA !== $scoreB) {
                        return $scoreB <=> $scoreA; // Highest rating first
                    }
                    $timeA = $a->shortlisted_at ? $a->shortlisted_at->timestamp : ($a->updated_at ? $a->updated_at->timestamp : $a->created_at->timestamp);
                    $timeB = $b->shortlisted_at ? $b->shortlisted_at->timestamp : ($b->updated_at ? $b->updated_at->timestamp : $b->created_at->timestamp);
                    return $timeA <=> $timeB; // Earlier shortlisted first
                }

                return 0;
            })
            ->values();

        return response()->json(ApplicationResource::collection($applications));
    }

    public function jobRequest(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can send job requests.'], 403);
        }

        $application = Application::query()->whereHas('job', function ($query) use ($user) {
            $query->where('employer_id', $user->id);
        })->findOrFail($id);

        $this->applicationService->sendJobRequest($application);

        return response()->json(['message' => 'Job request sent.']);
    }

    public function confirmHire(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can confirm hires.'], 403);
        }

        if (!$request->has('price') && $request->has('final_agreed_price')) {
            $request->merge(['price' => $request->final_agreed_price]);
        }

        $validator = Validator::make($request->all(), [
            'price' => 'required|numeric|min:0'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $application = Application::query()->whereHas('job', function ($query) use ($user) {
            $query->where('employer_id', $user->id);
        })->findOrFail($id);

        $this->applicationService->confirmHire($application, $request->price);

        try {
            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'contract_created',
                'description' => "Created hiring contract for worker {$application->worker->name} at price ₱" . number_format($request->price) . " on job \"{$application->job->title}\".",
                'target_id' => $application->id,
                'target_type' => Application::class,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ActivityLog failed on confirmHire: ' . $e->getMessage());
        }

        $application->refresh();

        return response()->json([
            'message' => 'Hire confirmed.',
            'conversation_id' => $application->conversation?->id,
        ]);
    }

    public function cancelHire(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can cancel hires.'], 403);
        }

        $application = Application::query()->whereHas('job', function ($query) use ($user) {
            $query->where('employer_id', $user->id);
        })->findOrFail($id);

        $this->applicationService->cancelHire($application);

        try {
            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'contract_cancelled',
                'description' => "Cancelled hiring offer for worker {$application->worker->name} on job \"{$application->job->title}\".",
                'target_id' => $application->id,
                'target_type' => Application::class,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ActivityLog failed on cancelHire: ' . $e->getMessage());
        }

        return response()->json(['message' => 'Hire cancelled.']);
    }

    public function decline(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can decline applications.'], 403);
        }

        $application = Application::query()->whereHas('job', function ($query) use ($user) {
            $query->where('employer_id', $user->id);
        })->findOrFail($id);

        $this->applicationService->declineApplicant($application);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'application_declined',
            'description' => "Employer {$user->name} declined application from {$application->worker->name} on job \"{$application->job->title}\".",
            'target_id' => $application->id,
            'target_type' => Application::class,
        ]);

        return response()->json(['message' => 'Application declined and conversation closed.']);
    }

    /**
     * Progressive Data Disclosure Contact Endpoint (`GET /api/v1/applications/{id}/contact`):
     * Returns the worker's phone number and emergency contact details to the employer ONLY if
     * `contact_revealed` is true (unlocked in Stage 4 upon worker acceptance) and the application
     * has not been rejected, withdrawn, or declined.
     */
    public function getContact(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can view contact information.'], 403);
        }

        $application = Application::query()->whereHas('job', function ($query) use ($user) {
            $query->where('employer_id', $user->id);
        })->findOrFail($id);

        if (!$application->contact_revealed || in_array($application->status, ['rejected', 'withdrawn', 'declined'])) {
            return response()->json(['message' => 'Contact information is not available or has been revoked.'], 403);
        }

        return response()->json([
            'phone' => $application->worker->phone,
            'emergency_contact_name' => $application->worker->emergency_contact_name,
            'emergency_contact_phone' => $application->worker->emergency_contact_phone,
        ]);
    }

    public function markComplete(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can mark applications complete.'], 403);
        }

        $application = Application::query()->whereHas('job', function ($query) use ($user) {
            $query->where('employer_id', $user->id)->whereNull('deleted_at');
        })->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'early_completion_reason' => 'nullable|string|in:finished_early,mutual_agreement,terminated',
            'early_completion_note' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $this->applicationService->completeApplication(
            $application,
            $request->input('early_completion_reason'),
            $request->input('early_completion_note')
        );

        return response()->json(['message' => 'Worker work marked as complete.']);
    }
}
