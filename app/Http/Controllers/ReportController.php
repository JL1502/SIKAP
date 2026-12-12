<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\JobPost;
use App\Models\Report;
use App\Models\User;
use App\Services\SupabaseStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ReportController extends Controller
{
    protected SupabaseStorageService $storage;

    public function __construct(SupabaseStorageService $storage)
    {
        $this->storage = $storage;
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'reportable_type' => 'required|string|in:user,job_post,application,job,worker,employer',
            'reportable_id' => 'required|integer',
            'type' => 'required|in:harassment,fake_account,inappropriate_job,other,flagged_content',
            'description' => 'nullable|string|max:1000',
            'screenshots' => 'nullable|array|max:5',
            'screenshots.*' => 'nullable|image|max:5120',
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        // Normalize reportable type
        $rawType = strtolower(trim((string) $request->reportable_type));
        $reportableType = 'user';
        if ($rawType === 'job' || $rawType === 'job_post') {
            $reportableType = 'job_post';
        } elseif ($rawType === 'application') {
            $reportableType = 'application';
        }

        $reportableId = (int) $request->reportable_id;

        switch ($reportableType) {
            case 'user':
                $entity = User::withTrashed()->find($reportableId);
                break;
            case 'job_post':
                $entity = JobPost::withTrashed()->find($reportableId);
                break;
            case 'application':
                $entity = Application::withTrashed()->find($reportableId);
                break;
            default:
                return response()->json(['message' => 'Invalid reportable type.'], 422);
        }

        if (!$entity) {
            return response()->json(['message' => 'Reportable entity not found.'], 404);
        }

        // Check if the entity is already suspended, deleted, or previously resolved
        $isEntitySuspended = false;
        if ($reportableType === 'job_post') {
            $isEntitySuspended = $entity->status === 'suspended' || $entity->trashed();
        } elseif ($reportableType === 'user') {
            $isEntitySuspended = (bool) ($entity->is_suspended || $entity->status === 'suspended' || $entity->trashed());
        }

        $hasResolvedReport = Report::where(function ($q) use ($reportableType, $entity) {
            $q->where('reportable_type', $reportableType)
              ->orWhere('reportable_type', get_class($entity));
        })->where('reportable_id', $reportableId)->where('status', 'resolved')->exists();

        if ($isEntitySuspended || $hasResolvedReport) {
            return response()->json(['message' => 'This is already resolved.'], 200);
        }

        // Check if this user has already submitted an open/pending report on this entity
        $existingReport = Report::where('reporter_id', $user->id)
            ->where(function ($q) use ($reportableType, $entity) {
                $q->where('reportable_type', $reportableType)
                  ->orWhere('reportable_type', get_class($entity));
            })
            ->where('reportable_id', $reportableId)
            ->whereIn('status', ['open', 'pending'])
            ->first();

        if ($existingReport) {
            return response()->json([
                'message' => 'You have already reported this item.',
                'report_id' => $existingReport->id
            ], 200);
        }

        // Upload any attached screenshots (up to 5)
        $evidenceUrls = [];
        if ($request->hasFile('screenshots')) {
            $files = $request->file('screenshots');
            if (!is_array($files)) {
                $files = [$files];
            }
            foreach (array_slice($files, 0, 5) as $index => $file) {
                if ($file && $file->isValid()) {
                    try {
                        $ext = $file->getClientOriginalExtension() ?: 'jpg';
                        $filename = "evidence_" . time() . "_{$index}_" . uniqid() . ".{$ext}";
                        $path = "reports/evidence/{$filename}";
                        $url = $this->storage->upload($file, $path, 'reports');
                        $evidenceUrls[] = $url;
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Failed to upload report evidence screenshot: ' . $e->getMessage());
                    }
                }
            }
        }

        $report = Report::query()->create([
            'reporter_id' => $user->id,
            'reportable_type' => $reportableType,
            'reportable_id' => $reportableId,
            'type' => $request->type,
            'description' => $request->description,
            'evidence_urls' => !empty($evidenceUrls) ? $evidenceUrls : null,
            'status' => 'open'
        ]);

        \App\Models\ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'report_submitted',
            'description' => "Submitted a report (Type: {$request->type}).",
            'target_id' => $report->id,
            'target_type' => Report::class,
        ]);

        // Increment SSE broadcast counter for admin real-time alerts
        \Illuminate\Support\Facades\Cache::increment('admin_pending_reports_count');
        \Illuminate\Support\Facades\Cache::put('admin_last_report_at', now()->toISOString(), now()->addDay());
        \Illuminate\Support\Facades\Cache::put('admin_last_report_id', $report->id, now()->addDay());

        // Notify employer/entity owner that content has been reported for review
        try {
            $expoPushService = app(\App\Services\ExpoPushService::class);
            if ($reportableType === 'job_post' && $entity->employer) {
                $expoPushService->sendToUser(
                    $entity->employer,
                    'Moderation Notice',
                    "Your job post '{$entity->title}' has been reported for community review.",
                    ['report_id' => $report->id, 'job_id' => $entity->id]
                );
            } elseif ($reportableType === 'user' && $entity instanceof User) {
                $expoPushService->sendToUser(
                    $entity,
                    'Moderation Notice',
                    'Your profile has been reported for review by community administrators.',
                    ['report_id' => $report->id]
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send report notification: ' . $e->getMessage());
        }

        return response()->json(['message' => 'Report submitted.', 'report_id' => $report->id], 201);
    }

    /**
     * List all reports submitted by the authenticated user with status and admin response.
     * Enforces strict ownership access control (reporter_id === user->id).
     */
    public function myReports(Request $request)
    {
        $user = $request->user();

        $reports = Report::where('reporter_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->get();

        $data = $reports->map(function ($report) {
            $targetLabel = null;
            try {
                $type = strtolower((string) $report->reportable_type);
                if ($type === 'user' || str_contains($type, 'user') || $type === 'worker' || $type === 'employer') {
                    $u = User::withTrashed()->find($report->reportable_id);
                    if ($u) {
                        $targetLabel = $u->name;
                    }
                } elseif ($type === 'job_post' || $type === 'job' || str_contains($type, 'job')) {
                    $j = JobPost::withTrashed()->find($report->reportable_id);
                    if ($j) {
                        $targetLabel = $j->title;
                    }
                } elseif ($type === 'application') {
                    $app = Application::with('job')->withTrashed()->find($report->reportable_id);
                    if ($app && $app->job) {
                        $targetLabel = $app->job->title;
                    }
                }
            } catch (\Throwable $e) {
                // Ignore failure resolving target name
            }

            return [
                'id' => $report->id,
                'type' => $report->type,
                'reportable_type' => $report->reportable_type,
                'reportable_id' => $report->reportable_id,
                'target_label' => $targetLabel,
                'description' => $report->description,
                'evidence_urls' => $report->evidence_urls ?: [],
                'status' => $report->status,
                'admin_response' => $report->admin_response,
                'created_at' => $report->created_at?->toISOString() ?? (string)$report->created_at,
                'resolved_at' => $report->resolved_at?->toISOString() ?? (string)$report->resolved_at,
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Retrieve a specific report owned by the authenticated user.
     * Enforces strict ownership access control.
     */
    public function show(Request $request, int $id)
    {
        $user = $request->user();

        $report = Report::where('reporter_id', $user->id)->findOrFail($id);

        $targetLabel = null;
        try {
            $type = strtolower((string) $report->reportable_type);
            if ($type === 'user' || str_contains($type, 'user') || $type === 'worker' || $type === 'employer') {
                $u = User::withTrashed()->find($report->reportable_id);
                if ($u) {
                    $targetLabel = $u->name;
                }
            } elseif ($type === 'job_post' || $type === 'job' || str_contains($type, 'job')) {
                $j = JobPost::withTrashed()->find($report->reportable_id);
                if ($j) {
                    $targetLabel = $j->title;
                }
            }
        } catch (\Throwable $e) {}

        return response()->json([
            'data' => [
                'id' => $report->id,
                'type' => $report->type,
                'reportable_type' => $report->reportable_type,
                'reportable_id' => $report->reportable_id,
                'target_label' => $targetLabel,
                'description' => $report->description,
                'evidence_urls' => $report->evidence_urls ?: [],
                'status' => $report->status,
                'admin_response' => $report->admin_response,
                'created_at' => $report->created_at?->toISOString() ?? (string)$report->created_at,
                'resolved_at' => $report->resolved_at?->toISOString() ?? (string)$report->resolved_at,
            ]
        ]);
    }
}
