<?php

/**
 * ============================================================================
 * Descriptive Labor Market & Platform Telemetry Service (AnalyticsService.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Aggregates multi-dimensional descriptive analytics for the Admin Dashboard
 *     and feeds structured statistical context into `AdminAIInsightsController`
 *     for AI-assisted labor market reporting in Bulan, Sorsogon.
 *
 * (b) Key Business Rules Enforced — 5 Descriptive Analytics Dimensions:
 *     1. Marketplace Supply & Demand (`kpis`, `skillDemand`, `skillDistribution`, `userRatio`):
 *        Tracks worker vs. employer sign-ups, skill supply across verified workers,
 *        and job posting demand by category.
 *     2. Hiring Funnel & Labor Absorption (`funnel`, `fillRate`, `workerRetention`, `applicationVolume`):
 *        Measures conversion from submitted applications -> accepted offers -> completed
 *        contracts, job fill rate %, and repeat worker retention (`COUNT(id) > 1`).
 *     3. Wage & Compensation Benchmarking (`compensationAnalytics`):
 *        Uses `JobPost::normalized_hourly_wage` (standardized against DOLE Region V
 *        minimum wage of ₱455/day = ₱56.88/hr in Sorsogon across daily, hourly, project, and per-piece
 *        rates) to compute min, average, and max hourly compensation per job category.
 *     4. Trust, Safety & Operational SLA (`verificationPerformance`, `reportsAnalytics`, `ratings`):
 *        Monitors KYC ID verification turnaround time (flagging items delayed >48 hours),
 *        moderation report resolution times, and bidirectional 5-star rating distributions.
 *     5. Spatio-Temporal Labor Trends (`geographicActivity`, `detailedTimeSeries`, `registrationTrends`):
 *        Maps job postings and application density across Bulan's barangays and municipalities
 *        over configurable intervals (`hourly`, `daily`, `weekly`, `monthly`, `yearly`)
 *        converted to Philippine Standard Time (`Asia/Manila`, UTC+8).
 *     - Smart Baseline Comparison & Anti-Spike Guard (`getPercentageChange`):
 *       Automatically selects Year-over-Year, Month-over-Month, or rolling window prior
 *       periods, and suppresses misleading percentage spikes when the prior baseline is `< 3`.
 *
 * (c) Data Flow:
 *     Admin Request (`from`, `to`, `interval`) -> `Asia/Manila` to `UTC` Window Conversion
 *     -> 5-Minute MD5 Cache (`admin_analytics_*`) -> Cross-DB SQL Aggregations (PostgreSQL /
 *     SQLite compatible) + Eloquent Wage Normalization -> Structured Telemetry Array.
 * ============================================================================
 */

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AnalyticsService
{
    /**
     * Master aggregation entrypoint: computes all 5 descriptive analytics dimensions
     * for the requested date window (`from`..`to`) and comparison baseline, cached for 5 minutes.
     */
    public function all(string $from, string $to, string $interval = 'daily'): array
    {
        $timezone = new \DateTimeZone('Asia/Manila');
        
        $start = new \DateTime($from, $timezone);
        $start->setTime(0, 0, 0);

        $end = new \DateTime($to, $timezone);
        $end->setTime(23, 59, 59);

        // Compute exact duration in days
        $diffDays = (int) round(($end->getTimestamp() - $start->getTimestamp() + 1) / 86400);

        // Intelligently compute comparison period (prior period)
        $isStartOfYear = ($start->format('m-d') === '01-01');
        $isStartOfMonth = ($start->format('d') === '01');

        if ($interval === 'yearly' || $isStartOfYear || $interval === 'monthly' || $diffDays >= 90) {
            // Year-over-Year comparison: exactly 1 calendar year earlier
            $prevStart = (clone $start)->modify('-1 year');
            $prevEnd = (clone $end)->modify('-1 year');
        } elseif ($isStartOfMonth || ($diffDays >= 20 && $diffDays <= 35)) {
            // Month-over-Month comparison: exactly 1 calendar month earlier
            $prevStart = (clone $start)->modify('-1 month');
            $prevEnd = (clone $end)->modify('-1 month');
        } else {
            // Rolling day window comparison (e.g. past 7 days, past 30 days)
            $diffSeconds = $end->getTimestamp() - $start->getTimestamp() + 1;
            $prevStart = (clone $start)->modify("-{$diffSeconds} seconds");
            $prevEnd = (clone $end)->modify("-{$diffSeconds} seconds");
        }

        // Convert times to UTC timezone for database query execution
        $start->setTimezone(new \DateTimeZone('UTC'));
        $end->setTimezone(new \DateTimeZone('UTC'));
        $prevStart->setTimezone(new \DateTimeZone('UTC'));
        $prevEnd->setTimezone(new \DateTimeZone('UTC'));

        $currentFrom = $start->format('Y-m-d H:i:s');
        $currentTo = $end->format('Y-m-d H:i:s');
        $prevFrom = $prevStart->format('Y-m-d H:i:s');
        $prevTo = $prevEnd->format('Y-m-d H:i:s');

        $cacheKey = 'admin_analytics_' . md5($currentFrom . '_' . $currentTo . '_' . $interval);

        return \Illuminate\Support\Facades\Cache::remember($cacheKey, 300, function () use ($currentFrom, $currentTo, $prevFrom, $prevTo, $interval, $from, $to, $prevStart, $prevEnd) {
            return [
                'period' => [
                    'from' => $from,
                    'to' => $to,
                    'interval' => $interval,
                    'comparison_from' => $prevStart->format('Y-m-d'),
                    'comparison_to' => $prevEnd->format('Y-m-d'),
                ],
                'kpis' => $this->kpis($currentFrom, $currentTo, $prevFrom, $prevTo),
                'funnel' => $this->funnel($currentFrom, $currentTo),
                'fill_rate' => $this->fillRate($currentFrom, $currentTo, $prevFrom, $prevTo),
                'worker_retention' => $this->workerRetention($currentFrom, $currentTo),
                'ratings' => $this->ratings($currentFrom, $currentTo),
                'verification' => $this->verificationPerformance($currentFrom, $currentTo),
                'user_ratio' => $this->userRatio(),
                'compensation' => $this->compensationAnalytics($currentFrom, $currentTo),
                'reports' => $this->reportsAnalytics($currentFrom, $currentTo),
                'skill_demand' => $this->skillDemand($currentFrom, $currentTo),
                'application_volume' => $this->applicationVolume($currentFrom, $currentTo, $interval),
                'registration_trends' => $this->registrationTrends($currentFrom, $currentTo, $interval),
                'job_post_trends' => $this->jobPostTrends($currentFrom, $currentTo, $interval),
                'detailed_time_series' => $this->detailedTimeSeries($currentFrom, $currentTo, $interval),
                'skill_distribution' => $this->skillDistribution(),
                'geographic_activity' => $this->geographicActivity($currentFrom, $currentTo)
            ];
        });
    }

    private function getPercentageChange(float $current, float $previous): ?float
    {
        if ($previous <= 0.0) {
            return $current > 0 ? null : 0.0;
        }
        // When previous baseline is small (e.g. < 3) and current increases, percentage spikes misleadingly (e.g. 1 -> 5 = 400%)
        if ($previous < 3.0 && $current > 0) {
            return null; // Frontend displays "New" instead of an erratic percentage spike
        }
        return round((($current - $previous) / $previous) * 100, 1);
    }

    public function kpis(string $currentFrom, string $currentTo, string $prevFrom, string $prevTo): array
    {
        // 1. Total User Registrations
        $currentUsers = DB::table('users')->where('role', '!=', 'admin')->whereBetween('created_at', [$currentFrom, $currentTo])->count();
        $prevUsers = DB::table('users')->where('role', '!=', 'admin')->whereBetween('created_at', [$prevFrom, $prevTo])->count();
        
        // 2. Active Job Postings
        $currentJobs = DB::table('job_posts')->whereNull('deleted_at')->whereBetween('created_at', [$currentFrom, $currentTo])->count();
        $prevJobs = DB::table('job_posts')->whereNull('deleted_at')->whereBetween('created_at', [$prevFrom, $prevTo])->count();

        // 3. Applications Filed
        $currentApps = DB::table('applications')->whereBetween('created_at', [$currentFrom, $currentTo])->count();
        $prevApps = DB::table('applications')->whereBetween('created_at', [$prevFrom, $prevTo])->count();

        // 4. Reports Received
        $currentReports = DB::table('reports')->whereBetween('created_at', [$currentFrom, $currentTo])->count();
        $prevReports = DB::table('reports')->whereBetween('created_at', [$prevFrom, $prevTo])->count();

        return [
            'total_users' => [
                'value' => $currentUsers,
                'change' => $this->getPercentageChange($currentUsers, $prevUsers)
            ],
            'active_jobs' => [
                'value' => $currentJobs,
                'change' => $this->getPercentageChange($currentJobs, $prevJobs)
            ],
            'applications' => [
                'value' => $currentApps,
                'change' => $this->getPercentageChange($currentApps, $prevApps)
            ],
            'unresolved_reports' => [
                'value' => $currentReports,
                'change' => $this->getPercentageChange($currentReports, $prevReports)
            ]
        ];
    }

    public function funnel(string $from, string $to): array
    {
        $total = DB::table('applications')->whereBetween('created_at', [$from, $to])->count();
        // Accepted applications represents all candidates that successfully passed the offer stage (accepted or completed)
        $accepted = DB::table('applications')->whereIn('status', ['accepted', 'completed'])->whereBetween('created_at', [$from, $to])->count();
        $completed = DB::table('applications')->where('status', 'completed')->whereBetween('created_at', [$from, $to])->count();

        return [
            'total_applications' => $total,
            'accepted_applications' => $accepted,
            'completed_jobs' => $completed
        ];
    }

    public function fillRate(string $from, string $to, string $prevFrom, string $prevTo): array
    {
        $currentTotalJobs = DB::table('job_posts')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->count();
        $currentFilledJobs = DB::table('job_posts')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from, $to])
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                      ->from('applications')
                      ->whereColumn('applications.job_post_id', 'job_posts.id');
            })->count();

        $prevTotalJobs = DB::table('job_posts')->whereNull('deleted_at')->whereBetween('created_at', [$prevFrom, $prevTo])->count();
        $prevFilledJobs = DB::table('job_posts')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$prevFrom, $prevTo])
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                      ->from('applications')
                      ->whereColumn('applications.job_post_id', 'job_posts.id');
            })->count();

        $currentRate = $currentTotalJobs > 0 ? round(($currentFilledJobs / $currentTotalJobs) * 100, 1) : 0.0;
        $prevRate = $prevTotalJobs > 0 ? round(($prevFilledJobs / $prevTotalJobs) * 100, 1) : 0.0;

        return [
            'value' => $currentRate,
            'change' => $this->getPercentageChange($currentRate, $prevRate)
        ];
    }

    public function workerRetention(string $from, string $to): array
    {
        $totalWorkers = DB::table('applications')->whereBetween('created_at', [$from, $to])->distinct('worker_id')->count('worker_id');
        $retainedWorkers = DB::table('applications')
            ->select('worker_id')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('worker_id')
            ->havingRaw('COUNT(id) > 1')
            ->get()
            ->count();

        $rate = $totalWorkers > 0 ? round(($retainedWorkers / $totalWorkers) * 100, 1) : 0.0;

        return [
            'total_applicants' => $totalWorkers,
            'returning_applicants' => $retainedWorkers,
            'retention_rate' => $rate
        ];
    }

    public function ratings(string $from, string $to): array
    {
        $avgWorker = DB::table('reviews')->where('reviewer_role', 'employer')->whereBetween('created_at', [$from, $to])->avg('overall_rating') ?: 0.0;
        $avgEmployer = DB::table('reviews')->where('reviewer_role', 'worker')->whereBetween('created_at', [$from, $to])->avg('overall_rating') ?: 0.0;

        $workerReviewsCount = DB::table('reviews')->where('reviewer_role', 'employer')->whereBetween('created_at', [$from, $to])->count();
        $employerReviewsCount = DB::table('reviews')->where('reviewer_role', 'worker')->whereBetween('created_at', [$from, $to])->count();
        $totalReviews = $workerReviewsCount + $employerReviewsCount;

        $fiveStarCount = DB::table('reviews')->whereBetween('created_at', [$from, $to])->where('overall_rating', '>=', 4.5)->count();
        $fiveStarPercentage = $totalReviews > 0 ? round(($fiveStarCount / $totalReviews) * 100, 1) : 0.0;

        $distribution = DB::table('reviews')
            ->select(DB::raw('ROUND(overall_rating) as rating, COUNT(*) as count'))
            ->whereBetween('created_at', [$from, $to])
            ->groupBy(DB::raw('ROUND(overall_rating)'))
            ->orderBy('rating', 'asc')
            ->get()
            ->toArray();

        return [
            'average_worker_rating' => round($avgWorker, 2),
            'average_employer_rating' => round($avgEmployer, 2),
            'total_reviews' => $totalReviews,
            'worker_reviews_count' => $workerReviewsCount,
            'employer_reviews_count' => $employerReviewsCount,
            'five_star_percentage' => $fiveStarPercentage,
            'distribution' => $distribution
        ];
    }

    private function pendingVerificationsQuery()
    {
        return DB::table('users')
            ->whereNull('deleted_at')
            ->where('role', '!=', 'admin')
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'approved')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'rejected')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('registration_status', '!=', 'rejected')
                  ->orWhereNull('registration_status');
            })
            ->where(function ($q) {
                $q->where('verification_badge', false)
                  ->orWhereNull('verification_badge');
            })
            ->where(function ($q) {
                $q->where('registration_status', 'pending_review')
                  ->orWhereNotNull('document_url')
                  ->orWhereNotNull('document_back_url')
                  ->orWhereNotNull('selfie_url')
                  ->orWhereNotNull('business_documents');
            });
    }

    public function verificationPerformance(string $from, string $to): array
    {
        $total = DB::table('activity_logs')->whereIn('action', ['approve_user', 'reject_user'])->whereBetween('created_at', [$from, $to])->count();
        if ($total === 0) {
            $total = DB::table('activity_logs')->whereIn('action', ['approve_user', 'reject_user'])->count();
        }
        if ($total === 0) {
            $total = DB::table('users')->whereNull('deleted_at')->where('verification_status', 'approved')->count();
        }
        $pending = $this->pendingVerificationsQuery()->count();
        $delayed = $this->pendingVerificationsQuery()->where('updated_at', '<', now()->subHours(48))->count();

        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $avgTime = DB::select("
                SELECT AVG(strftime('%s', al.created_at) - strftime('%s', COALESCE(u.email_verified_at, u.created_at))) as avg_time
                FROM activity_logs al
                JOIN users u ON u.id = al.target_id AND al.target_type = ?
                WHERE al.action IN ('approve_user', 'reject_user')
                  AND al.created_at BETWEEN ? AND ?
            ", ['App\Models\User', $from, $to])[0]->avg_time ?: null;

            if (!$avgTime) {
                $avgTime = DB::select("
                    SELECT AVG(strftime('%s', al.created_at) - strftime('%s', COALESCE(u.email_verified_at, u.created_at))) as avg_time
                    FROM activity_logs al
                    JOIN users u ON u.id = al.target_id AND al.target_type = ?
                    WHERE al.action IN ('approve_user', 'reject_user')
                ", ['App\Models\User'])[0]->avg_time ?: 86400.0;
            }
        } else {
            $avgTime = DB::select("
                SELECT AVG(EXTRACT(EPOCH FROM (al.created_at - COALESCE(u.email_verified_at, u.created_at)))) as avg_time
                FROM activity_logs al
                JOIN users u ON u.id = al.target_id AND al.target_type = ?
                WHERE al.action IN ('approve_user', 'reject_user')
                  AND al.created_at BETWEEN ? AND ?
            ", ['App\Models\User', $from, $to])[0]->avg_time ?: null;

            if (!$avgTime) {
                $avgTime = DB::select("
                    SELECT AVG(EXTRACT(EPOCH FROM (al.created_at - COALESCE(u.email_verified_at, u.created_at)))) as avg_time
                    FROM activity_logs al
                    JOIN users u ON u.id = al.target_id AND al.target_type = ?
                    WHERE al.action IN ('approve_user', 'reject_user')
                ", ['App\Models\User'])[0]->avg_time ?: 86400.0;
            }
        }

        $awaitingOtp = DB::table('users')
            ->whereNull('deleted_at')
            ->where('role', '!=', 'admin')
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'approved')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('verification_badge', false)
                  ->orWhereNull('verification_badge');
            })
            ->where(function ($q) {
                $q->where('registration_status', 'pending_email_verification')
                  ->orWhereNull('email_verified_at');
            })
            ->count();

        $awaitingIdUpload = DB::table('users')
            ->whereNull('deleted_at')
            ->where('role', '!=', 'admin')
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'approved')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('verification_badge', false)
                  ->orWhereNull('verification_badge');
            })
            ->whereNotNull('email_verified_at')
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'rejected')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('registration_status', '!=', 'rejected')
                  ->orWhereNull('registration_status');
            })
            ->whereNull('document_url')
            ->whereNull('document_back_url')
            ->whereNull('selfie_url')
            ->whereNull('business_documents')
            ->count();

        $awaitingReupload = DB::table('users')
            ->whereNull('deleted_at')
            ->where('role', '!=', 'admin')
            ->where(function ($q) {
                $q->where('verification_status', 'rejected')
                  ->orWhere('registration_status', 'rejected');
            })
            ->count();

        return [
            'total_verifications' => $total,
            'pending_verifications' => $pending,
            'delayed_verifications' => $delayed,
            'average_turnaround_seconds' => max(0.0, round((float) $avgTime, 1)),
            'awaiting_otp' => $awaitingOtp,
            'awaiting_id_upload' => $awaitingIdUpload,
            'awaiting_reupload' => $awaitingReupload,
            'total_awaiting_user_action' => $awaitingOtp + $awaitingIdUpload + $awaitingReupload,
        ];
    }

    public function userRatio(): array
    {
        $workers = DB::table('users')->whereNull('deleted_at')->where('role', 'worker')->count();
        $employers = DB::table('users')->whereNull('deleted_at')->where('role', 'employer')->count();
        $verified = DB::table('users')
            ->whereNull('deleted_at')
            ->where('role', '!=', 'admin')
            ->where(function ($q) {
                $q->where('verification_status', 'approved')
                  ->orWhere('verification_badge', true);
            })
            ->count();
        $unverified = DB::table('users')
            ->whereNull('deleted_at')
            ->where('role', '!=', 'admin')
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'approved')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('verification_badge', false)
                  ->orWhereNull('verification_badge');
            })
            ->count();

        return [
            'workers' => $workers,
            'employers' => $employers,
            'verified_users' => $verified,
            'unverified_users' => $unverified
        ];
    }

    /**
     * Dimension 3 — Wage & Compensation Benchmarking (`compensationAnalytics`):
     * Evaluates each job's `normalized_hourly_wage` accessor (which converts `per_day`, `per_hour`,
     * `per_project`, and `per_piece` rates into a standardized hourly rate benchmarked against the
     * DOLE Region V minimum wage of ₱455/day = ₱56.88/hour in Sorsogon for an 8-hour workday) to compute
     * platform-wide min/avg/max wages and per-category averages.
     */
    public function compensationAnalytics(string $from, string $to): array
    {
        $jobs = \App\Models\JobPost::whereNull('deleted_at')
            ->whereBetween('created_at', [$from, $to])
            ->get();

        if ($jobs->isEmpty()) {
            $jobs = \App\Models\JobPost::whereNull('deleted_at')->get();
        }

        if ($jobs->isEmpty()) {
            return [
                'min' => 0.0,
                'avg' => 0.0,
                'max' => 0.0,
                'categories' => []
            ];
        }

        $wages = $jobs->map(fn($j) => (float) $j->normalized_hourly_wage)->filter(fn($w) => $w > 0)->values();
        $min = $wages->isNotEmpty() ? $wages->min() : 0.0;
        $max = $wages->isNotEmpty() ? $wages->max() : 0.0;
        $avg = $wages->isNotEmpty() ? $wages->avg() : 0.0;

        $categories = $jobs->groupBy('category')->map(function ($catJobs, $cat) {
            $catWages = $catJobs->map(fn($j) => (float) $j->normalized_hourly_wage)->filter(fn($w) => $w > 0);
            return (object) [
                'category' => $cat ?: 'General',
                'avg_comp' => round($catWages->isNotEmpty() ? $catWages->avg() : 0.0, 2),
                'job_count' => $catJobs->count(),
            ];
        })->sortByDesc('avg_comp')->values()->toArray();

        return [
            'min' => round((float) $min, 2),
            'avg' => round((float) $avg, 2),
            'max' => round((float) $max, 2),
            'categories' => $categories
        ];
    }

    public function reportsAnalytics(string $from, string $to): array
    {
        $breakdown = DB::table('reports')
            ->select(DB::raw('type, COUNT(*) as count'))
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('type')
            ->orderBy('count', 'desc')
            ->get()
            ->toArray();

        $common = DB::table('reports')
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('type')
            ->orderByRaw('COUNT(*) DESC')
            ->value('type') ?: 'None';

        $open = DB::table('reports')->where('status', 'pending')->count();

        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $avgTime = DB::select("
                SELECT AVG(strftime('%s', resolved_at) - strftime('%s', created_at)) as avg_time
                FROM reports
                WHERE status = 'resolved' AND resolved_at IS NOT NULL
                  AND created_at BETWEEN ? AND ?
            ", [$from, $to])[0]->avg_time ?: 0.0;
        } else {
            $avgTime = DB::select("
                SELECT AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))) as avg_time
                FROM reports
                WHERE status = 'resolved' AND resolved_at IS NOT NULL
                  AND created_at BETWEEN ? AND ?
            ", [$from, $to])[0]->avg_time ?: 0.0;
        }

        return [
            'breakdown' => $breakdown,
            'most_common_type' => $common,
            'open_reports' => $open,
            'average_resolution_seconds' => round($avgTime, 1)
        ];
    }

    public function skillDemand(string $from, string $to): array
    {
        return DB::select("
            SELECT jp.category, COUNT(jp.id) AS total_postings
            FROM job_posts jp
            WHERE jp.deleted_at IS NULL AND jp.created_at BETWEEN ? AND ?
            GROUP BY jp.category 
            ORDER BY total_postings DESC
        ", [$from, $to]);
    }

    private function getGroupByExpression(string $interval, string $driver, string $dateColumn = 'created_at'): string
    {
        $localCol = $driver === 'sqlite' 
            ? "datetime({$dateColumn}, '+8 hours')" 
            : "timezone('Asia/Manila', {$dateColumn})";

        if ($driver === 'sqlite') {
            if ($interval === 'hourly') {
                return "strftime('%Y-%m-%d %H:00', {$localCol})";
            } elseif ($interval === 'weekly') {
                return "strftime('%Y-W%W', {$localCol})";
            } elseif ($interval === 'monthly') {
                return "strftime('%Y-%m', {$localCol})";
            } elseif ($interval === 'yearly') {
                return "strftime('%Y', {$localCol})";
            }
            return "strftime('%Y-%m-%d', {$localCol})";
        }

        if ($interval === 'hourly') {
            return "TO_CHAR({$localCol}, 'YYYY-MM-DD HH24:00')";
        } elseif ($interval === 'weekly') {
            return "TO_CHAR({$localCol}, 'IYYY-\"W\"IW')";
        } elseif ($interval === 'monthly') {
            return "TO_CHAR({$localCol}, 'YYYY-MM')";
        } elseif ($interval === 'yearly') {
            return "TO_CHAR({$localCol}, 'YYYY')";
        }
        return "TO_CHAR({$localCol}, 'YYYY-MM-DD')";
    }

    public function jobPostTrends(string $from, string $to, string $interval = 'daily'): array
    {
        $driver = DB::connection()->getDriverName();
        $groupBy = $this->getGroupByExpression($interval, $driver);

        return DB::select("
            SELECT {$groupBy} AS period,
                   COUNT(id) AS job_posts
            FROM job_posts
            WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);
    }

    public function applicationVolume(string $from, string $to, string $interval = 'daily'): array
    {
        $driver = DB::connection()->getDriverName();
        $groupBy = $this->getGroupByExpression($interval, $driver);

        return DB::select("
            SELECT {$groupBy} AS period,
                   COUNT(id) AS total_applications,
                   COUNT(DISTINCT job_post_id) AS unique_jobs,
                   SUM(CASE WHEN status IN ('accepted', 'completed') THEN 1 ELSE 0 END) AS accepted_applications,
                   SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_hires
            FROM applications
            WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);
    }

    public function registrationTrends(string $from, string $to, string $interval = 'daily'): array
    {
        $driver = DB::connection()->getDriverName();
        $groupBy = $this->getGroupByExpression($interval, $driver);

        return DB::select("
            SELECT {$groupBy} AS period, role, municipality, COUNT(id) AS registrations
            FROM users
            WHERE role != 'admin' AND created_at BETWEEN ? AND ?
            GROUP BY period, role, municipality
            ORDER BY period ASC, registrations DESC
        ", [$from, $to]);
    }

    public function reportTrends(string $from, string $to, string $interval = 'daily'): array
    {
        $driver = DB::connection()->getDriverName();
        $groupBy = $this->getGroupByExpression($interval, $driver);

        return DB::select("
            SELECT {$groupBy} AS period,
                   COUNT(id) AS reports_count
            FROM reports
            WHERE created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);
    }

    public function detailedTimeSeries(string $from, string $to, string $interval = 'daily'): array
    {
        $driver = DB::connection()->getDriverName();
        $groupBy = $this->getGroupByExpression($interval, $driver);

        $users = DB::select("
            SELECT {$groupBy} AS period,
                   SUM(CASE WHEN role = 'worker' THEN 1 ELSE 0 END) AS new_workers,
                   SUM(CASE WHEN role = 'employer' THEN 1 ELSE 0 END) AS new_employers,
                   COUNT(id) AS total_users
            FROM users
            WHERE role != 'admin' AND created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);

        $jobs = DB::select("
            SELECT {$groupBy} AS period,
                   COUNT(id) AS job_posts
            FROM job_posts
            WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);

        $apps = DB::select("
            SELECT {$groupBy} AS period,
                   COUNT(id) AS applications,
                   SUM(CASE WHEN status IN ('accepted', 'completed') THEN 1 ELSE 0 END) AS accepted_applications,
                   SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_hires
            FROM applications
            WHERE deleted_at IS NULL AND created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);

        $reports = DB::select("
            SELECT {$groupBy} AS period,
                   COUNT(id) AS reports
            FROM reports
            WHERE created_at BETWEEN ? AND ?
            GROUP BY period
            ORDER BY period ASC
        ", [$from, $to]);

        $map = [];
        foreach ($users as $u) {
            $p = (string) $u->period;
            $map[$p] = [
                'period' => $p,
                'new_workers' => (int) $u->new_workers,
                'new_employers' => (int) $u->new_employers,
                'total_users' => (int) $u->total_users,
                'job_posts' => 0,
                'applications' => 0,
                'accepted_applications' => 0,
                'completed_hires' => 0,
                'reports' => 0,
            ];
        }

        foreach ($jobs as $j) {
            $p = (string) $j->period;
            if (!isset($map[$p])) {
                $map[$p] = [
                    'period' => $p,
                    'new_workers' => 0,
                    'new_employers' => 0,
                    'total_users' => 0,
                    'job_posts' => 0,
                    'applications' => 0,
                    'accepted_applications' => 0,
                    'completed_hires' => 0,
                    'reports' => 0,
                ];
            }
            $map[$p]['job_posts'] = (int) $j->job_posts;
        }

        foreach ($apps as $a) {
            $p = (string) $a->period;
            if (!isset($map[$p])) {
                $map[$p] = [
                    'period' => $p,
                    'new_workers' => 0,
                    'new_employers' => 0,
                    'total_users' => 0,
                    'job_posts' => 0,
                    'applications' => 0,
                    'accepted_applications' => 0,
                    'completed_hires' => 0,
                    'reports' => 0,
                ];
            }
            $map[$p]['applications'] = (int) $a->applications;
            $map[$p]['accepted_applications'] = (int) ($a->accepted_applications ?? 0);
            $map[$p]['completed_hires'] = (int) ($a->completed_hires ?? 0);
        }

        foreach ($reports as $r) {
            $p = (string) $r->period;
            if (!isset($map[$p])) {
                $map[$p] = [
                    'period' => $p,
                    'new_workers' => 0,
                    'new_employers' => 0,
                    'total_users' => 0,
                    'job_posts' => 0,
                    'applications' => 0,
                    'accepted_applications' => 0,
                    'completed_hires' => 0,
                    'reports' => 0,
                ];
            }
            $map[$p]['reports'] = (int) $r->reports;
        }

        ksort($map);
        return array_values($map);
    }

    public function skillDistribution(): array
    {
        return DB::select("
            SELECT s.category, s.name AS skill_name, COUNT(ws.worker_profile_id) AS worker_count
            FROM worker_skill ws
            JOIN skills s ON s.id = ws.skill_id
            JOIN worker_profiles wp ON wp.id = ws.worker_profile_id
            JOIN users u ON u.id = wp.user_id
            WHERE u.is_suspended = FALSE AND u.verification_status = 'approved'
            GROUP BY s.category, s.name
            ORDER BY s.category ASC, worker_count DESC
        ");
    }

    public function geographicActivity(string $from, string $to): array
    {
        return DB::select("
            SELECT jp.municipality, jp.barangay,
                   COUNT(DISTINCT jp.id) AS job_postings,
                   COUNT(a.id) AS total_applications
            FROM job_posts jp
            LEFT JOIN applications a ON a.job_post_id = jp.id
            WHERE jp.deleted_at IS NULL AND jp.created_at BETWEEN ? AND ?
            GROUP BY jp.municipality, jp.barangay
            ORDER BY jp.municipality ASC, job_postings DESC
        ", [$from, $to]);
    }

    public static function clearCache(): void
    {
        try {
            \Illuminate\Support\Facades\Cache::flush();
            \Illuminate\Support\Facades\DB::table('ai_insights')->delete();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to flush analytics cache: ' . $e->getMessage());
        }
    }
}
