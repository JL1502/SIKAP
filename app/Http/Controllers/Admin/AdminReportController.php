<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Report;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AdminReportController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = Report::with(['reporter']);

        // Filters: default to open unless searching or specified
        $defaultStatus = ($request->filled('q') || $request->filled('search')) ? 'all' : 'open';
        $status = $request->get('status', $defaultStatus);
        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('type', $request->type);
        }

        if ($request->filled('reportable_type') && $request->reportable_type !== 'all') {
            $query->where('reportable_type', $request->reportable_type);
        }

        if ($search = trim((string) $request->get('q', $request->get('search', '')))) {
            $query->where(function ($q) use ($search) {
                $q->where('type', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('reportable_type', 'like', "%{$search}%")
                  ->orWhereHas('reporter', function ($rq) use ($search) {
                      $rq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        $sortBy = in_array($request->get('sort_by'), ['created_at', 'status', 'type', 'id']) ? $request->sort_by : 'created_at';
        $sortOrder = strtolower($request->get('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortOrder);

        $attachTargetUsersToCollection = function ($collection) {
            $userIds = [];
            $messageIds = [];
            $jobIds = [];
            $reviewIds = [];
            $appIds = [];

            foreach ($collection as $report) {
                if ($report->relationLoaded('reporter') && $report->reporter) {
                    $report->reporter->setAppends(['member_since']);
                }
                $type = strtolower((string) $report->reportable_type);
                $id = (int) $report->reportable_id;
                if (!$id) continue;

                if ($type === 'user' || str_contains($type, 'user')) {
                    $userIds[] = $id;
                } elseif ($type === 'message' || str_contains($type, 'message')) {
                    $messageIds[] = $id;
                } elseif ($type === 'job_post' || $type === 'job' || str_contains($type, 'job')) {
                    $jobIds[] = $id;
                } elseif ($type === 'review' || str_contains($type, 'review')) {
                    $reviewIds[] = $id;
                } elseif ($type === 'application' || str_contains($type, 'application')) {
                    $appIds[] = $id;
                }
            }

            $usersMap = !empty($userIds)
                ? \App\Models\User::whereIn('id', array_unique($userIds))->get()->keyBy('id')
                : collect();
            $messagesMap = !empty($messageIds)
                ? \App\Models\Message::with('sender')->whereIn('id', array_unique($messageIds))->get()->keyBy('id')
                : collect();
            $jobsMap = !empty($jobIds)
                ? \App\Models\JobPost::with('employer')->whereIn('id', array_unique($jobIds))->get()->keyBy('id')
                : collect();
            $reviewsMap = !empty($reviewIds)
                ? \App\Models\Review::with('reviewer')->whereIn('id', array_unique($reviewIds))->get()->keyBy('id')
                : collect();
            $appsMap = !empty($appIds)
                ? \App\Models\Application::with('worker')->whereIn('id', array_unique($appIds))->get()->keyBy('id')
                : collect();

            $formatTarget = function ($u) {
                if (!$u) return null;
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->role,
                    'phone' => $u->phone,
                    'is_suspended' => (bool) $u->is_suspended,
                ];
            };

            return $collection->transform(function ($report) use (
                $usersMap,
                $messagesMap,
                $jobsMap,
                $reviewsMap,
                $appsMap,
                $formatTarget
            ) {
                $type = strtolower((string) $report->reportable_type);
                $id = (int) $report->reportable_id;
                $targetUser = null;

                try {
                    if ($type === 'user' || str_contains($type, 'user')) {
                        $targetUser = $formatTarget($usersMap->get($id));
                    } elseif ($type === 'message' || str_contains($type, 'message')) {
                        $targetUser = $formatTarget($messagesMap->get($id)?->sender);
                    } elseif ($type === 'job_post' || $type === 'job' || str_contains($type, 'job')) {
                        $targetUser = $formatTarget($jobsMap->get($id)?->employer);
                    } elseif ($type === 'review' || str_contains($type, 'review')) {
                        $targetUser = $formatTarget($reviewsMap->get($id)?->reviewer);
                    } elseif ($type === 'application' || str_contains($type, 'application')) {
                        $targetUser = $formatTarget($appsMap->get($id)?->worker);
                    }
                } catch (\Throwable $e) {
                    // Ignore failure to resolve target user
                }

                if (!$targetUser && preg_match('/\[(?:Sender|Employer):\s*([^,(]+)\s*\(ID\s*#(\d+)\)/', (string) $report->description, $matches)) {
                    $targetUser = [
                        'id' => (int) $matches[2],
                        'name' => trim($matches[1]),
                    ];
                }

                $report->target_user = $targetUser;
                return $report;
            });
        };

        if ($request->boolean('all')) {
            $reports = $attachTargetUsersToCollection($query->get());
            return response()->json(['data' => $reports]);
        }

        $perPage = min(100, max(1, (int) $request->get('per_page', 25)));
        $reports = $query->paginate($perPage);
        $attachTargetUsersToCollection($reports->getCollection());

        return response()->json($reports);
    }

    /**
     * Aggregated Municipal & Barangay Demographics (C2)
     * GET /admin/reports/demographics
     */
    public function demographics(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $municipality = $request->get('municipality');
        $barangay = $request->get('barangay');
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');

        $cacheKey = 'admin_demographics_' . md5(json_encode([
            'm' => $municipality,
            'b' => $barangay,
            's' => $startDate,
            'e' => $endDate,
        ]));

        $result = Cache::remember($cacheKey, 60, function () use ($municipality, $barangay, $startDate, $endDate) {
            // Aggregation query for workers and employers
            $usersQuery = \App\Models\User::query()
                ->whereNotNull('municipality')
                ->where('municipality', '!=', '')
                ->whereIn('role', ['worker', 'employer']);

            if ($municipality && $municipality !== 'all') {
                $usersQuery->where('municipality', $municipality);
            }
            if ($barangay && $barangay !== 'all') {
                $usersQuery->where('barangay', $barangay);
            }
            if ($startDate) {
                $usersQuery->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $usersQuery->whereDate('created_at', '<=', $endDate);
            }

            $userCounts = $usersQuery
                ->selectRaw("
                    COALESCE(NULLIF(TRIM(municipality), ''), 'Bulan') as municipality,
                    COALESCE(NULLIF(TRIM(barangay), ''), 'General') as barangay,
                    SUM(CASE WHEN role = 'worker' THEN 1 ELSE 0 END) as workers_count,
                    SUM(CASE WHEN role = 'employer' THEN 1 ELSE 0 END) as employers_count
                ")
                ->groupBy('municipality', 'barangay')
                ->get();

            // Aggregation query for job posts
            $jobsQuery = \App\Models\JobPost::query()
                ->whereNotNull('municipality')
                ->where('municipality', '!=', '');

            if ($municipality && $municipality !== 'all') {
                $jobsQuery->where('municipality', $municipality);
            }
            if ($barangay && $barangay !== 'all') {
                $jobsQuery->where('barangay', $barangay);
            }
            if ($startDate) {
                $jobsQuery->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $jobsQuery->whereDate('created_at', '<=', $endDate);
            }

            $jobCounts = $jobsQuery
                ->selectRaw("
                    COALESCE(NULLIF(TRIM(municipality), ''), 'Bulan') as municipality,
                    COALESCE(NULLIF(TRIM(barangay), ''), 'General') as barangay,
                    COUNT(*) as jobs_count
                ")
                ->groupBy('municipality', 'barangay')
                ->get()
                ->keyBy(function ($item) {
                    return strtolower($item->municipality . '|||' . $item->barangay);
                });

            // Combine into unified breakdown
            $summary = [];
            $keys = [];

            foreach ($userCounts as $uc) {
                $key = strtolower($uc->municipality . '|||' . $uc->barangay);
                $keys[$key] = true;
                $jobs = isset($jobCounts[$key]) ? (int) $jobCounts[$key]->jobs_count : 0;
                $workers = (int) $uc->workers_count;
                $employers = (int) $uc->employers_count;
                $summary[] = [
                    'municipality' => $uc->municipality,
                    'barangay' => $uc->barangay,
                    'workers' => $workers,
                    'employers' => $employers,
                    'jobs' => $jobs,
                    'total_impact' => $workers + $employers + $jobs,
                ];
            }

            // Add any locations that only have jobs
            foreach ($jobCounts as $key => $jc) {
                if (!isset($keys[$key])) {
                    $jobs = (int) $jc->jobs_count;
                    $summary[] = [
                        'municipality' => $jc->municipality,
                        'barangay' => $jc->barangay,
                        'workers' => 0,
                        'employers' => 0,
                        'jobs' => $jobs,
                        'total_impact' => $jobs,
                    ];
                }
            }

            // Sort by total impact descending
            usort($summary, fn($a, $b) => $b['total_impact'] <=> $a['total_impact']);

            // Calculate totals
            $totalWorkers = array_sum(array_column($summary, 'workers'));
            $totalEmployers = array_sum(array_column($summary, 'employers'));
            $totalJobs = array_sum(array_column($summary, 'jobs'));
            $totalImpact = $totalWorkers + $totalEmployers + $totalJobs;

            return [
                'summary' => $summary,
                'totals' => [
                    'total_workers' => $totalWorkers,
                    'total_employers' => $totalEmployers,
                    'total_jobs' => $totalJobs,
                    'total_impact' => $totalImpact,
                ],
            ];
        });

        return response()->json($result);
    }

    public function resolve(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validator = validator()->make($request->all(), [
            'status' => 'required|in:resolved,dismissed',
            'admin_response' => 'nullable|string|max:2000',
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $report = Report::findOrFail($id);
        $updateData = [
            'status' => $request->status,
            'resolved_at' => now(),
        ];
        if ($request->has('admin_response')) {
            $updateData['admin_response'] = $request->admin_response;
        }
        $report->update($updateData);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => $request->status === 'resolved' ? 'resolve_report' : 'dismiss_report',
            'description' => "Admin {$user->name} " . ($request->status === 'resolved' ? 'resolved' : 'dismissed') . " report (ID: {$report->id}) of type {$report->type}.",
            'target_id' => $report->id,
            'target_type' => Report::class,
        ]);

        if ($report->reporter && $report->reporter->email) {
            try {
                \Illuminate\Support\Facades\Mail::to($report->reporter->email)->send(
                    new \App\Mail\ReportStatusMail(
                        $request->status,
                        $report->type,
                        (string)$report->reportable_id
                    )
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send reporter resolution email: ' . $e->getMessage());
            }
        }

        // Also notify the reported content's owner about the admin resolution
        try {
            $expoPushService = app(\App\Services\ExpoPushService::class);
            $actionLabel = $request->status === 'resolved' ? 'resolved' : 'dismissed';
            if ($report->reportable_type === 'job_post') {
                $job = \App\Models\JobPost::withTrashed()->find($report->reportable_id);
                if ($job && $job->employer) {
                    $expoPushService->sendToUser(
                        $job->employer,
                        'Moderation Report Update',
                        "The report on your job post '{$job->title}' has been {$actionLabel} by administrators.",
                        ['report_id' => $report->id, 'job_id' => $job->id]
                    );
                }
            } elseif ($report->reportable_type === 'user') {
                $reportedUser = \App\Models\User::withTrashed()->find($report->reportable_id);
                if ($reportedUser) {
                    $expoPushService->sendToUser(
                        $reportedUser,
                        'Moderation Report Update',
                        "The moderation inquiry regarding your account has been {$actionLabel}.",
                        ['report_id' => $report->id]
                    );
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send entity owner resolution notice: ' . $e->getMessage());
        }

        return response()->json(['message' => 'Report updated and parties notified.']);
    }
}
