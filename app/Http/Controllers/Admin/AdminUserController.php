<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminUserController extends Controller
{
    protected \App\Services\SupabaseStorageService $storageService;

    public function __construct(\App\Services\SupabaseStorageService $storageService)
    {
        $this->storageService = $storageService;
    }
    public function index(Request $request)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = User::with([
            'workerProfile',
            'employerProfile',
            'reviewsReceived:id,reviewee_id,reviewer_role',
        ])->withCount([
            'jobPosts',
            'applications',
            'applications as completed_jobs_count' => fn($q) => $q->where('status', 'completed'),
            'reviewsReceived',
        ]);

        // Trashed filter for Archives
        if ($request->boolean('trashed')) {
            $query->onlyTrashed();
        }

        // Filters
        if ($request->role) {
            $query->where('role', $request->role);
        }
        if ($request->has('is_suspended')) {
            $query->where('is_suspended', $request->boolean('is_suspended'));
        }
        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'ILIKE', '%' . $request->search . '%')
                  ->orWhere('email', 'ILIKE', '%' . $request->search . '%');
            });
        }
        if ($request->municipality) {
            $query->where('municipality', $request->municipality);
        }

        if ($request->boolean('all')) {
            $users = $query->get();
            User::$deferDocumentSigning = true;
            try {
                return response()->json(['data' => $users->toArray()]);
            } finally {
                User::$deferDocumentSigning = false;
            }
        }

        $perPage = (int) $request->get('per_page', 15);
        $users = $query->paginate($perPage);

        return response()->json($users);
    }

    public function bulkStatus(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'is_suspended' => 'required|boolean',
            'duration' => 'nullable|string|in:1_day,3_days,1_week,2_weeks,3_weeks,1_month,6_months,1_year,forever,permanent',
            'reason' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $ids = $request->input('ids');
        $isSuspended = (bool) $request->input('is_suspended');
        $duration = $request->input('duration', 'forever');
        $reason = $request->input('reason');

        $users = User::whereIn('id', $ids)->where('role', '!=', 'admin')->get();
        $updatedCount = 0;

        foreach ($users as $targetUser) {
            $updateData = ['is_suspended' => $isSuspended];
            if ($isSuspended) {
                $updateData['suspension_reason'] = $reason;
                if ($duration === 'forever' || $duration === 'permanent') {
                    $updateData['is_permanently_banned'] = true;
                    $updateData['suspended_until'] = null;
                    $bannedType = 'banned';
                } else {
                    $updateData['is_permanently_banned'] = false;
                    $until = now();
                    switch ($duration) {
                        case '1_day': $until = $until->addDay(); break;
                        case '3_days': $until = $until->addDays(3); break;
                        case '1_week': $until = $until->addWeek(); break;
                        case '2_weeks': $until = $until->addWeeks(2); break;
                        case '3_weeks': $until = $until->addWeeks(3); break;
                        case '1_month': $until = $until->addMonth(); break;
                        case '6_months': $until = $until->addMonths(6); break;
                        case '1_year': $until = $until->addYear(); break;
                        default: $until = $until->addMonth(); break;
                    }
                    $updateData['suspended_until'] = $until;
                    $bannedType = 'suspended';
                }
                $targetUser->tokens()->delete();
                \App\Models\BannedIdentity::updateOrCreate(
                    ['user_id' => $targetUser->id],
                    [
                        'name' => $targetUser->name,
                        'email' => strtolower($targetUser->email),
                        'phone' => $targetUser->phone,
                        'role' => $targetUser->role,
                        'type' => $bannedType,
                        'reason' => $reason,
                        'admin_id' => $user->id,
                        'suspended_until' => $updateData['suspended_until'] ?? null,
                        'is_active' => true,
                    ]
                );
            } else {
                $updateData['suspended_until'] = null;
                $updateData['is_permanently_banned'] = false;
                $updateData['suspension_reason'] = null;
                \App\Models\BannedIdentity::where('user_id', $targetUser->id)->update(['is_active' => false]);
            }

            $targetUser->update($updateData);

            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => $isSuspended ? 'suspend_user' : 'unsuspend_user',
                'description' => "Admin {$user->name} " . ($isSuspended ? 'suspended' : 'unsuspended') . " user {$targetUser->name} (ID: {$targetUser->id})" . ($isSuspended && !empty($updateData['suspension_reason']) ? ". Reason: {$updateData['suspension_reason']}" : '') . ".",
                'target_id' => $targetUser->id,
                'target_type' => User::class,
            ]);
            $updatedCount++;
        }

        return response()->json([
            'message' => "Successfully updated {$updatedCount} user(s).",
            'updated_count' => $updatedCount
        ]);
    }

    public function bulkDestroy(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'reason' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $ids = $request->input('ids');
        $reason = $request->input('reason', 'Bulk deleted by admin');

        $users = User::whereIn('id', $ids)->where('role', '!=', 'admin')->get();
        $deletedCount = 0;

        foreach ($users as $targetUser) {
            $targetUser->tokens()->delete();
            $targetUser->delete();

            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'delete_user',
                'description' => "Admin {$user->name} deleted user {$targetUser->name} (ID: {$targetUser->id})." . ($reason ? " Reason: {$reason}" : ""),
                'target_id' => $targetUser->id,
                'target_type' => User::class,
            ]);
            $deletedCount++;
        }

        return response()->json([
            'message' => "Successfully deleted {$deletedCount} user(s).",
            'deleted_count' => $deletedCount
        ]);
    }

    public function update(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'is_suspended' => 'required|boolean',
            'duration' => 'nullable|string|in:1_day,3_days,1_week,2_weeks,3_weeks,1_month,6_months,1_year,forever,permanent',
            'reason' => 'nullable|string|max:500'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $targetUser = User::findOrFail($id);
        
        if ($targetUser->role === 'admin') {
            return response()->json(['message' => 'Cannot modify admin accounts.'], 403);
        }

        $isSuspended = (bool) $request->is_suspended;
        $updateData = ['is_suspended' => $isSuspended];

        if ($isSuspended) {
            $duration = $request->input('duration', 'forever');
            $reason = $request->input('reason');

            $updateData['suspension_reason'] = $reason;

            if ($duration === 'forever' || $duration === 'permanent') {
                $updateData['is_permanently_banned'] = true;
                $updateData['suspended_until'] = null;
                $bannedType = 'banned';
            } else {
                $updateData['is_permanently_banned'] = false;
                $until = now();
                switch ($duration) {
                    case '1_day': $until = $until->addDay(); break;
                    case '3_days': $until = $until->addDays(3); break;
                    case '1_week': $until = $until->addWeek(); break;
                    case '2_weeks': $until = $until->addWeeks(2); break;
                    case '3_weeks': $until = $until->addWeeks(3); break;
                    case '1_month': $until = $until->addMonth(); break;
                    case '6_months': $until = $until->addMonths(6); break;
                    case '1_year': $until = $until->addYear(); break;
                    default: $until = $until->addMonth(); break;
                }
                $updateData['suspended_until'] = $until;
                $bannedType = 'suspended';
            }

            $targetUser->tokens()->delete();

            // Record or update in BannedIdentity registry
            \App\Models\BannedIdentity::updateOrCreate(
                ['user_id' => $targetUser->id],
                [
                    'name' => $targetUser->name,
                    'email' => strtolower($targetUser->email),
                    'phone' => $targetUser->phone,
                    'role' => $targetUser->role,
                    'type' => $bannedType,
                    'reason' => $reason,
                    'admin_id' => $user->id,
                    'suspended_until' => $updateData['suspended_until'] ?? null,
                    'is_active' => true,
                ]
            );
        } else {
            $updateData['suspended_until'] = null;
            $updateData['is_permanently_banned'] = false;
            $updateData['suspension_reason'] = null;

            \App\Models\BannedIdentity::where('user_id', $targetUser->id)
                ->update(['is_active' => false]);
        }

        $targetUser->update($updateData);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => $isSuspended ? 'suspend_user' : 'unsuspend_user',
            'description' => "Admin {$user->name} " . ($isSuspended ? 'suspended' : 'unsuspended') . " user {$targetUser->name} (ID: {$targetUser->id})" . ($isSuspended && !empty($updateData['suspension_reason']) ? ". Reason: {$updateData['suspension_reason']}" : '') . ".",
            'target_id' => $targetUser->id,
            'target_type' => User::class,
        ]);

        return response()->json(['message' => 'User updated successfully.', 'user' => $targetUser]);
    }

    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $targetUser = User::findOrFail($id);
        
        if ($targetUser->role === 'admin') {
            return response()->json(['message' => 'Cannot delete admin accounts.'], 403);
        }

        $reason = $request->input('reason', 'Deleted by admin');

        $targetUser->delete();

        \App\Models\BannedIdentity::create([
            'user_id' => $targetUser->id,
            'name' => $targetUser->name,
            'email' => strtolower($targetUser->email),
            'phone' => $targetUser->phone,
            'role' => $targetUser->role,
            'type' => 'deleted_by_admin',
            'reason' => $reason,
            'admin_id' => $user->id,
            'is_active' => true,
        ]);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'delete_user',
            'description' => "Admin {$user->name} deleted user {$targetUser->name} (ID: {$targetUser->id})" . ($request->filled('reason') ? ". Reason: {$reason}" : '') . ".",
            'target_id' => $targetUser->id,
            'target_type' => User::class,
        ]);

        return response()->json(['message' => 'User successfully deleted.']);
    }

    public function blacklist(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = \App\Models\BannedIdentity::with(['admin:id,name,email', 'user']);

        if ($request->type && $request->type !== 'all') {
            $query->where('type', $request->type);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->search) {
            $search = $request->search;
            $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $query->where(function ($q) use ($search, $like) {
                $q->where('name', $like, "%{$search}%")
                  ->orWhere('email', $like, "%{$search}%")
                  ->orWhere('phone', $like, "%{$search}%")
                  ->orWhere('reason', $like, "%{$search}%");
            });
        }

        $counts = [
            'total' => \App\Models\BannedIdentity::count(),
            'banned' => \App\Models\BannedIdentity::where('type', 'banned')->where('is_active', true)->count(),
            'suspended' => \App\Models\BannedIdentity::where('type', 'suspended')->where('is_active', true)->count(),
            'deleted_by_admin' => \App\Models\BannedIdentity::where('type', 'deleted_by_admin')->count(),
            'self_deleted' => \App\Models\BannedIdentity::where('type', 'self_deleted')->count(),
        ];

        if ($request->boolean('all')) {
            return response()->json([
                'counts' => $counts,
                'data' => $query->latest()->get()
            ]);
        }

        $perPage = (int) $request->get('per_page', 15);
        $paginated = $query->latest()->paginate($perPage);

        return response()->json([
            'counts' => $counts,
            'data' => $paginated->items(),
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
        ]);
    }

    public function liftBlacklist(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $identity = \App\Models\BannedIdentity::findOrFail($id);
        $identity->update(['is_active' => false]);

        if ($identity->user_id) {
            $targetUser = User::withTrashed()->find($identity->user_id);
            if ($targetUser) {
                $targetUser->update([
                    'is_suspended' => false,
                    'is_permanently_banned' => false,
                    'suspended_until' => null,
                    'suspension_reason' => null,
                ]);
            }
        }

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'lift_blacklist',
            'description' => "Admin {$user->name} lifted restriction for identity {$identity->name} ({$identity->email}).",
            'target_id' => $identity->id,
            'target_type' => \App\Models\BannedIdentity::class,
        ]);

        return response()->json(['message' => 'Restriction lifted successfully.', 'identity' => $identity]);
    }

    public function restore(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $targetUser = User::withTrashed()->findOrFail($id);
        $targetUser->restore();

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'restore_user',
            'description' => "Admin {$user->name} restored user {$targetUser->name} (ID: {$targetUser->id}).",
            'target_id' => $targetUser->id,
            'target_type' => User::class,
        ]);

        return response()->json(['message' => 'User successfully restored.']);
    }

    public function forceDelete(Request $request, int $id)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $targetUser = User::withTrashed()->findOrFail($id);
        
        if ($targetUser->role === 'admin') {
            return response()->json(['message' => 'Cannot delete admin accounts.'], 403);
        }

        $deletedUserName = $targetUser->name;

        \Illuminate\Support\Facades\DB::transaction(function () use ($targetUser, $id) {
            // 1. Delete conversations where user is worker or employer (and cascades messages)
            \App\Models\Conversation::where('employer_id', $id)
                ->orWhere('worker_id', $id)
                ->delete();

            // 2. Delete messages sent by user
            \App\Models\Message::where('sender_id', $id)->delete();

            // 3. Delete job reactions & saved jobs
            \App\Models\JobReaction::where('user_id', $id)->delete();
            \App\Models\SavedJob::where('user_id', $id)->delete();

            // 4. Delete reviews given or received
            \App\Models\Review::withTrashed()
                ->where('reviewer_id', $id)
                ->orWhere('reviewee_id', $id)
                ->forceDelete();

            // 5. Delete support tickets submitted by user
            \App\Models\SupportTicket::where('user_id', $id)->delete();

            // 6. Delete applications submitted by user (and any associated conversations/reviews)
            $applications = \App\Models\Application::withTrashed()->where('worker_id', $id)->get();
            foreach ($applications as $app) {
                \App\Models\Conversation::where('application_id', $app->id)->delete();
                \App\Models\Review::withTrashed()->where('application_id', $app->id)->forceDelete();
                $app->forceDelete();
            }

            // 7. Delete job posts posted by user (and their applications, reactions, saved jobs)
            $jobs = \App\Models\JobPost::withTrashed()->where('employer_id', $id)->get();
            foreach ($jobs as $job) {
                \App\Models\JobReaction::where('job_post_id', $job->id)->delete();
                \App\Models\SavedJob::where('job_post_id', $job->id)->delete();
                $jobApps = \App\Models\Application::withTrashed()->where('job_post_id', $job->id)->get();
                foreach ($jobApps as $jApp) {
                    \App\Models\Conversation::where('application_id', $jApp->id)->delete();
                    \App\Models\Review::withTrashed()->where('application_id', $jApp->id)->forceDelete();
                    $jApp->forceDelete();
                }
                $job->forceDelete();
            }

            // 8. Delete worker profile and its child relations
            if ($targetUser->workerProfile) {
                $wp = $targetUser->workerProfile;
                \Illuminate\Support\Facades\DB::table('worker_skill')->where('worker_profile_id', $wp->id)->delete();
                \App\Models\WorkerExperience::where('worker_profile_id', $wp->id)->delete();
                \App\Models\WorkerCharacterReference::where('worker_profile_id', $wp->id)->delete();
                $wp->forceDelete();
            }

            // 9. Delete employer profile
            if ($targetUser->employerProfile) {
                $targetUser->employerProfile->forceDelete();
            }

            // 10. Delete referrals
            \App\Models\Referral::where('new_user_id', $id)->delete();

            // 11. Delete notifications targeting or belonging to user
            \Illuminate\Support\Facades\DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $id)
                ->delete();

            // 12. Delete email OTPs & password reset OTPs
            \App\Models\EmailOtp::where('user_id', $id)->delete();
            \Illuminate\Support\Facades\DB::table('password_reset_otps')->where('email', $targetUser->email)->delete();

            // 13. Delete target activity logs where target_id = $id AND target_type = User::class
            \App\Models\ActivityLog::where('target_id', $id)
                ->where('target_type', User::class)
                ->delete();

            // 14. Delete blocked_users where blocker_id = $id or blocked_id = $id
            \App\Models\BlockedUser::where('blocker_id', $id)
                ->orWhere('blocked_id', $id)
                ->delete();

            // 15. Force delete the user record
            $targetUser->forceDelete();
        });

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'force_delete_user',
            'description' => "Admin {$user->name} permanently deleted user {$deletedUserName} (ID: {$id}).",
            'target_id' => $id,
            'target_type' => User::class,
        ]);

        return response()->json(['message' => 'User permanently deleted.']);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $targetUser = User::withTrashed()->with([
            'workerProfile.skills',
            'workerProfile.experiences',
            'workerProfile.references',
            'employerProfile'
        ])->findOrFail($id);

        if ($targetUser->document_url) {
            $targetUser->document_url = $this->storageService->getSignedUrl($targetUser->document_url);
        }
        if ($targetUser->document_back_url) {
            $targetUser->document_back_url = $this->storageService->getSignedUrl($targetUser->document_back_url);
        }
        if ($targetUser->selfie_url) {
            $targetUser->selfie_url = $this->storageService->getSignedUrl($targetUser->selfie_url);
        }
        if ($targetUser->business_documents && is_array($targetUser->business_documents)) {
            $targetUser->business_documents = array_map(function ($doc) {
                return $this->storageService->getSignedUrl($doc);
            }, $targetUser->business_documents);
        }

        $stats = [
            'average_rating'      => $targetUser->reviewsReceived()->avg('overall_rating') ?: 0.0,
            'reviews_count'       => $targetUser->reviewsReceived()->count(),
            'blocked_users_count' => $targetUser->blockedUsers()->count(),
            'blocked_by_count'    => $targetUser->blockedByUsers()->count(),
        ];

        if ($targetUser->role === 'employer') {
            $stats['job_posts_count'] = \App\Models\JobPost::withTrashed()->where('employer_id', $id)->count();
            $stats['hired_workers_count'] = \App\Models\Application::whereHas('job', function ($q) use ($id) {
                $q->where('employer_id', $id);
            })->whereIn('status', ['accepted', 'completed'])->count();
        } elseif ($targetUser->role === 'worker') {
            $stats['applications_count'] = \App\Models\Application::where('worker_id', $id)->count();
            $stats['completed_jobs_count'] = \App\Models\Application::where('worker_id', $id)->where('status', 'completed')->count();
        }

        return response()->json([
            'user' => $targetUser,
            'stats' => $stats
        ]);
    }

    public function posts(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = \App\Models\JobPost::withTrashed()
            ->where('employer_id', $id)
            ->latest();

        if ($request->search) {
            $query->where('title', 'ILIKE', '%' . $request->search . '%');
        }

        if ($request->status && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $posts = $query->paginate(5);

        // Location Privacy: hide exact_location details
        $posts->getCollection()->transform(function ($post) {
            unset($post->exact_location);
            return $post;
        });

        return response()->json($posts);
    }

    public function applications(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = \App\Models\Application::where('worker_id', $id)
            ->with(['job.employer', 'reviews'])
            ->latest();

        if ($request->search) {
            $query->whereHas('job', function ($q) use ($request) {
                $q->where('title', 'ILIKE', '%' . $request->search . '%');
            });
        }

        if ($request->status && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $apps = $query->paginate(5);

        // Location Privacy: hide exact_location details
        $apps->getCollection()->transform(function ($app) {
            if ($app->job) {
                unset($app->job->exact_location);
            }
            return $app;
        });

        return response()->json($apps);
    }

    public function hired(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = \App\Models\Application::whereHas('job', function ($q) use ($id) {
                $q->where('employer_id', $id);
            })
            ->whereIn('status', ['accepted', 'completed'])
            ->with(['worker', 'job'])
            ->latest();

        if ($request->search) {
            $query->whereHas('worker', function ($q) use ($request) {
                $q->where('name', 'ILIKE', '%' . $request->search . '%');
            });
        }

        $hired = $query->paginate(5);

        // Location Privacy: hide exact_location details
        $hired->getCollection()->transform(function ($item) {
            if ($item->job) {
                unset($item->job->exact_location);
            }
            return $item;
        });

        return response()->json($hired);
    }

    public function reviews(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $reviews = \App\Models\Review::where('reviewee_id', $id)
            ->with('reviewer')
            ->latest()
            ->paginate(5);

        return response()->json($reviews);
    }

    public function reports(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $jobIds = \App\Models\JobPost::withTrashed()->where('employer_id', $id)->pluck('id');

        $reports = \App\Models\Report::with(['reporter'])
            ->where(function ($q) use ($id, $jobIds) {
                $q->where('reporter_id', $id)
                  ->orWhere(function ($sq) use ($id) {
                      $sq->where('reportable_type', \App\Models\User::class)
                         ->where('reportable_id', $id);
                  })
                  ->orWhere(function ($sq) use ($jobIds) {
                      $sq->where('reportable_type', \App\Models\JobPost::class)
                         ->whereIn('reportable_id', $jobIds);
                  });
            })
            ->latest()
            ->paginate(5);

        return response()->json($reports);
    }

    public function logs(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $logs = \App\Models\ActivityLog::with('admin:id,name,email,avatar_url')
            ->where('admin_id', $id)
            ->orWhere(function ($q) use ($id) {
                $q->where('target_type', \App\Models\User::class)
                  ->where('target_id', $id);
            })
            ->latest()
            ->paginate(5);

        return response()->json($logs);
    }

    public function blocks(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $blocked = \App\Models\BlockedUser::with('blocked:id,name,email,role,avatar_url')
            ->where('blocker_id', $id)
            ->latest()
            ->get();

        $blockedBy = \App\Models\BlockedUser::with('blocker:id,name,email,role,avatar_url')
            ->where('blocked_id', $id)
            ->latest()
            ->get();

        return response()->json([
            'blocked'    => $blocked,
            'blocked_by' => $blockedBy,
        ]);
    }
}
