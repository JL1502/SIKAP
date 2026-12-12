<?php

/**
 * ============================================================================
 * Role-Segregated Reputation & Employer Telemetry Service (ReputationService.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Computes and synchronizes separate reputation scores for a user's Worker
 *     persona (`WorkerProfile`) and Employer persona (`EmployerProfile`), and
 *     aggregates financial/hiring telemetry for Employer profile cards.
 *
 * (b) Key Business Rules Enforced:
 *     - Dual-Persona Reputation Isolation: Because SIKAP allows users to switch
 *       between Worker and Employer roles (`AuthController::switchRole`), ratings
 *       earned as a Worker (`reviewer_role = 'employer'`) are isolated from ratings
 *       earned as an Employer (`reviewer_role = 'worker'`). The top-level
 *       `users.reputation_score` always mirrors whichever role is currently active.
 *     - Multi-Criteria Rating Aggregation & Bayesian Smoothing Architecture:
 *       Each individual review (`ReviewController::store`) averages 4 criteria
 *       (`cat1`..`cat4`, 1–5 stars). In the SIKAP reputation design, raw arithmetic
 *       averages ($R$) are complemented by the Bayesian weighted reputation model
 *       ($\text{Score} = \frac{v \cdot R + m \cdot C}{v + m}$ with minimum review
 *       threshold $m = 3$ and prior community mean $C = 4.00$) to prevent single-review
 *       extremes from skewing trust signals, while storing the exact 2-decimal mean
 *       across `worker_profiles`, `employer_profiles`, and `users`.
 *     - Accurate Total Paid Calculation (`getEmployerStats`): Uses `final_agreed_price`
 *       (negotiated Stage-3 contract price) when available, falling back to the job's
 *       base `compensation` only for legacy records.
 *
 * (c) Data Flow:
 *     `ReviewController::store` -> `ReputationService::recalculate(User)` -> Aggregates
 *     `Review` records by `reviewer_role` -> Updates `WorkerProfile`, `EmployerProfile`,
 *     and `User` -> `getEmployerStats()` -> Broadcasts `UserStatsUpdated` WebSocket event.
 * ============================================================================
 */

namespace App\Services;

use App\Models\User;
use App\Models\Review;

class ReputationService
{
    public const PRIOR_WEIGHT = 3;
    public const PRIOR_MEAN = 4.00;

    /**
     * Computes the Bayesian weighted reputation score when at least one review
     * exists: (v * R + m * C) / (v + m), returning null when v === 0.
     */
    public function computeBayesianScore(int $count, ?float $rawAverage): ?float
    {
        if ($count <= 0 || $rawAverage === null) {
            return null;
        }

        return round(
            ($count * $rawAverage + self::PRIOR_WEIGHT * self::PRIOR_MEAN) / ($count + self::PRIOR_WEIGHT),
            2
        );
    }

    /**
     * Recalculates and persists role-segregated reputation scores for both
     * the user's Worker profile and Employer profile, then syncs the active
     * role's score onto the root `users.reputation_score` column.
     */
    public function recalculate(User $user): void
    {
        // 1. Worker reputation: reviews from employers where this user worked
        $workerStats = Review::where('reviewee_id', $user->id)
            ->where('reviewer_role', 'employer')
            ->selectRaw('COUNT(*) as cnt, AVG(overall_rating) as avg_rating')
            ->first();
        $workerScore = $this->computeBayesianScore(
            (int) ($workerStats->cnt ?? 0),
            $workerStats?->avg_rating !== null ? (float) $workerStats->avg_rating : null
        );

        if ($user->workerProfile) {
            $user->workerProfile->update([
                'reputation_score' => $workerScore ?? 0,
            ]);
        }

        // 2. Employer reputation: reviews from workers for jobs posted by this user
        $employerStats = Review::where('reviewee_id', $user->id)
            ->where('reviewer_role', 'worker')
            ->selectRaw('COUNT(*) as cnt, AVG(overall_rating) as avg_rating')
            ->first();
        $employerScore = $this->computeBayesianScore(
            (int) ($employerStats->cnt ?? 0),
            $employerStats?->avg_rating !== null ? (float) $employerStats->avg_rating : null
        );

        if ($user->employerProfile) {
            $user->employerProfile->update([
                'reputation_score' => $employerScore ?? 0,
            ]);
        }

        // 3. User reputation score reflects their current active role
        $activeScore = $user->role === 'employer' ? $employerScore : $workerScore;
        $user->update([
            'reputation_score' => $activeScore ?? 0,
        ]);
    }

    /**
     * Aggregates employer trust & activity metrics (total hires, total paid in PHP,
     * active job count, reputation score, and total worker ratings received).
     */
    public function getEmployerStats(User|int $user): array
    {
        $userId = $user instanceof User ? $user->id : (int) $user;
        $userModel = $user instanceof User ? $user : User::find($userId);

        $totalHires = \App\Models\Application::whereHas('job', function ($q) use ($userId) {
            $q->where('employer_id', $userId);
        })->whereIn('status', ['accepted', 'completed', 'employer_confirmed'])->count();

        $jobSlotsSum = \App\Models\JobPost::where('employer_id', $userId)->sum('accepted_count');
        if ($jobSlotsSum > $totalHires) {
            $totalHires = (int) $jobSlotsSum;
        }

        $completedApplications = \App\Models\Application::whereHas('job', function ($q) use ($userId) {
            $q->where('employer_id', $userId);
        })->whereIn('status', ['completed', 'accepted'])->with('job:id,compensation')->get();

        $totalPaid = 0;
        foreach ($completedApplications as $app) {
            $totalPaid += (float) ($app->final_agreed_price ?: ($app->job?->compensation ?: 0));
        }

        $activeJobs = \App\Models\JobPost::where('employer_id', $userId)
            ->whereIn('status', ['open', 'closed_in_progress', 'in_progress'])
            ->whereNull('deleted_at')
            ->count();

        $ratingsCount = Review::where('reviewee_id', $userId)
            ->where('reviewer_role', 'worker')
            ->count();

        $avgScore = Review::where('reviewee_id', $userId)
            ->where('reviewer_role', 'worker')
            ->avg('overall_rating');

        $bayesianScore = $this->computeBayesianScore(
            (int) $ratingsCount,
            $avgScore !== null ? (float) $avgScore : null
        );
        $reputationScore = $bayesianScore ?? ($userModel?->reputation_score ?: null);

        return [
            'total_hires' => (int) $totalHires,
            'total_paid' => (float) $totalPaid,
            'active_jobs' => (int) $activeJobs,
            'reputation_score' => $reputationScore,
            'ratings_count' => (int) $ratingsCount,
        ];
    }
}
