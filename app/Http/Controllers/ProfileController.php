<?php

namespace App\Http\Controllers;

use App\Models\Skill;
use App\Models\User;
use App\Models\WorkerCharacterReference;
use App\Models\WorkerExperience;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

use App\Services\SupabaseStorageService;
use App\Services\ReputationService;

class ProfileController extends Controller
{
    protected SupabaseStorageService $supabaseStorageService;
    protected ReputationService $reputationService;

    public function __construct(
        SupabaseStorageService $supabaseStorageService,
        ReputationService $reputationService
    ) {
        $this->supabaseStorageService = $supabaseStorageService;
        $this->reputationService = $reputationService;
    }

    public function onboardRole(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $targetRole = $request->target_role;

        if ($targetRole === 'employer') {
            $imageDocRule = function ($attribute, $value, $fail) {
                if (!$value instanceof \Illuminate\Http\UploadedFile) {
                    return;
                }
                $allowedExts = ['jpeg', 'jpg', 'png', 'webp', 'heic', 'heif', 'jfif', 'pdf'];
                $ext = strtolower($value->getClientOriginalExtension() ?: ($value->guessExtension() ?: ''));
                if (!in_array($ext, $allowedExts)) {
                    $fail("The {$attribute} must be a valid image or PDF document (jpg, jpeg, png, webp, heic, pdf).");
                    return;
                }
                $mime = strtolower($value->getMimeType() ?: $value->getClientMimeType() ?: '');
                $allowedMimes = [
                    'image/jpeg', 'image/pjpeg', 'image/png', 'image/x-png',
                    'image/webp', 'image/heic', 'image/heif', 'image/jfif',
                    'application/pdf', 'application/x-pdf', 'application/octet-stream',
                ];
                if (!empty($mime) && !in_array($mime, $allowedMimes) && !str_starts_with($mime, 'image/')) {
                    $fail("The {$attribute} must be a valid image or PDF document.");
                }
            };

            $validator = Validator::make($request->all(), [
                'business_documents' => 'nullable|array|max:3',
                'business_documents.*' => ['file', 'max:10240', $imageDocRule],
            ]);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            if ($request->hasFile('business_documents')) {
                $businessDocs = $user->business_documents ?? [];
                foreach ($request->file('business_documents') as $key => $doc) {
                    $ext = strtolower($doc->getClientOriginalExtension() ?: ($doc->guessExtension() ?: 'pdf'));
                    if (empty($ext) || $ext === 'bin') {
                        $ext = 'pdf';
                    }
                    $docPath = 'business_docs/' . $user->id . '_' . $key . '_' . time() . '.' . $ext;
                    try {
                        $docUrl = $this->supabaseStorageService->upload($doc, $docPath);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::error('Supabase business doc upload failed, falling back to local disk: ' . $e->getMessage());
                        $path = $doc->storeAs('public/business_docs', $user->id . '_' . $key . '_' . time() . '.' . $ext);
                        $docUrl = asset(\Illuminate\Support\Facades\Storage::url($path));
                    }
                    $businessDocs[] = $docUrl;
                }
                $user->business_documents = $businessDocs;
                $user->verification_status = 'pending';
                $user->verification_badge = false;
                $user->registration_status = 'pending_review';

                ActivityLog::create([
                    'admin_id' => $user->id,
                    'action' => 'verification_submitted',
                    'description' => "Employer business documents submitted for verification review.",
                    'target_id' => $user->id,
                    'target_type' => User::class,
                ]);
            } else {
                // Employer skipped document upload (optional for employers)
                $user->verification_badge = false;
                if (
                    (!$user->registration_status || $user->registration_status === 'pending_email_verification') &&
                    ($user->verification_status === 'approved' || !empty($user->document_url))
                ) {
                    $user->registration_status = 'approved';
                } elseif ($user->verification_status === 'pending' && empty($user->document_url)) {
                    $user->registration_status = 'pending_id_upload';
                }
            }

            if (!$user->employerProfile) {
                $user->employerProfile()->create([
                    'description' => null,
                    'contact_info' => $user->phone ?: ($user->email ?: ''),
                    'reputation_score' => 0,
                ]);
            }

            $user->has_employer_profile = true;
            $user->role = 'employer';
            $user->reputation_score = $user->employerProfile?->reputation_score ?? 0;
            $user->save();

            return response()->json([
                'message' => 'Employer profile onboarded successfully',
                'user' => $user->fresh(['workerProfile.skills', 'workerProfile.experiences', 'workerProfile.references', 'employerProfile']),
            ]);

        } elseif ($targetRole === 'worker') {
            $validator = Validator::make($request->all(), [
                'skill_ids' => 'nullable|array',
                'custom_skills' => 'nullable|array',
                'skill_names' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json($validator->errors(), 422);
            }

            $profile = $user->workerProfile ?? $user->workerProfile()->create();
            
            $skillIds = [];
            if ($request->has('skill_ids') && is_array($request->skill_ids)) {
                foreach ($request->skill_ids as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $skillIds[] = (int) $id;
                    }
                }
            }

            $customNames = array_merge(
                is_array($request->custom_skills) ? $request->custom_skills : [],
                is_array($request->skill_names) ? $request->skill_names : []
            );

            foreach ($customNames as $cName) {
                $trimmed = trim((string) $cName);
                if ($trimmed !== '') {
                    $skill = \App\Models\Skill::firstOrCreate(
                        ['name' => $trimmed],
                        ['category' => 'Other']
                    );
                    $skillIds[] = $skill->id;
                }
            }

            $profile->skills()->sync(array_unique($skillIds));

            $user->has_worker_profile = true;
            $user->role = 'worker';
            $user->reputation_score = $profile->reputation_score ?? 0;
            $user->save();

            return response()->json([
                'message' => 'Worker profile onboarded successfully',
                'user' => $user->fresh(['workerProfile.skills', 'workerProfile.experiences', 'workerProfile.references', 'employerProfile'])
            ]);
        }

        return response()->json(['message' => 'Invalid target role.'], 400);
    }
    public function show(Request $request)
    {
        $user = $request->user()->load([
            'workerProfile.skills',
            'workerProfile.experiences',
            'workerProfile.references',
            'employerProfile',
            'reviewsReceived.reviewer:id,name,avatar_url'
        ]);

        if ($user->role === 'employer') {
            $user->employer_stats = $this->reputationService->getEmployerStats($user);
        }

        if ($user->has_worker_profile || $user->role === 'worker') {
            $user->completed_jobs_count = \App\Models\Application::where('worker_id', $user->id)
                ->where('status', 'completed')
                ->count();
            $user->recent_work_history = $this->getWorkerPlatformHistory($user->id, 5);
        }

        return response()->json($user);
    }

    public function employerStats(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'employer') {
            return response()->json(['message' => 'Only employers can access employer stats.'], 403);
        }

        return response()->json($this->reputationService->getEmployerStats($user));
    }

    public function notifications(Request $request)
    {
        $user = $request->user();

        $notifications = $user->notifications()->orderByDesc('created_at')->paginate(20);
        $notifications->getCollection()->transform(function ($notification) {
            return [
                'id' => $notification->id,
                'type' => class_basename($notification->type),
                'data' => $notification->data,
                'read_at' => $notification->read_at,
                'created_at' => $notification->created_at,
            ];
        });

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'notifications' => $notifications,
        ]);
    }

    public function update(Request $request)
    {
        try {
            $user = $request->user();

            $userUpdateRules = [
                'push_notifications' => 'nullable|boolean',
                'location_services' => 'nullable|boolean',
                'barangay' => 'nullable|string',
                'municipality' => 'nullable|string',
                'date_of_birth' => 'nullable|date|before_or_equal:-18 years|after:-91 years',
                'emergency_contact_name' => 'nullable|string|max:100|regex:/^[^0-9]*$/',
                'emergency_contact_phone' => 'nullable|string|max:20',
                'expo_push_token' => 'nullable|string|max:255',
                'bio' => 'nullable|string|max:250|no_profanity',
                'description' => 'nullable|string|max:250|no_profanity',
                'contact_info' => 'nullable|string',
                'availability_status' => 'nullable|in:available,unavailable',
                'business_documents' => 'nullable|array|max:3',
                'business_documents.*' => 'file|mimes:jpeg,png,jpg,pdf|max:5120',
            ];

            if ($user->verification_status !== 'approved') {
                $userUpdateRules['name'] = 'nullable|string|max:255';
            }

            $validator = Validator::make($request->all(), $userUpdateRules, [
                'date_of_birth.before_or_equal' => 'You must be at least 18 years old.',
                'date_of_birth.after' => 'Age must be 90 years old or younger.',
                'emergency_contact_name.max' => 'Emergency contact name must not exceed 100 characters.',
                'emergency_contact_name.regex' => 'Emergency contact name must not contain numbers.',
                'bio.max' => 'Bio must not exceed 250 characters.',
                'bio.no_profanity' => 'Your bio contains inappropriate language.',
                'description.max' => 'Description must not exceed 250 characters.',
                'description.no_profanity' => 'Your description contains inappropriate language.',
            ]);

            if ($validator->fails()) {
                return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
            }

            // Update Worker Profile bio / availability if worker or bio present
            if ($request->has('bio') || $user->role === 'worker') {
                $workerProfile = \App\Models\WorkerProfile::firstOrCreate(['user_id' => $user->id]);
                if ($request->has('bio')) {
                    $workerProfile->bio = $request->input('bio');
                }
                if ($request->has('availability_status')) {
                    $workerProfile->availability_status = $request->input('availability_status');
                }
                $workerProfile->save();
            }

            // Update Employer Profile description / contact_info if employer or description present
            if ($request->has('description') || $user->role === 'employer') {
                $employerProfile = \App\Models\EmployerProfile::firstOrCreate(['user_id' => $user->id]);
                if ($request->has('description')) {
                    $employerProfile->description = $request->input('description');
                }
                if ($request->has('contact_info')) {
                    $employerProfile->contact_info = $request->input('contact_info');
                }
                $employerProfile->save();
            }

            // Check for flagged words in bio or description (context review tier)
            $profileText = ($request->input('bio') ?? '') . ' ' . ($request->input('description') ?? '');
            if (trim($profileText)) {
                $profanityCheck = \App\Services\ProfanityService::check($profileText);
                if ($profanityCheck && $profanityCheck['action'] === 'flag') {
                    \App\Services\ProfanityService::createFlagReport($user, $profanityCheck['word'], substr($profileText, 0, 150));
                }
            }

            // Support retaining or updating existing business documents
            if ($request->has('existing_business_documents')) {
                $existing = $request->input('existing_business_documents');
                if (is_string($existing)) {
                    $existing = json_decode($existing, true) ?: [];
                }
                $user->business_documents = is_array($existing) ? array_values(array_filter($existing)) : [];
                $user->save();
            }

            if ($request->hasFile('business_documents')) {
                $businessDocs = is_array($user->business_documents) ? $user->business_documents : [];
                foreach ($request->file('business_documents') as $key => $doc) {
                    $ext = $doc->getClientOriginalExtension() ?: $doc->extension() ?: 'pdf';
                    $docPath = 'business_docs/' . $user->id . '_' . $key . '_' . time() . '.' . $ext;
                    try {
                        $docUrl = $this->supabaseStorageService->upload($doc, $docPath);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::error('Supabase business doc upload failed, falling back to local disk: ' . $e->getMessage());
                        $path = $doc->storeAs('public/business_docs', $user->id . '_' . $key . '_' . time() . '.' . $ext);
                        $docUrl = asset(\Illuminate\Support\Facades\Storage::url($path));
                    }
                    $businessDocs[] = $docUrl;
                }
                $user->business_documents = array_slice($businessDocs, 0, 3);
                $user->verification_status = 'pending';
                $user->verification_badge = false;
                $user->registration_status = 'pending_review';
                $user->save();
            }

            // Update User model fields
            $allowedUserKeys = [
                'name', 'push_notifications', 'location_services', 'barangay',
                'municipality', 'date_of_birth', 'emergency_contact_name',
                'emergency_contact_phone', 'expo_push_token'
            ];

            $userFields = [];
            foreach ($allowedUserKeys as $key) {
                if ($request->has($key)) {
                    $value = $request->input($key);
                    if ($key === 'date_of_birth' && (empty($value) || $value === 'undefined' || $value === 'null')) {
                        continue;
                    }
                    $userFields[$key] = $value;
                }
            }

            if (!empty($userFields)) {
                $user->update($userFields);
            }

            \App\Models\ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'profile_updated',
                'description' => "Profile details updated.",
                'target_id' => $user->id,
                'target_type' => User::class,
            ]);

            return response()->json([
                'message' => 'Profile updated successfully.',
                'user' => $user->fresh(['workerProfile.skills', 'workerProfile.experiences', 'workerProfile.references', 'employerProfile'])
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Profile update error: ' . $e->getMessage());
            return response()->json(['message' => 'Profile update failed: ' . $e->getMessage()], 500);
        }
    }

    public function uploadAvatar(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'avatar' => 'required|image|max:10240', // 10MB limit
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user();

        if ($request->hasFile('avatar')) {
            try {
                $avatarFile = $request->file('avatar');
                $ext = $avatarFile->getClientOriginalExtension() ?: $avatarFile->extension() ?: 'jpg';
                $avatarPath = 'avatars/' . $user->id . '_' . time() . '.' . $ext;

                try {
                    $avatarUrl = $this->supabaseStorageService->upload($avatarFile, $avatarPath);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Supabase upload failed, falling back to local disk: ' . $e->getMessage());
                    $path = $avatarFile->storeAs('public/avatars', $user->id . '_' . time() . '.' . $ext);
                    $avatarUrl = asset(\Illuminate\Support\Facades\Storage::url($path));
                }

                $user->update(['avatar_url' => $avatarUrl]);

                \App\Models\ActivityLog::create([
                    'admin_id' => $user->id,
                    'action' => 'profile_updated',
                    'description' => "Avatar picture updated.",
                    'target_id' => $user->id,
                    'target_type' => User::class,
                ]);

                return response()->json([
                    'message' => 'Avatar uploaded successfully.',
                    'avatar_url' => $user->fresh()->avatar_url ?: $avatarUrl,
                    'user' => $user->fresh()
                ], 200);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Upload avatar error: ' . $e->getMessage());
                return response()->json(['message' => 'Avatar upload error: ' . $e->getMessage()], 500);
            }
        }

        return response()->json(['message' => 'No file uploaded.'], 400);
    }

    public function addExperience(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can add experiences.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'job_title' => 'required|string|max:85',
            'employer_name' => 'required|string|max:85',
            'duration' => 'required|string|max:255',
            'start_date' => 'nullable|string|max:50',
            'end_date' => 'nullable|string|max:50',
            'is_current' => 'nullable|boolean',
            'description' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    $wordCount = count(preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY));
                    if ($wordCount > 250) {
                        $fail("The {$attribute} must not exceed 250 words.");
                    }
                }
            ]
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $profile = $user->workerProfile ?? $user->workerProfile()->create();

        $experience = $profile->experiences()->create($request->all());

        return response()->json(['message' => 'Experience added successfully.', 'experience' => $experience], 201);
    }

    public function updateExperience(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can update experiences.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'job_title' => 'required|string|max:85',
            'employer_name' => 'required|string|max:85',
            'duration' => 'required|string|max:255',
            'start_date' => 'nullable|string|max:50',
            'end_date' => 'nullable|string|max:50',
            'is_current' => 'nullable|boolean',
            'description' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    $wordCount = count(preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY));
                    if ($wordCount > 250) {
                        $fail("The {$attribute} must not exceed 250 words.");
                    }
                }
            ]
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $experience = WorkerExperience::query()->find($id);

        if (!$experience || $experience->workerProfile->user_id !== $user->id) {
            return response()->json(['message' => 'Experience not found.'], 404);
        }

        $experience->update($request->all());

        return response()->json(['message' => 'Experience updated successfully.', 'experience' => $experience]);
    }

    public function removeExperience(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can remove experiences.'], 403);
        }

        $experience = WorkerExperience::query()->find($id);

        if (!$experience || $experience->workerProfile->user_id !== $user->id) {
            return response()->json(['message' => 'Experience not found.'], 404);
        }

        $experience->delete();

        return response()->json(['message' => 'Experience removed successfully.']);
    }

    private function normalizePhoneNumber(?string $phone): string
    {
        if (empty($phone)) {
            return '';
        }
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (empty($digits)) {
            return '';
        }
        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            return '0' . substr($digits, 2);
        }
        if (str_starts_with($digits, '9') && strlen($digits) === 10) {
            return '0' . $digits;
        }
        return $digits;
    }

    public function addReference(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can add references.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|no_profanity',
            'phone' => 'required|string|max:20',
            'relationship' => 'required|string|max:255|no_profanity'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $profile = $user->workerProfile ?? $user->workerProfile()->create();

        $cleanPhone = $this->normalizePhoneNumber($request->phone);
        $userCleanPhone = $this->normalizePhoneNumber((string) $user->phone);

        if (!empty($userCleanPhone) && !empty($cleanPhone) && $cleanPhone === $userCleanPhone) {
            return response()->json(['phone' => ['Cannot be your own phone number.']], 422);
        }

        if (!empty($cleanPhone)) {
            $alreadyExists = $profile->references()->get()->contains(function ($ref) use ($cleanPhone) {
                $refPhone = $this->normalizePhoneNumber((string) $ref->phone);
                return !empty($refPhone) && $refPhone === $cleanPhone;
            });
            if ($alreadyExists) {
                return response()->json(['phone' => ['This phone number is already used for another reference.']], 422);
            }
        }

        $reference = $profile->references()->create([
            'name' => trim((string) $request->name),
            'phone' => trim((string) $request->phone),
            'relationship' => trim((string) $request->relationship),
        ]);

        return response()->json(['message' => 'Reference added successfully.', 'reference' => $reference], 201);
    }

    public function updateReference(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can update references.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|no_profanity',
            'phone' => 'required|string|max:20',
            'relationship' => 'required|string|max:255|no_profanity'
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $profile = $user->workerProfile ?? $user->workerProfile()->first() ?? $user->workerProfile()->create();

        $reference = $profile->references()->find($id);
        if (!$reference) {
            return response()->json(['message' => 'Reference not found.'], 404);
        }

        $cleanPhone = $this->normalizePhoneNumber($request->phone);
        $userCleanPhone = $this->normalizePhoneNumber((string) $user->phone);

        if (!empty($userCleanPhone) && !empty($cleanPhone) && $cleanPhone === $userCleanPhone) {
            return response()->json(['phone' => ['Cannot be your own phone number.']], 422);
        }

        if (!empty($cleanPhone)) {
            $duplicateExists = $profile->references()->where('id', '!=', $id)->get()->contains(function ($ref) use ($cleanPhone) {
                $refPhone = $this->normalizePhoneNumber((string) $ref->phone);
                return !empty($refPhone) && $refPhone === $cleanPhone;
            });
            if ($duplicateExists) {
                return response()->json(['phone' => ['This phone number is already used for another reference.']], 422);
            }
        }

        $reference->update([
            'name' => trim((string) $request->name),
            'phone' => trim((string) $request->phone),
            'relationship' => trim((string) $request->relationship),
        ]);

        return response()->json(['message' => 'Reference updated successfully.', 'reference' => $reference]);
    }

    public function removeReference(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can remove references.'], 403);
        }

        $reference = WorkerCharacterReference::query()->find($id);

        if (!$reference || $reference->workerProfile->user_id !== $user->id) {
            return response()->json(['message' => 'Reference not found.'], 404);
        }

        $reference->delete();

        return response()->json(['message' => 'Reference removed successfully.']);
    }

    public function syncSkills(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'worker') {
            return response()->json(['message' => 'Only workers can sync skills.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'skill_ids' => 'nullable|array',
            'skill_ids.*' => 'exists:skills,id',
            'custom_skills' => 'nullable|array',
            'custom_skills.*' => 'string|max:50',
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $profile = $user->workerProfile ?? $user->workerProfile()->create([
            'reputation_score' => 0,
        ]);

        $skillIds = $request->input('skill_ids', []);
        $profile->skills()->sync($skillIds);

        if ($request->has('custom_skills')) {
            $profile->update([
                'custom_skills' => array_values(array_filter($request->custom_skills))
            ]);
        }

        $user->has_worker_profile = true;
        $user->save();

        return response()->json([
            'message' => 'Skills updated successfully.',
            'skills' => $profile->skills,
            'custom_skills' => $profile->custom_skills,
            'user' => $user->fresh(['workerProfile.skills', 'workerProfile.experiences', 'workerProfile.references', 'employerProfile']),
        ]);
    }

    public function markAsRead(Request $request, string $id)
    {
        $user = $request->user();
        $notification = $user->notifications()->find($id);

        if (!$notification) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        $notification->markAsRead();
        $unreadCount = $user->unreadNotifications()->count();

        try {
            broadcast(new \App\Events\NotificationRead($user->id, $unreadCount));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on markAsRead: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Notification marked as read.',
            'unread_count' => $unreadCount,
        ]);
    }

    public function markAllAsRead(Request $request)
    {
        $user = $request->user();
        $user->unreadNotifications->markAsRead();

        try {
            broadcast(new \App\Events\NotificationRead($user->id, 0));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on markAllAsRead: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'All notifications marked as read.',
            'unread_count' => 0
        ]);
    }

    public function publicEmployerProfile(Request $request, int $id)
    {
        $employer = User::where('id', $id)
            ->where('role', 'employer')
            ->firstOrFail();

        $docs = [];
        if ($employer->business_documents) {
            $rawDocs = is_array($employer->business_documents)
                ? $employer->business_documents
                : json_decode($employer->business_documents, true);
            if (is_array($rawDocs)) {
                $docs = array_map(function ($doc) {
                    return $this->supabaseStorageService->getSignedUrl($doc, 3600);
                }, $rawDocs);
            }
        }

        $totalPublicJobsCount = \App\Models\JobPost::where('employer_id', $employer->id)
            ->whereNull('deleted_at')
            ->whereIn('status', ['open', 'completed'])
            ->count();

        return response()->json([
            'id' => $employer->id,
            'name' => $employer->name,
            'avatar_url' => $employer->avatar_url,
            'barangay' => $employer->barangay,
            'municipality' => $employer->municipality,
            'verification_badge' => (bool) $employer->verification_badge,
            'reputation_score' => $employer->reputation_score,
            'ratings_count' => $employer->ratings_count,
            'business_documents' => $docs,
            'total_public_jobs_count' => $totalPublicJobsCount,
            'recent_job_posts' => $this->getEmployerPublicJobs($employer->id, 5),
        ]);
    }

    public function publicWorkerProfile(Request $request, int $id)
    {
        $worker = User::where('id', $id)
            ->where('role', 'worker')
            ->with([
                'workerProfile.skills',
                'workerProfile.experiences',
            ])
            ->firstOrFail();

        $completedJobsCount = \App\Models\Application::where('worker_id', $worker->id)
            ->where('status', 'completed')
            ->count();

        return response()->json([
            'id' => $worker->id,
            'name' => $worker->name,
            'avatar_url' => $worker->avatar_url,
            'barangay' => $worker->barangay,
            'municipality' => $worker->municipality,
            'verification_badge' => (bool) $worker->verification_badge,
            'reputation_score' => $worker->reputation_score,
            'ratings_count' => $worker->ratings_count,
            'completed_jobs_count' => $completedJobsCount,
            'bio' => $worker->workerProfile?->bio,
            'skills' => $worker->workerProfile?->skills?->pluck('name') ?? [],
            'experiences' => $worker->workerProfile?->experiences ?? [],
            'recent_work_history' => $this->getWorkerPlatformHistory($worker->id, 5),
        ]);
    }

    /**
     * Returns non-PII verified platform work history from completed applications.
     * Uses withTrashed() on the job post so completed history cannot be erased.
     */
    private function getWorkerPlatformHistory(int $workerId, int $limit = 5): array
    {
        $apps = \App\Models\Application::query()
            ->where('worker_id', $workerId)
            ->where('status', 'completed')
            ->with([
                'job' => fn($q) => $q->withTrashed()->select('id', 'title', 'category', 'municipality'),
                'reviews' => fn($q) => $q->where('reviewee_id', $workerId)
                    ->where('reviewer_role', 'employer')
                    ->select('id', 'application_id', 'overall_rating'),
            ])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return $apps->map(function ($app) {
            $review = $app->reviews->first();
            return [
                'id' => $app->id,
                'job_title' => $app->job?->title ?? 'Completed Job',
                'category' => $app->job?->category,
                'municipality' => $app->job?->municipality,
                'completed_at' => $app->updated_at?->toISOString(),
                'rating_received' => $review ? round((float) $review->overall_rating, 2) : null,
            ];
        })->values()->all();
    }

    /**
     * Returns non-sensitive public job posts (open or completed only) for an employer.
     */
    private function getEmployerPublicJobs(int $employerId, int $limit = 5): array
    {
        $jobs = \App\Models\JobPost::query()
            ->where('employer_id', $employerId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['open', 'completed'])
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'title', 'category', 'status', 'municipality', 'created_at']);

        return $jobs->map(function ($job) {
            return [
                'id' => $job->id,
                'title' => $job->title,
                'category' => $job->category,
                'status' => $job->status,
                'municipality' => $job->municipality,
                'created_at' => $job->created_at?->toISOString(),
            ];
        })->values()->all();
    }
}
