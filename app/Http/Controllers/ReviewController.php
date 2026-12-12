<?php

/**
 * ============================================================================
 * Bidirectional Post-Job Review & Rating Controller (ReviewController.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Manages retrieval (`index`) and submission (`store`) of 4-category post-job
 *     reviews between Workers and Employers after a job contract is completed.
 *
 * (b) Key Business Rules Enforced:
 *     - Completed Contract Prerequisite: Reviews can only be submitted when
 *       `application->status === 'completed'`.
 *     - 7-Day Rating Window Enforcement: When an employer marks a job complete,
 *       `rating_window_expires_at` is set to `now()->addDays(7)`. Submissions after
 *       this 7-day window are rejected with HTTP 422 (`Rating window has closed.`).
 *     - 4-Category Rating Formula & Reputation Recalculation:
 *       Each review grades 4 role-specific criteria (`cat1`..`cat4`, integer 1–5) and
 *       computes `overall_rating = round((cat1 + cat2 + cat3 + cat4) / 4, 2)`. It then
 *       triggers `ReputationService::recalculate()` (supporting SIKAP's role-isolated
 *       reputation and Bayesian rating framework, $m = 3, C = 4.00$) and broadcasts
 *       `UserStatsUpdated` in real time.
 *     - One Review Per Participant Pair: Enforces both an application-level check and a
 *       database UNIQUE constraint (`application_id`, `reviewer_id`) to prevent duplicate ratings.
 *     - 2-Tier Profanity Moderation: Hard-blocks severe profanity via `no_profanity` and
 *       auto-flags context-sensitive terms via `ProfanityService::createFlagReport()`.
 *     - Automatic Chat Closure on Mutual Review (`reviews_count >= 2`): Once both the
 *       Worker and Employer have submitted their reviews for an application, the associated
 *       in-app `Conversation` is automatically locked via `MessageService::lockConversation()`.
 *
 * (c) Data Flow:
 *     HTTP Request -> Validator (`cat1..cat4`, `no_profanity`) -> 7-Day Window & Participant
 *     Verification -> `Review::create()` -> `ReputationService::recalculate()` + `UserStatsUpdated`
 *     Broadcast + `ExpoPushService` -> `ProfanityService` (Tier-2 Check) -> Mutual Review Chat
 *     Auto-Closure (`MessageService::lockConversation`) -> JSON Response.
 * ============================================================================
 */

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Review;
use App\Services\ReputationService;
use App\Services\ExpoPushService;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ReviewController extends Controller
{
    protected ReputationService $reputationService;
    protected ExpoPushService $expoPushService;

    public function __construct(ReputationService $reputationService, ExpoPushService $expoPushService)
    {
        $this->reputationService = $reputationService;
        $this->expoPushService = $expoPushService;
    }

    /**
     * Lists reviews and 1-to-5 star rating distribution for a target user and role
     * (either received as reviewee or written as reviewer).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Review::with(['reviewer:id,name,email,role', 'reviewee:id,name,email,role']);

        $targetUserId = $request->query('user_id') ?: ($request->query('reviewee_id') ?: $user->id);
        $role = $request->query('role');
        if (!$role) {
            if ($targetUserId != $user->id) {
                $targetUser = \App\Models\User::find($targetUserId);
                $role = $targetUser ? $targetUser->role : 'worker';
            } else {
                $role = $user->role;
            }
        }

        if ($request->has('as_reviewer')) {
            $query->where('reviewer_id', $user->id);
            if ($role === 'worker') {
                $query->where('reviewer_role', 'worker');
            } elseif ($role === 'employer') {
                $query->where('reviewer_role', 'employer');
            }
        } else {
            // Default to reviews received by the target user (or authenticated user)
            $query->where('reviewee_id', $targetUserId);
            if ($role === 'worker') {
                $query->where('reviewer_role', 'employer');
            } elseif ($role === 'employer') {
                $query->where('reviewer_role', 'worker');
            }
        }

        $reviews = $query->orderByDesc('id')->get();
        $receivedReviews = $request->has('as_reviewer')
            ? Review::where('reviewee_id', $user->id)
                ->when($role === 'worker', fn($q) => $q->where('reviewer_role', 'employer'))
                ->when($role === 'employer', fn($q) => $q->where('reviewer_role', 'worker'))
                ->get()
            : $reviews;

        $receivedCount = $receivedReviews->count();
        $avgScore = $receivedCount > 0 ? (float) $receivedReviews->avg('overall_rating') : null;
        $bayesianScore = $this->reputationService->computeBayesianScore($receivedCount, $avgScore);
        $distribution = [
            5 => $receivedReviews->filter(fn($r) => round((float)$r->overall_rating) == 5)->count(),
            4 => $receivedReviews->filter(fn($r) => round((float)$r->overall_rating) == 4)->count(),
            3 => $receivedReviews->filter(fn($r) => round((float)$r->overall_rating) == 3)->count(),
            2 => $receivedReviews->filter(fn($r) => round((float)$r->overall_rating) == 2)->count(),
            1 => $receivedReviews->filter(fn($r) => round((float)$r->overall_rating) == 1)->count(),
        ];

        return response()->json([
            'reputation_score' => $bayesianScore ?? 0,
            'raw_average' => $avgScore !== null ? round($avgScore, 2) : 0,
            'reviews_count' => $receivedCount,
            'distribution' => $distribution,
            'reviews' => $reviews->map(function (Review $review) {
                return [
                    'id' => $review->id,
                    'application_id' => $review->application_id,
                    'reviewee_id' => $review->reviewee_id,
                    'reviewer' => [
                        'id' => $review->reviewer?->id,
                        'name' => $review->reviewer?->name,
                        'role' => $review->reviewer?->role,
                        'email' => $review->reviewer?->email,
                    ],
                    'reviewer_role' => $review->reviewer_role,
                    'cat1' => $review->cat1,
                    'cat2' => $review->cat2,
                    'cat3' => $review->cat3,
                    'cat4' => $review->cat4,
                    'overall_rating' => (float) $review->overall_rating,
                    'comment' => $review->comment,
                    'created_at' => $review->created_at?->toISOString(),
                ];
            })->values(),
        ]);
    }

    /**
     * Submits a post-job 4-criteria review (`cat1`..`cat4`, 1–5 stars):
     * - Enforces `application->status === 'completed'` and the 7-day rating window (`rating_window_expires_at > now()`).
     * - Computes `overall_rating = round((cat1 + cat2 + cat3 + cat4) / 4, 2)` and triggers `ReputationService::recalculate()`.
     * - Runs Tier-2 profanity check (`ProfanityService::check()`) to auto-flag questionable comments for admin review.
     * - Auto-locks the in-app `Conversation` once both Worker and Employer have reviewed (`reviews_count >= 2`).
     */
    public function store(Request $request, int $applicationId)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'cat1' => 'required|integer|min:1|max:5',
            'cat2' => 'required|integer|min:1|max:5',
            'cat3' => 'required|integer|min:1|max:5',
            'cat4' => 'required|integer|min:1|max:5',
            'comment' => 'required|string|min:5|max:500|no_profanity'
        ], [
            'comment.required' => 'A review feedback comment is required.',
            'comment.min' => 'Please provide at least 5 characters in your review feedback.',
            'comment.no_profanity' => 'The review comment contains inappropriate language.'
        ], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $application = Application::query()->with(['job', 'worker'])->find($applicationId);
        if (!$application) {
            return response()->json(['message' => 'Application not found.'], 404);
        }

        // Verify app->status === 'completed'
        if ($application->status !== 'completed') {
            return response()->json(['message' => 'Job must be completed before reviewing.'], 422);
        }

        $job = $application->job;

        // Verify job rating_window_expires_at > now()
        if ($job && $job->rating_window_expires_at && $job->rating_window_expires_at <= now()) {
            return response()->json(['message' => 'Rating window has closed.'], 422);
        }

        // Determine reviewer_role and reviewee_id based on participant IDs
        if ((int) $application->worker_id === (int) $user->id) {
            $reviewerRole = 'worker';
            $revieweeId = $job ? $job->employer_id : null;
        } elseif ($job && (int) $job->employer_id === (int) $user->id) {
            $reviewerRole = 'employer';
            $revieweeId = $application->worker_id;
        } else {
            return response()->json(['message' => 'Unauthorized to review this application.'], 403);
        }

        if (!$revieweeId) {
            return response()->json(['message' => 'Unable to determine review recipient.'], 422);
        }

        // Check for duplicate review before executing write
        $existingReview = Review::query()
            ->where('application_id', $application->id)
            ->where('reviewer_id', $user->id)
            ->first();

        if ($existingReview) {
            return response()->json(['message' => 'You have already reviewed this job.'], 422);
        }

        // Check for duplicate review (UNIQUE constraint fallback)
        try {
            $overallRating = round(((int)$request->cat1 + (int)$request->cat2 + (int)$request->cat3 + (int)$request->cat4) / 4, 2);

            $review = Review::query()->create([
                'application_id' => $application->id,
                'reviewer_id' => $user->id,
                'reviewee_id' => $revieweeId,
                'reviewer_role' => $reviewerRole,
                'cat1' => (int) $request->cat1,
                'cat2' => (int) $request->cat2,
                'cat3' => (int) $request->cat3,
                'cat4' => (int) $request->cat4,
                'overall_rating' => $overallRating,
                'comment' => $request->comment
            ]);

            // Recalculate reputation
            $reviewee = \App\Models\User::query()->find($revieweeId);
            if ($reviewee instanceof \App\Models\User) {
                try {
                    $this->reputationService->recalculate($reviewee);

                    $statsPayload = $reviewee->role === 'employer'
                        ? $this->reputationService->getEmployerStats($reviewee)
                        : [
                            'reputation_score' => $reviewee->fresh()->reputation_score,
                            'ratings_count' => $reviewee->fresh()->ratings_count,
                        ];

                    broadcast(new \App\Events\UserStatsUpdated($reviewee->id, $statsPayload));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Reputation recalculation or broadcast failed: ' . $e->getMessage());
                }

                // Send in-app and push notification to the reviewee
                try {
                    $jobTitle = $job?->title ?: 'your job';
                    $this->expoPushService->sendToUser(
                        $reviewee,
                        'New Rating & Review',
                        "{$user->name} rated you {$overallRating} stars for \"{$jobTitle}\".",
                        [
                            'type' => 'review_received',
                            'application_id' => (int) $application->id,
                            'overall_rating' => (float) $overallRating,
                        ]
                    );
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Push notification failed: ' . $e->getMessage());
                }
            }

            // Check for flagged words (context review tier)
            $contentWarnings = [];
            try {
                $profanityCheck = \App\Services\ProfanityService::check($request->comment);
                if ($profanityCheck && $profanityCheck['action'] === 'flag') {
                    \App\Services\ProfanityService::createFlagReport($review, $profanityCheck['word'], $request->comment);
                    $contentWarnings[] = $profanityCheck['word'];
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Profanity check/flag report failed: ' . $e->getMessage());
            }

            try {
                AnalyticsService::clearCache();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Analytics cache clear failed: ' . $e->getMessage());
            }

            // Auto-closure rule: Once both parties (reviews_count >= 2) have completed ratings and reviews,
            // the conversation transitions to locked and appends the system message.
            try {
                $reviewsCount = \App\Models\Review::query()
                    ->where('application_id', $application->id)
                    ->count();

                if ($reviewsCount >= 2) {
                    $conversation = \App\Models\Conversation::query()
                        ->where('application_id', $application->id)
                        ->first();

                    if ($conversation && $conversation->status !== 'locked') {
                        app(\App\Services\MessageService::class)->lockConversation(
                            $conversation,
                            'Both parties have completed ratings and reviews. This job conversation is now closed.'
                        );
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Chat auto-closure check failed: ' . $e->getMessage());
            }

            $responsePayload = ['message' => 'Review submitted.'];
            if (!empty($contentWarnings)) {
                $responsePayload['content_warnings'] = $contentWarnings;
            }

            return response()->json($responsePayload, 201);

        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '23505' || str_contains($e->getMessage(), 'unique') || str_contains($e->getMessage(), 'Duplicate')) {
                return response()->json(['message' => 'You have already reviewed this job.'], 422);
            }
            \Illuminate\Support\Facades\Log::error('Review creation database query error: ' . $e->getMessage());
            return response()->json(['message' => 'Failed to save review. Please try again.'], 500);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Review submission error: ' . $e->getMessage());
            return response()->json(['message' => 'Failed to submit review: ' . $e->getMessage()], 500);
        }
    }
}
