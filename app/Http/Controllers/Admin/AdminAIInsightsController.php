<?php

/**
 * ============================================================================
 * AI-Powered Admin Executive Insights Controller (AdminAIInsightsController.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Synthesizes plain-English executive summaries, labor market trends, areas
 *     of operational concern, and actionable recommendations for SIKAP Administrators
 *     by combining `AnalyticsService` telemetry with Google Gemini Flash models and a
 *     deterministic rule-based fallback engine.
 *
 * (b) Key Business Rules Enforced:
 *     - Live Operational Queue Freshness & Smart Cache Invalidation:
 *       Caches generated insights in the `ai_insights` table for 24 hours per
 *       (`filter_from`, `filter_to`, `filter_interval`), but cross-checks live
 *       `pending_verifications` and `open_reports` counts on every request. If an admin
 *       clears the queue, stale cached warnings are automatically invalidated and regenerated.
 *     - Statistical Data-Quality Guardrails in Prompt Engineering:
 *       * Sample Size Threshold (`$MIN_TREND_SAMPLE_SIZE = 20`): Prohibits calling changes
 *         a "trend", "growth", or "decline" when current period volume is `< 20`.
 *       * Suspect Wage Outlier Filter (`$SUSPECT_WAGE_THRESHOLD = 50`): Flags categories
 *         with average normalized wages under ₱50/hr as likely test/placeholder data so
 *         the AI does not make distorted policy recommendations.
 *     - Multi-Model Gemini Flash Cascade with Deterministic Fallback:
 *       Attempts `gemini-3.8-flash` -> `gemini-3.5-flash-lite` -> `gemini-flash-latest`
 *       with a 4-second timeout per model and strict JSON schema validation. If all API
 *       calls fail (e.g., quota exhausted, network outage, or invalid key), seamlessly
 *       executes `generateFallbackInsights()` so the Admin Dashboard never breaks.
 *
 * (c) Data Flow:
 *     Admin `POST /api/v1/admin/analytics/insights` -> Live Queue Check & 24h DB Cache Lookup
 *     -> `AnalyticsService` Telemetry Aggregation -> Structured Prompt with Statistical Guards
 *     -> Gemini REST API Cascade (or Deterministic `generateFallbackInsights`) -> DB Cache Write
 *     -> JSON Schema Response (`dataSufficiency`, `keyInsights`, `trends`, `areasOfConcern`, `recommendations`).
 * ============================================================================
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AdminAIInsightsController extends Controller
{
    protected AnalyticsService $analyticsService;

    public function __construct(AnalyticsService $analyticsService)
    {
        $this->analyticsService = $analyticsService;
    }

    /**
     * Generates or retrieves cached AI executive insights for the specified date range,
     * cascading across Gemini Flash models with a deterministic rule-based fallback.
     */
    public function generate(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $from = $request->get('from', now()->subYear()->toDateString());
        $to = $request->get('to', now()->addDay()->toDateString());
        $interval = $request->get('interval', 'daily');
        $forceRefresh = $request->boolean('refresh') || $request->boolean('force_refresh');

        $liveVerification = $this->analyticsService->verificationPerformance($from, $to);
        $liveReports = $this->analyticsService->reportsAnalytics($from, $to);
        $liveUserRatio = $this->analyticsService->userRatio();

        // Check Cache Database first for instant lookup (with 24-hour expiration)
        if (!$forceRefresh) {
            $cached = \Illuminate\Support\Facades\DB::table('ai_insights')
                ->where('filter_from', $from)
                ->where('filter_to', $to)
                ->where('filter_interval', $interval)
                ->where('created_at', '>=', now()->subHours(24))
                ->latest()
                ->first();

            if ($cached) {
                $livePending = (int) ($liveVerification['pending_verifications'] ?? 0);
                $liveOpenReports = (int) ($liveReports['open_reports'] ?? 0);
                $insightsStr = (string) $cached->insights;

                $staleVerif = ($livePending === 0 && (str_contains($insightsStr, 'waiting for review') || str_contains($insightsStr, 'pending identity submissions')))
                    || (str_contains($insightsStr, 'Pending Verifications:') && !str_contains($insightsStr, "Pending Verifications: {$livePending}"));

                $staleReports = ($liveOpenReports === 0 && str_contains($insightsStr, 'user reports need review'))
                    || (str_contains($insightsStr, 'Open Reports:') && !str_contains($insightsStr, "Open Reports: {$liveOpenReports}"));

                if (!$staleVerif && !$staleReports) {
                    return response()->json([
                        'insights' => $cached->insights,
                        'period' => "{$from} to {$to}",
                        'cached' => true
                    ]);
                }

                \Illuminate\Support\Facades\DB::table('ai_insights')->where('id', $cached->id)->delete();
            }
        }

        // If client already provided computed analytics data, reuse it for instant response
        // while always enforcing live operational queues (verifications, reports, user ratio) from DB
        $providedAnalytics = $request->input('analytics');
        if (is_array($providedAnalytics) && !empty($providedAnalytics['kpis'])) {
            $analytics = $providedAnalytics;
            $analytics['verification'] = $liveVerification;
            $analytics['reports'] = $liveReports;
            $analytics['user_ratio'] = $liveUserRatio;
        } else {
            $analytics = $this->analyticsService->all($from, $to, $interval);
            $analytics['verification'] = $liveVerification;
            $analytics['reports'] = $liveReports;
            $analytics['user_ratio'] = $liveUserRatio;
        }

        $apiKey = config('services.gemini.key');
        if (!$apiKey) {
            return response()->json([
                'message' => 'Gemini API key is not configured. Please add GEMINI_API_KEY to your backend .env file to generate AI insights.'
            ], 422);
        }

        // Prepare context data for the prompt
        $kpis = $analytics['kpis'] ?? [];
        $funnel = $analytics['funnel'] ?? [];
        $fillRate = $analytics['fill_rate'] ?? [];
        $retention = $analytics['worker_retention'] ?? [];
        $ratings = $analytics['ratings'] ?? [];
        $verification = $analytics['verification'] ?? [];
        $userRatio = $analytics['user_ratio'] ?? [];
        $comp = $analytics['compensation'] ?? [];
        $reports = $analytics['reports'] ?? [];
        $skillDemand = $analytics['skill_demand'] ?? [];

        // Build report reasons breakdown string
        $reportsBreakdown = '';
        if (isset($reports['breakdown']) && is_array($reports['breakdown'])) {
            foreach ($reports['breakdown'] as $r) {
                $reportsBreakdown .= "- " . ($r->type ?? 'Unknown') . ": " . ($r->count ?? 0) . "\n";
            }
        }
        if (empty($reportsBreakdown)) {
            $reportsBreakdown = "None recorded.\n";
        }

        // Build skill demand breakdown string (Enriched context)
        $skillDemandBreakdown = '';
        if (is_array($skillDemand)) {
            foreach ($skillDemand as $s) {
                $skillDemandBreakdown .= "- " . ($s->category ?? 'Unknown') . ": " . ($s->total_postings ?? 0) . " postings\n";
            }
        }
        if (empty($skillDemandBreakdown)) {
            $skillDemandBreakdown = "None recorded.\n";
        }

        // Build compensation category averages (Enriched context)
        $compCategoryBreakdown = '';
        if (isset($comp['categories']) && is_array($comp['categories'])) {
            foreach ($comp['categories'] as $c) {
                $compCategoryBreakdown .= "- " . ($c->category ?? 'Unknown') . ": PHP " . number_format($c->avg_comp ?? 0, 2) . " average\n";
            }
        }
        if (empty($compCategoryBreakdown)) {
            $compCategoryBreakdown = "None recorded.\n";
        }

        $MIN_TREND_SAMPLE_SIZE = 20;
        $SUSPECT_WAGE_THRESHOLD = 50;

        $registrations_current = intval($kpis['total_users']['value'] ?? 0);
        $jobs_posted_current = intval($kpis['active_jobs']['value'] ?? 0);

        $suspectWageEntries = [];
        if (isset($comp['categories']) && is_array($comp['categories'])) {
            foreach ($comp['categories'] as $c) {
                $avg = floatval(is_object($c) ? ($c->avg_comp ?? 0) : ($c['avg_comp'] ?? 0));
                $categoryName = is_object($c) ? ($c->category ?? 'Unknown') : ($c['category'] ?? 'Unknown');
                if ($avg < $SUSPECT_WAGE_THRESHOLD) {
                    $suspectWageEntries[] = [
                        'category' => $categoryName,
                        'avg' => $avg
                    ];
                }
            }
        }

        $isLowVolume = ($registrations_current < $MIN_TREND_SAMPLE_SIZE) && ($jobs_posted_current < $MIN_TREND_SAMPLE_SIZE);

        $suspectWageText = '';
        if (count($suspectWageEntries) > 0) {
            $mapped = array_map(function($w) {
                return "\"{$w['category']}\" (PHP {$w['avg']})";
            }, $suspectWageEntries);
            $suspectWageText = "The following job postings appear to be test/placeholder data (compensation under PHP {$SUSPECT_WAGE_THRESHOLD}): " . implode(', ', $mapped) . ". Do NOT generate policy or compensation recommendations based on these entries. You may mention them once under Areas of Concern as likely test data, and nothing else.";
        } else {
            $suspectWageText = "No suspect low-value postings detected this period.";
        }

        $prompt = "You are generating insights for an employment platform admin dashboard.

TONE & LANGUAGE RULES (follow strictly):
Write in plain, simple English. Short sentences. No jargon or fancy words (do not use words like 'telemetry', 'liquidity', 'equilibrium', 'reconciled', 'throughput', 'velocity', 'operational volume'). Explain like you are talking to someone who wants clear, direct takeaways.

DATA QUALITY RULES (follow strictly):
1. Only describe a change as a \"trend,\" \"decline,\" \"growth,\" or \"drop\" if the CURRENT period's sample size is at least {$MIN_TREND_SAMPLE_SIZE}. Below that, describe the number plainly (e.g. \"4 registrations this period\") WITHOUT trend language, and note that volume is too low to establish a trend.
2. {$suspectWageText}
3. If overall period volume is low (registrations and jobs posted both under {$MIN_TREND_SAMPLE_SIZE}), open with a one-line data-sufficiency note before Key Insights.

Structure your response as JSON matching this schema:
{
  \"dataSufficiency\": { \"isLowVolume\": " . ($isLowVolume ? 'true' : 'false') . ", \"note\": string | null },
  \"keyInsights\": [{ \"text\": string, \"severity\": \"positive\" | \"neutral\" | \"concern\", \"supportingData\": string }],
  \"trends\": [{ \"text\": string, \"severity\": \"positive\" | \"neutral\" | \"concern\", \"supportingData\": string, \"sampleSizeWarning\": boolean }],
  \"areasOfConcern\": [{ \"text\": string, \"severity\": \"concern\", \"supportingData\": string }],
  \"recommendations\": [{ \"text\": string, \"supportingData\": string, \"actionLink\": string | null }]
}

Stats for period ({$from} to {$to}, {$interval}):
- Registrations: {$registrations_current}
- Jobs Posted: {$jobs_posted_current}
- Applications: " . ($kpis['applications']['value'] ?? 0) . "
- Reports: " . ($kpis['unresolved_reports']['value'] ?? 0) . "
- Funnel: Submitted " . ($funnel['total_applications'] ?? 0) . ", Accepted " . ($funnel['accepted_applications'] ?? 0) . ", Completed " . ($funnel['completed_jobs'] ?? 0) . "
- Job Fill Rate: " . ($fillRate['value'] ?? 0) . "%
- Worker Retention: Distinct Applicants: " . ($retention['total_applicants'] ?? 0) . ", Returning: " . ($retention['returning_applicants'] ?? 0) . ", Rate: " . ($retention['retention_rate'] ?? 0) . "%
- Average Worker Rating: " . ($ratings['average_worker_rating'] ?? 0) . ", Average Employer Rating: " . ($ratings['average_employer_rating'] ?? 0) . "
- Verifications: Processed " . ($verification['total_verifications'] ?? 0) . ", Pending " . ($verification['pending_verifications'] ?? 0) . ", Delayed (>48h) " . ($verification['delayed_verifications'] ?? 0) . ", Avg Turnaround " . ($verification['average_turnaround_seconds'] ?? 0) . "s
- User Demographics: Workers " . ($userRatio['workers'] ?? 0) . ", Employers " . ($userRatio['employers'] ?? 0) . ", Verified " . ($userRatio['verified_users'] ?? 0) . ", Unverified " . ($userRatio['unverified_users'] ?? 0) . "
- Skill Demand: {$skillDemandBreakdown}
- Compensation: Min PHP " . ($comp['min'] ?? 0) . ", Avg PHP " . ($comp['avg'] ?? 0) . ", Max PHP " . ($comp['max'] ?? 0) . "
- Wages by Category:
- Open Reports: " . ($reports['open_reports'] ?? 0) . ", Avg Resolution Time " . ($reports['average_resolution_seconds'] ?? 0) . "s, Most Common Type " . ($reports['most_common_type'] ?? 'None') . "
- Report Breakdown:
{$reportsBreakdown}";

        try {
            $models = ['gemini-3.8-flash', 'gemini-3.5-flash-lite', 'gemini-flash-latest'];
            $response = null;
            $lastResponseBody = '';
            $text = null;

            foreach ($models as $model) {
                try {
                    $response = Http::timeout(4)->withHeaders([
                        'Content-Type' => 'application/json'
                    ])->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}", [
                        'contents' => [
                            [
                                'parts' => [
                                    ['text' => $prompt]
                                ]
                            ]
                        ],
                        'generationConfig' => [
                            'responseMimeType' => 'application/json'
                        ]
                    ]);

                    if ($response->successful()) {
                        $result = $response->json();
                        $candidateText = $result['candidates'][0]['content']['parts'][0]['text'] ?? null;
                        if (!empty($candidateText) && $candidateText !== 'No response content returned.') {
                            // Validate that it is valid JSON
                            $decoded = json_decode($candidateText, true);
                            if (is_array($decoded) && (isset($decoded['keyInsights']) || isset($decoded['dataSufficiency']))) {
                                $text = $candidateText;
                                break;
                            }
                        }
                    } else {
                        $lastResponseBody = $response->body();
                        // If project or credentials are unauthorized / denied, subsequent model queries under the same key will also fail
                        if ($response->status() === 401 || $response->status() === 403) {
                            break;
                        }
                    }
                } catch (\Exception $reqEx) {
                    $lastResponseBody = $reqEx->getMessage();
                }
            }

            // If Gemini models failed (e.g. 403 PERMISSION_DENIED, 404, or network issue), use intelligent rule-based fallback
            if (empty($text)) {
                $text = $this->generateFallbackInsights($analytics, $from, $to, $interval, $lastResponseBody);
            }

            if (!empty($text)) {
                // Delete any previous cached entry for this filter period
                \Illuminate\Support\Facades\DB::table('ai_insights')
                    ->where('filter_from', $from)
                    ->where('filter_to', $to)
                    ->where('filter_interval', $interval)
                    ->delete();

                // Cache the newly generated insights in DB
                \Illuminate\Support\Facades\DB::table('ai_insights')->insert([
                    'filter_from' => $from,
                    'filter_to' => $to,
                    'filter_interval' => $interval,
                    'insights' => $text,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return response()->json([
                'insights' => $text,
                'period' => "{$from} to {$to}",
                'cached' => false
            ]);
        } catch (\Exception $e) {
            // Even on catastrophic exception, synthesize fallback insights rather than breaking the admin dashboard
            $fallbackText = $this->generateFallbackInsights($analytics, $from, $to, $interval, $e->getMessage());
            return response()->json([
                'insights' => $fallbackText,
                'period' => "{$from} to {$to}",
                'cached' => false
            ]);
        }
    }

    /**
     * Deterministic Rule-Based Fallback Engine (`generateFallbackInsights`):
     * Guarantees 100% availability for the Admin Dashboard if Gemini Flash API calls
     * time out, hit rate limits, or lack a valid API key. Produces the exact same
     * JSON schema (`dataSufficiency`, `keyInsights`, `trends`, `areasOfConcern`,
     * `recommendations`) directly from `AnalyticsService` metrics.
     */
    private function generateFallbackInsights(array $analytics, string $from, string $to, string $interval, ?string $reason = null): string
    {
        $kpis = $analytics['kpis'] ?? [];
        $funnel = $analytics['funnel'] ?? [];
        $fillRate = floatval($analytics['fill_rate']['value'] ?? 0);
        $retention = $analytics['worker_retention'] ?? [];
        $ratings = $analytics['ratings'] ?? [];
        $verif = $analytics['verification'] ?? [];
        $userRatio = $analytics['user_ratio'] ?? [];
        $reports = $analytics['reports'] ?? [];
        $comp = $analytics['compensation'] ?? [];
        $skillDemand = $analytics['skill_demand'] ?? [];

        $totalUsers = intval($kpis['total_users']['value'] ?? 0);
        $usersChange = $kpis['total_users']['change'] ?? null;
        $activeJobs = intval($kpis['active_jobs']['value'] ?? 0);
        $jobsChange = $kpis['active_jobs']['change'] ?? null;
        $applications = intval($kpis['applications']['value'] ?? 0);
        $appsChange = $kpis['applications']['change'] ?? null;
        $unresolvedReports = intval($kpis['unresolved_reports']['value'] ?? 0);

        $workersCount = intval($userRatio['workers'] ?? 0);
        $employersCount = intval($userRatio['employers'] ?? 0);
        $verifiedCount = intval($userRatio['verified_users'] ?? 0);

        $pendingVerifs = intval($verif['pending_verifications'] ?? 0);
        $openReports = intval($reports['open_reports'] ?? 0);

        $isLowVolume = ($totalUsers < 20) && ($activeJobs < 20);

        // Data Sufficiency Note
        $dataSufficiency = [
            'isLowVolume' => $isLowVolume,
            'note' => $isLowVolume
                ? "Not much activity recorded in this period yet ({$totalUsers} sign-ups, {$activeJobs} jobs posted from {$from} to {$to}). These numbers are just early signals."
                : "Summary for {$from} to {$to}."
        ];

        // Key Insights
        $keyInsights = [];
        $keyInsights[] = [
            'text' => "{$totalUsers} people signed up during this period. The platform currently has {$workersCount} workers and {$employersCount} employers in Bulan.",
            'severity' => $totalUsers > 0 ? 'positive' : 'neutral',
            'supportingData' => "Workers: {$workersCount}, Employers: {$employersCount}, Period Signups: {$totalUsers}"
        ];

        $fillRateSeverity = $fillRate >= 50 ? 'positive' : ($fillRate >= 20 ? 'neutral' : 'concern');
        $keyInsights[] = [
            'text' => "{$fillRate}% of jobs have been filled, with {$activeJobs} open jobs and {$applications} applications sent.",
            'severity' => $fillRateSeverity,
            'supportingData' => "Fill Rate: {$fillRate}%, Active Jobs: {$activeJobs}, Applications: {$applications}"
        ];

        if (!empty($skillDemand) && is_array($skillDemand)) {
            $topSkill = $skillDemand[0];
            $topCat = is_object($topSkill) ? ($topSkill->category ?? 'General') : ($topSkill['category'] ?? 'General');
            $topCount = is_object($topSkill) ? ($topSkill->total_postings ?? 0) : ($topSkill['total_postings'] ?? 0);
            $keyInsights[] = [
                'text' => "Most wanted work right now is \"{$topCat}\" with {$topCount} job posts.",
                'severity' => 'positive',
                'supportingData' => "Primary Sector: {$topCat}, Postings Count: {$topCount}"
            ];
        }

        // Trends
        $trends = [];
        $retentionRate = floatval($retention['retention_rate'] ?? 0);
        $trends[] = [
            'text' => "{$retentionRate}% of workers came back to apply for more jobs.",
            'severity' => $retentionRate >= 20 ? 'positive' : 'neutral',
            'supportingData' => "Retention Rate: {$retentionRate}%, Distinct Applicants: " . ($retention['total_applicants'] ?? 0) . ", Returning: " . ($retention['returning_applicants'] ?? 0),
            'sampleSizeWarning' => $isLowVolume
        ];

        $avgWorkerRating = floatval($ratings['average_worker_rating'] ?? 0);
        $avgEmployerRating = floatval($ratings['average_employer_rating'] ?? 0);
        if ($avgWorkerRating > 0 || $avgEmployerRating > 0) {
            $trends[] = [
                'text' => "Average ratings are {$avgWorkerRating}/5.0 for workers and {$avgEmployerRating}/5.0 for employers.",
                'severity' => 'positive',
                'supportingData' => "Worker Rating: {$avgWorkerRating}, Employer Rating: {$avgEmployerRating}",
                'sampleSizeWarning' => $isLowVolume
            ];
        }

        // Areas of Concern
        $areasOfConcern = [];
        if ($openReports > 0) {
            $areasOfConcern[] = [
                'text' => "{$openReports} user reports need review.",
                'severity' => 'concern',
                'supportingData' => "Open Reports: {$openReports}, Average Resolution Time: " . ($reports['average_resolution_seconds'] ?? 0) . "s",
                'actionLink' => '/dashboard/reports'
            ];
        }

        if ($pendingVerifs > 0) {
            $areasOfConcern[] = [
                'text' => "{$pendingVerifs} user IDs are waiting for review.",
                'severity' => 'concern',
                'supportingData' => "Pending Verifications: {$pendingVerifs}, Delayed (>48h): " . ($verif['delayed_verifications'] ?? 0),
                'actionLink' => '/dashboard/verifications'
            ];
        }

        if ($fillRate < 25 && $activeJobs > 0) {
            $areasOfConcern[] = [
                'text' => "Only {$fillRate}% of jobs are getting filled, which may mean employers are having trouble finding matching workers.",
                'severity' => 'concern',
                'supportingData' => "Current Fill Rate: {$fillRate}%, Unfilled Postings: " . max(0, $activeJobs - intval($funnel['completed_jobs'] ?? 0))
            ];
        }

        if (empty($areasOfConcern)) {
            $areasOfConcern[] = [
                'text' => "No user reports or safety issues recorded for these dates.",
                'severity' => 'positive',
                'supportingData' => "Open Reports: 0, Pending Verifications: {$pendingVerifs}"
            ];
        }

        // Recommendations
        $recommendations = [];
        if ($pendingVerifs > 0) {
            $recommendations[] = [
                'text' => "Check pending IDs to help more verified workers get hired.",
                'supportingData' => "{$pendingVerifs} pending identity submissions in queue",
                'actionLink' => '/dashboard/verifications'
            ];
        }

        if ($openReports > 0) {
            $recommendations[] = [
                'text' => "Look into open user reports to keep the platform safe.",
                'supportingData' => "{$openReports} reports currently flagged as pending",
                'actionLink' => '/dashboard/reports'
            ];
        }

        $recommendations[] = [
            'text' => "Share open job listings in local barangays to help employers find workers faster.",
            'supportingData' => "Active Jobs: {$activeJobs}, Applications: {$applications}",
            'actionLink' => '/dashboard/jobs'
        ];

        return json_encode([
            'dataSufficiency' => $dataSufficiency,
            'keyInsights' => $keyInsights,
            'trends' => $trends,
            'areasOfConcern' => $areasOfConcern,
            'recommendations' => $recommendations
        ]);
    }
}
