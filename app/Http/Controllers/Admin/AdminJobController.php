<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\JobPost;
use App\Models\Report;
use App\Services\ApplicationService;
use Illuminate\Http\Request;

class AdminJobController extends Controller
{
    protected $applicationService;

    public function __construct(ApplicationService $applicationService)
    {
        $this->applicationService = $applicationService;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = JobPost::with([
            'employer' => fn($q) => $q
                ->with('reviewsReceived:id,reviewee_id,reviewer_role')
                ->withCount(['applications as completed_jobs_count' => fn($aq) => $aq->where('status', 'completed')]),
        ])->withCount([
            'applications',
            'applications as active_applications_count' => fn($q) => $q->whereIn('status', ['employer_confirmed', 'accepted', 'completed']),
            'reactions',
            'reports',
        ]);

        // Trashed filter for Archives
        if ($request->boolean('trashed')) {
            $query->onlyTrashed();
        }

        if ($request->status) {
            $query->where('status', $request->status);
        }

        if ($request->search) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ILIKE', "%{$search}%")
                  ->orWhere('category', 'ILIKE', "%{$search}%")
                  ->orWhere('reference_number', 'ILIKE', "%{$search}%")
                  ->orWhereHas('employer', function ($eq) use ($search) {
                      $eq->where('name', 'ILIKE', "%{$search}%");
                  });

                if (is_numeric($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        if ($request->boolean('all')) {
            $jobs = $query->latest()->get();
            return response()->json(['data' => $jobs]);
        }

        $perPage = (int) $request->get('per_page', 15);
        $jobs = $query->latest()->paginate($perPage);

        return response()->json($jobs);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $job = JobPost::withTrashed()
            ->with([
                'employer.employerProfile',
                'applications' => function ($q) {
                    $q->with('worker.workerProfile')->latest();
                },
                'reactions',
            ])
            ->withCount(['applications', 'reactions'])
            ->findOrFail($id);

        $reports = Report::with('reporter')
            ->where(function ($q) use ($id) {
                $q->where('reportable_type', JobPost::class)
                  ->orWhere('reportable_type', 'job_post')
                  ->orWhere('reportable_type', 'job');
            })
            ->where('reportable_id', $id)
            ->latest()
            ->get();

        return response()->json([
            'job' => $job,
            'applications' => $job->applications,
            'reports' => $reports,
        ]);
    }

    public function markComplete(Request $request, $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $job = JobPost::findOrFail($id);
        $this->applicationService->markJobComplete($job);

        return response()->json(['message' => 'Job marked as complete.']);
    }

    public function bulkStatus(Request $request)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'status' => 'required|in:open,in_progress,completed,cancelled,suspended',
            'reason' => 'nullable|string'
        ]);

        $ids = $request->input('ids');
        $status = $request->input('status');
        $reason = $request->input('reason');

        $jobs = JobPost::withTrashed()->whereIn('id', $ids)->get();
        $updatedCount = 0;

        foreach ($jobs as $job) {
            $job->update(['status' => $status]);
            $actionName = $status === 'suspended' ? 'suspend_job' : ($status === 'open' ? 'unsuspend_job' : 'update_job_status');
            $desc = "Admin {$user->name} changed status of job post {$job->title} (ID: {$job->id}) to {$status}." . ($reason ? " Reason: {$reason}" : "");

            \App\Models\ActivityLog::create([
                'admin_id' => $user->id,
                'action' => $actionName,
                'description' => $desc,
                'target_id' => $job->id,
                'target_type' => JobPost::class,
            ]);
            $updatedCount++;
        }

        return response()->json([
            'message' => "Successfully updated {$updatedCount} job(s) to {$status}.",
            'updated_count' => $updatedCount
        ]);
    }

    public function bulkDestroy(Request $request)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'reason' => 'nullable|string'
        ]);

        $ids = $request->input('ids');
        $reason = $request->input('reason', 'Deleted by admin in bulk');

        $jobs = JobPost::whereIn('id', $ids)->get();
        $deletedCount = 0;

        foreach ($jobs as $job) {
            $job->delete();
            \App\Models\ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'delete_job',
                'description' => "Admin {$user->name} soft-deleted job post {$job->title} (ID: {$job->id}). Reason: {$reason}",
                'target_id' => $job->id,
                'target_type' => JobPost::class,
            ]);
            $deletedCount++;
        }

        return response()->json([
            'message' => "Successfully deleted {$deletedCount} job(s).",
            'deleted_count' => $deletedCount
        ]);
    }

    public function updateStatus(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $request->validate([
            'status' => 'required|in:open,in_progress,completed,cancelled,suspended',
            'reason' => 'nullable|string'
        ]);

        $job = JobPost::withTrashed()->findOrFail($id);
        $job->update(['status' => $request->status]);

        $reason = $request->input('reason');
        $actionName = $request->status === 'suspended' ? 'suspend_job' : ($request->status === 'open' ? 'unsuspend_job' : 'update_job_status');
        $desc = "Admin {$user->name} changed status of job post {$job->title} (ID: {$id}) to {$request->status}." . ($reason ? " Reason: {$reason}" : "");

        \App\Models\ActivityLog::create([
            'admin_id' => $user->id,
            'action' => $actionName,
            'description' => $desc,
            'target_id' => $id,
            'target_type' => JobPost::class,
        ]);

        return response()->json(['message' => 'Job status successfully updated.', 'job' => $job]);
    }

    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $job = JobPost::findOrFail($id);
        $reason = $request->input('reason', 'Deleted by admin');
        $job->delete();

        \App\Models\ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'delete_job',
            'description' => "Admin {$user->name} soft-deleted job post {$job->title} (ID: {$id}). Reason: {$reason}",
            'target_id' => $id,
            'target_type' => JobPost::class,
        ]);

        return response()->json(['message' => 'Job successfully deleted.']);
    }

    public function restore(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $job = JobPost::withTrashed()->findOrFail($id);
        $job->restore();

        \App\Models\ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'restore_job',
            'description' => "Admin {$user->name} restored job post {$job->title} (ID: {$id}).",
            'target_id' => $id,
            'target_type' => JobPost::class,
        ]);

        return response()->json(['message' => 'Job successfully restored.']);
    }

    public function forceDelete(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $job = JobPost::withTrashed()->findOrFail($id);
        $jobTitle = $job->title;

        \Illuminate\Support\Facades\DB::transaction(function () use ($job, $id) {
            // 1. Delete saved jobs & job reactions
            \App\Models\SavedJob::where('job_post_id', $id)->delete();
            \App\Models\JobReaction::where('job_post_id', $id)->delete();

            // 2. Delete applications and associated reviews and conversations
            $applications = \App\Models\Application::withTrashed()->where('job_post_id', $id)->get();
            foreach ($applications as $app) {
                \App\Models\Conversation::where('application_id', $app->id)->delete();
                \App\Models\Review::withTrashed()->where('application_id', $app->id)->forceDelete();
                $app->forceDelete();
            }

            // 3. Delete activity logs targeting this job
            \App\Models\ActivityLog::where('target_id', $id)
                ->where('target_type', JobPost::class)
                ->delete();

            // 4. Force delete the job post
            $job->forceDelete();
        });

        \App\Models\ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'force_delete_job',
            'description' => "Admin {$user->name} permanently deleted job post {$jobTitle} (ID: {$id}).",
            'target_id' => $id,
            'target_type' => JobPost::class,
        ]);

        return response()->json(['message' => 'Job permanently deleted.']);
    }
}
