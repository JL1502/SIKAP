<?php

/**
 * ============================================================================
 * Job Postings Marketplace Controller (JobController.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Handles CRUD operations, search/skill/location filtering, media uploads
 *     (photos/videos to Supabase Storage), soft-delete archiving/restoration, and
 *     completion marking for blue-collar and informal sector job postings in Bulan.
 *
 * (b) Key Business Rules Enforced:
 *     - Active Job Cap: An Employer can have at most 5 active (`open` or `closed_in_progress`)
 *       job posts simultaneously to prevent marketplace spam and encourage timely completion.
 *     - Dual-Layer Idempotency Guard: Prevents accidental double-posting on slow mobile
 *       connections using both an `X-Idempotency-Key` cache lock (5-minute TTL) and a
 *       30-second duplicate title check per employer.
 *     - 2-Tier Profanity Moderation: Validates `title`, `description`, `categories`,
 *       `exact_location`, and `tools_required` via `no_profanity` (Tier-1 hard block) and
 *       scans saved job text via `ProfanityService::check()` to auto-flag Tier-2 context words.
 *     - DOLE Region V Wage Normalization Support: Stores structured `compensation` and
 *       `rate_unit` (`per_day`, `per_hour`, `per_project`, `per_piece`) along with `duration`
 *       and `duration_unit`, enabling the `JobPost::normalized_hourly_wage` accessor to
 *       compute standardized hourly wages benchmarked against DOLE Region V (₱455/day = ₱56.88/hr in Sorsogon).
 *     - Safe Deletion Guard: Prevents deleting a job post if any application is currently in
 *       `accepted` or `employer_confirmed` status.
 *
 * (c) Data Flow:
 *     HTTP Request -> Role & Active-Job-Limit Guards -> Validator (`no_profanity`)
 *     -> Idempotency Check -> `JobPost` Model & `SupabaseStorageService` (Signed URLs / Media)
 *     -> `ProfanityService` (Tier-2 Flagging) & `ActivityLog` -> Paginated / JSON Response.
 * ============================================================================
 */

namespace App\Http\Controllers;

use App\Models\JobPost;
use App\Models\JobReaction;
use App\Models\ActivityLog;
use App\Services\ApplicationService;
use App\Services\SupabaseStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class JobController extends Controller
{
    protected ApplicationService $applicationService;
    protected SupabaseStorageService $supabaseStorageService;

    public function __construct(ApplicationService $applicationService, SupabaseStorageService $supabaseStorageService)
    {
        $this->applicationService = $applicationService;
        $this->supabaseStorageService = $supabaseStorageService;
    }

    /**
     * Public/Authenticated Job Feed (`GET /api/v1/jobs`):
     * Returns open jobs with available slots (`accepted_count < slots`), supporting
     * cross-DB case-insensitive filtering (`ILIKE` on PostgreSQL, `LIKE` on SQLite)
     * by skills, category, barangay, municipality, and keyword search.
     */
    public function index(Request $request)
    {
        $query = JobPost::query()->with([
            'employer' => fn($q) => $q
                ->with(['employerProfile', 'reviewsReceived:id,reviewee_id,reviewer_role'])
                ->withCount(['applications as completed_jobs_count' => fn($aq) => $aq->where('status', 'completed')]),
        ])->withCount([
            'applications as active_applications_count' => fn($q) => $q->whereIn('status', ['employer_confirmed', 'accepted', 'completed']),
        ])
            ->whereNull('deleted_at')
            ->where('status', '!=', 'suspended');

        $statusFilter = $request->get('status', 'open');
        $query->where('status', $statusFilter);

        if ($statusFilter === 'open') {
            $query->whereColumn('accepted_count', '<', 'slots');
        }

        $user = $this->resolveUser($request);
        if ($user && $user->role === 'worker') {
            $query->withExists(['applications as is_applied' => function ($q) use ($user) {
                $q->where('worker_id', $user->id)->where('status', '!=', 'withdrawn');
            }]);
            $query->withExists(['applications as is_withdrawn' => function ($q) use ($user) {
                $q->where('worker_id', $user->id)->where('status', 'withdrawn');
            }]);
        }


        // Filters
        $dbDriver = config('database.default');
        $likeOperator = $dbDriver === 'sqlite' ? 'LIKE' : 'ILIKE';

        if ($request->has('skills') && !$request->search) {
            $skills = (array) $request->skills;
            $skills = array_filter(array_map('trim', $skills));
            if (!empty($skills)) {
                $query->where(function ($q) use ($skills, $likeOperator, $dbDriver) {
                    foreach ($skills as $skill) {
                        $escapedSkill = preg_quote($skill, '/');
                        $q->orWhere('category', $likeOperator, '%' . $skill . '%')
                          ->orWhere('categories', $likeOperator, '%' . $skill . '%');

                        if ($dbDriver === 'pgsql') {
                            $q->orWhereRaw('title ~* ?', ['\y' . $escapedSkill . '\y'])
                              ->orWhereRaw('description ~* ?', ['\y' . $escapedSkill . '\y']);
                        } else {
                            $padSql = "(' ' || LOWER(REPLACE(REPLACE(REPLACE(REPLACE(%s, '.', ' '), ',', ' '), '!', ' '), '?', ' ')) || ' ') LIKE ?";
                            $q->orWhereRaw(sprintf($padSql, 'title'), ['% ' . strtolower($skill) . ' %'])
                              ->orWhereRaw(sprintf($padSql, 'description'), ['% ' . strtolower($skill) . ' %']);
                        }
                    }
                });
            }
        }

        if ($request->category && !$request->has('skills')) {
            $cat = $request->category;
            $query->where(function ($q) use ($cat, $likeOperator) {
                $q->where('category', $likeOperator, '%' . $cat . '%')
                  ->orWhere('categories', $likeOperator, '%' . $cat . '%')
                  ->orWhere('title', $likeOperator, '%' . $cat . '%');
            });
        }
        if ($request->barangay) {
            $query->where('barangay', $request->barangay);
        }
        if ($request->municipality) {
            $query->where('municipality', $request->municipality);
        }
        if ($request->search) {
            $query->where('title', $likeOperator, '%' . $request->search . '%');
        }

        $user = $this->resolveUser($request);
        $userId = $user?->id;

        // Eager-load reaction count
        $query->withCount(['reactions as reactions_count' => function ($q) {
            $q->where('type', 'heart');
        }]);

        // Eager-load whether current user has reacted
        if ($userId) {
            $query->withExists(['reactions as user_has_reacted' => function ($q) use ($userId) {
                $q->where('user_id', $userId)->where('type', 'heart');
            }]);
        } else {
            // No user — add a raw false select
            $query->addSelect(\DB::raw('0 as user_has_reacted'));
        }

        $perPage = min((int) $request->get('per_page', 20), 50);
        $jobs = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        return response()->json($jobs);
    }

    public function show(Request $request, int $id)
    {
        $job = JobPost::query()->with('employer.employerProfile')
            ->whereNull('deleted_at')
            ->where('status', '!=', 'suspended')
            ->findOrFail($id);

        $user = $this->resolveUser($request);

        // Block employers who are NOT the posting employer from viewing via deep link
        if ($user && $user->role === 'employer' && $job->employer_id !== $user->id) {
            return response()->json(['message' => 'You are not authorized to view this job post.'], 403);
        }

        $reactionsCount  = $job->reactions()->where('type', 'heart')->count();
        $userHasReacted  = $user ? $job->reactions()->where('user_id', $user->id)->where('type', 'heart')->exists() : false;

        $job->reactions_count  = $reactionsCount;
        $job->user_has_reacted = $userHasReacted;

        if ($user && $user->role === 'worker') {
            $application = \App\Models\Application::where('job_post_id', $job->id)
                ->where('worker_id', $user->id)
                ->where('status', '!=', 'withdrawn')
                ->first();
            $job->is_applied = !is_null($application);
            $job->has_applied = !is_null($application);
            $job->application_id = $application ? $application->id : null;
            $job->application_status = $application ? $application->status : null;
        }

        if ($job->employer && $job->employer->business_documents) {
            $docs = is_array($job->employer->business_documents)
                ? $job->employer->business_documents
                : json_decode($job->employer->business_documents, true);
            if (is_array($docs)) {
                $job->employer->business_documents = array_map(function ($doc) {
                    return $this->supabaseStorageService->getSignedUrl($doc);
                }, $docs);
            }
        }

        return response()->json($job);
    }

    public function myJobs(Request $request)
    {
        $user = $request->user();

        if ($user->role === 'employer') {
            $jobs = JobPost::query()->with([
                'applications.worker.workerProfile.skills',
                'applications.worker.workerProfile.experiences',
                'applications.worker.workerProfile.references',
                'applications.reviews',
            ])
                ->withCount(['reactions as reactions_count' => function ($q) {
                    $q->where('type', 'heart');
                }])
                ->where('employer_id', $user->id)
                ->where('status', '!=', 'suspended')
                ->whereNull('deleted_at')
                ->paginate(15);
        } elseif ($user->role === 'worker') {
            $jobs = JobPost::query()->whereHas('applications', function ($query) use ($user) {
                $query->where('worker_id', $user->id);
            })
            ->with(['employer', 'applications' => function ($query) use ($user) {
                $query->where('worker_id', $user->id)->with('reviews');
            }])
            ->withCount(['reactions as reactions_count' => function ($q) {
                $q->where('type', 'heart');
            }])
            ->where('status', '!=', 'suspended')
            ->whereNull('deleted_at')
            ->paginate(15);
        } else {
            return response()->json(['message' => 'Invalid role.'], 403);
        }

        $jobs->getCollection()->transform(function ($job) use ($user) {
            if ($job->relationLoaded('applications')) {
                $job->applications->transform(function ($app) use ($user) {
                    $userReview = $app->relationLoaded('reviews')
                        ? $app->reviews->firstWhere('reviewer_id', $user->id)
                        : null;
                    $app->has_reviewed = (bool) $userReview;
                    $app->user_review = $userReview ? [
                        'id' => $userReview->id,
                        'overall_rating' => (float) $userReview->overall_rating,
                        'comment' => $userReview->comment,
                        'created_at' => $userReview->created_at?->toISOString(),
                    ] : null;
                    return $app;
                });
            }
            return $job;
        });

        return response()->json($jobs);
    }

    /**
     * Creates a new job post (`POST /api/v1/jobs`):
     * - Enforces the max 5 active jobs per employer rule (`open` + `closed_in_progress`).
     * - Validates text fields against Tier-1 profanity (`no_profanity`) and stores compensation + `rate_unit`
     *   for DOLE Region V hourly wage normalization.
     * - Applies a 2-layer idempotency check (`X-Idempotency-Key` cache + 30s duplicate title check).
     * - Scans saved content via `ProfanityService::check()` to auto-report Tier-2 flagged terms.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can create jobs.'], 403);
        }

        // Guard: Employer may not have more than 5 active jobs
        $activeJobsCount = JobPost::query()->where('employer_id', $user->id)
            ->whereIn('status', ['open', 'closed_in_progress'])
            ->whereNull('deleted_at')
            ->count();

        if ($activeJobsCount >= 5) {
            return response()->json(['message' => 'Maximum active jobs limit reached.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255|no_profanity',
            'description' => 'required|string|no_profanity',
            'categories' => 'required|json|no_profanity',
            'barangay' => 'required|string|exists:barangays,name',
            'municipality' => 'required|string|exists:municipalities,name',
            'duration' => 'nullable|integer|min:1',
            'duration_unit' => 'nullable|in:Hours,Days,Weeks,Months,None',
            'schedule_date' => 'nullable|date',
            'exact_location' => 'nullable|string|max:255|no_profanity',
            'tools_required' => 'nullable|string|no_profanity',
            'compensation' => 'required|numeric|min:0',
            'rate_unit' => 'required|string|in:per_day,per_hour,per_project,per_piece',
            'slots' => 'required|integer|min:1',
            'photos' => 'nullable|array|max:5',
            'video_url' => 'nullable|string|max:2048'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $jobData = $request->except(['photos', 'video']);
        if (isset($jobData['duration_unit']) && $jobData['duration_unit'] === 'None') {
            $jobData['duration'] = null;
            $jobData['duration_unit'] = null;
        }
        $categoriesArray = json_decode($request->categories, true);
        $jobData['categories'] = $categoriesArray;
        $jobData['category'] = !empty($categoriesArray) ? $categoriesArray[0] : 'General';
        $jobData['duration_type'] = !empty($jobData['duration']) ? 'project-based' : 'daily';
        $jobData['rate_unit'] = $request->rate_unit;
        if ($request->has('is_urgent')) {
            $jobData['is_urgent'] = filter_var($request->is_urgent, FILTER_VALIDATE_BOOLEAN);
        }
        
        if ($request->has('photos')) {
            $jobData['photos'] = is_array($request->photos) ? $request->photos : json_decode($request->photos, true);
        }

        if ($request->filled('video_url')) {
            $jobData['video_url'] = $request->video_url;
        }

        // Idempotency / duplicate submission guard (within 60 seconds)
        $idempotencyKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        if ($idempotencyKey) {
            $cachedJobId = \Illuminate\Support\Facades\Cache::get("job_idem_{$user->id}_{$idempotencyKey}");
            if ($cachedJobId) {
                $existingJob = JobPost::query()->find($cachedJobId);
                if ($existingJob) {
                    return response()->json($existingJob, 200);
                }
            }
        }

        // Secondary duplicate check: same employer, same title, created within 30 seconds
        $recentDuplicate = JobPost::query()
            ->where('employer_id', $user->id)
            ->where('title', $request->title)
            ->where('created_at', '>=', now()->subSeconds(30))
            ->first();
        if ($recentDuplicate) {
            return response()->json($recentDuplicate, 200);
        }

        $job = JobPost::query()->create(array_merge(
            $jobData,
            ['employer_id' => $user->id, 'status' => 'open']
        ));

        if ($idempotencyKey) {
            \Illuminate\Support\Facades\Cache::put("job_idem_{$user->id}_{$idempotencyKey}", $job->id, 300);
        }

        // Check for flagged words in job content (context review tier)
        $jobText = ($request->title ?? '') . ' ' . ($request->description ?? '') . ' ' . ($request->tools_required ?? '');
        $profanityCheck = \App\Services\ProfanityService::check($jobText);
        if ($profanityCheck && $profanityCheck['action'] === 'flag') {
            \App\Services\ProfanityService::createFlagReport($job, $profanityCheck['word'], $job->title . ': ' . $job->description);
        }

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'job_posted',
            'description' => "Posted a new job: \"{$job->title}\".",
            'target_id' => $job->id,
            'target_type' => JobPost::class,
        ]);

        return response()->json(['message' => 'Job created successfully.', 'job' => $job], 201);
    }

    public function update(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can update jobs.'], 403);
        }

        $job = JobPost::query()->where('employer_id', $user->id)
            ->where('status', 'open')
            ->whereNull('deleted_at')
            ->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'title' => 'nullable|string|max:255|no_profanity',
            'description' => 'nullable|string|no_profanity',
            'categories' => 'nullable|json|no_profanity',
            'barangay' => 'nullable|string|exists:barangays,name',
            'municipality' => 'nullable|string|exists:municipalities,name',
            'duration' => 'nullable|integer|min:1',
            'duration_unit' => 'nullable|in:Hours,Days,Weeks,Months,None',
            'schedule_date' => 'nullable|date',
            'exact_location' => 'nullable|string|max:255|no_profanity',
            'tools_required' => 'nullable|string|no_profanity',
            'compensation' => 'nullable|numeric|min:0',
            'rate_unit' => 'nullable|string|in:per_day,per_hour,per_project,per_piece',
            'slots' => 'nullable|integer|min:1',
            'is_urgent' => 'nullable|boolean',
            'photos' => 'nullable|array|max:5',
            'video_url' => 'nullable|string|max:2048'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $validatedData = $validator->validated();
        if (isset($validatedData['duration_unit']) && $validatedData['duration_unit'] === 'None') {
            $validatedData['duration'] = null;
            $validatedData['duration_unit'] = null;
        }
        if ($request->has('is_urgent')) {
            $validatedData['is_urgent'] = filter_var($request->is_urgent, FILTER_VALIDATE_BOOLEAN);
        }
        if ($request->has('categories')) {
            $categoriesArray = json_decode($request->categories, true);
            $validatedData['categories'] = $categoriesArray;
            $validatedData['category'] = !empty($categoriesArray) ? $categoriesArray[0] : 'General';
        }
        if ($request->has('duration')) {
            $validatedData['duration_type'] = !empty($validatedData['duration']) ? 'project-based' : 'daily';
        }
        if ($request->has('photos')) {
            $validatedData['photos'] = is_array($request->photos) ? $request->photos : json_decode($request->photos, true);
        }
        if ($request->has('video_url')) {
            $validatedData['video_url'] = $request->video_url;
        }

        $job->update($validatedData);

        // Check for flagged words in updated job content (context review tier)
        $jobText = $job->title . ' ' . $job->description . ' ' . ($job->tools_required ?? '');
        $profanityCheck = \App\Services\ProfanityService::check($jobText);
        if ($profanityCheck && $profanityCheck['action'] === 'flag') {
            \App\Services\ProfanityService::createFlagReport($job, $profanityCheck['word'], $job->title . ': ' . $job->description);
        }

        return response()->json(['message' => 'Job updated successfully.', 'job' => $job]);
    }

    public function destroy(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can delete jobs.'], 403);
        }

        $job = JobPost::query()->where('employer_id', $user->id)
            ->whereNull('deleted_at')
            ->findOrFail($id);

        // Guard: job must have no accepted/confirmed applications
        if ($job->applications()->whereIn('status', ['accepted', 'employer_confirmed'])->exists()) {
            return response()->json(['message' => 'Cannot delete job with accepted applications.'], 422);
        }

        $job->delete();

        return response()->json(['message' => 'Job deleted successfully.']);
    }

    public function markComplete(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can mark jobs complete.'], 403);
        }

        $job = JobPost::query()->where('employer_id', $user->id)
            ->whereNull('deleted_at')
            ->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'application_id' => 'nullable|integer',
            'early_completion_reason' => 'nullable|string|in:finished_early,mutual_agreement,terminated',
            'early_completion_note' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $earlyReason = $request->input('early_completion_reason');
        $earlyNote = $request->input('early_completion_note');

        if ($request->filled('application_id')) {
            $application = \App\Models\Application::query()
                ->where('job_post_id', $job->id)
                ->findOrFail((int) $request->input('application_id'));
            $this->applicationService->completeApplication($application, $earlyReason, $earlyNote);
        } else {
            $this->applicationService->markJobComplete($job, $earlyReason, $earlyNote);
        }

        try {
            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'job_completed',
                'description' => "Job \"{$job->title}\" was marked as completed.",
                'target_id' => $job->id,
                'target_type' => JobPost::class,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ActivityLog failed on markComplete: ' . $e->getMessage());
        }

        return response()->json(['message' => 'Job marked as complete.']);
    }

    public function uploadPhoto(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can upload photos.'], 403);
        }

        $imageRule = function ($attribute, $value, $fail) {
            if (!$value instanceof \Illuminate\Http\UploadedFile) {
                return;
            }
            $allowedExts = ['jpeg', 'jpg', 'png', 'webp', 'heic', 'heif', 'jfif'];
            $ext = strtolower($value->getClientOriginalExtension() ?: ($value->guessExtension() ?: ''));
            if (!in_array($ext, $allowedExts)) {
                $fail("The {$attribute} must be an image (jpg, jpeg, png, webp, heic).");
                return;
            }
            $mime = strtolower($value->getMimeType() ?: $value->getClientMimeType() ?: '');
            $allowedMimes = [
                'image/jpeg', 'image/pjpeg', 'image/png', 'image/x-png',
                'image/webp', 'image/heic', 'image/heif', 'image/jfif',
                'application/octet-stream',
            ];
            if (!empty($mime) && !in_array($mime, $allowedMimes) && !str_starts_with($mime, 'image/')) {
                $fail("The {$attribute} must be a valid image file.");
            }
        };

        $validator = Validator::make($request->all(), [
            'photo' => ['required', 'file', 'max:10240', $imageRule],
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $photo = $request->file('photo');
        $ext = strtolower($photo->getClientOriginalExtension() ?: ($photo->guessExtension() ?: 'jpg'));
        if (empty($ext) || $ext === 'bin') {
            $ext = 'jpg';
        }
        $photoPath = 'job_posts/' . $user->id . '_photo_pre_' . uniqid() . '_' . time() . '.' . $ext;
        $url = $this->supabaseStorageService->upload($photo, $photoPath, 'job-posts');

        return response()->json(['url' => $url]);
    }

    public function uploadVideo(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can upload videos.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'video' => 'required|file|mimes:mp4,mov,avi,quicktime,3gpp|max:10240',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $video = $request->file('video');
        $extension = $video->getClientOriginalExtension() ?: $video->extension() ?: 'mp4';
        $videoPath = 'job_posts/' . $user->id . '_video_pre_' . uniqid() . '_' . time() . '.' . $extension;
        $url = $this->supabaseStorageService->upload($video, $videoPath, 'job-posts');

        return response()->json(['url' => $url]);
    }

    public function archived(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $jobs = JobPost::onlyTrashed()
            ->with(['applications'])
            ->withCount(['reactions as reactions_count' => function ($q) {
                $q->where('type', 'heart');
            }])
            ->where('employer_id', $user->id)
            ->paginate(15);

        return response()->json($jobs);
    }

    public function restore(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $job = JobPost::onlyTrashed()
            ->where('employer_id', $user->id)
            ->findOrFail($id);

        $job->restore();

        return response()->json(['message' => 'Job restored successfully.']);
    }
}
