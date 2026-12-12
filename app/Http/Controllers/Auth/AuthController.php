<?php

/**
 * ============================================================================
 * Authentication & Onboarding Controller (AuthController.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Manages the end-to-end user identity lifecycle for Workers and Employers in
 *     Bulan, Sorsogon—covering registration, SHA-256 Email OTP verification,
 *     government ID & selfie upload to Supabase Storage, Sanctum token issuance,
 *     dual-role switching (Worker <-> Employer), password recovery, and 3-tier
 *     account deletion pre-checks.
 *
 * (b) Key Business Rules Enforced:
 *     - Age Requirement: Users must be between 18 and 90 years old (`before_or_equal:-18 years|after:-91 years`)
 *       in compliance with Philippine labor standards for youth employment.
 *     - Blacklist & Suspension Gate: Blocks registration if the email or phone number
 *       belongs to a permanently banned or currently suspended account.
 *     - SHA-256 OTP Hashing & Resend Delivery: 6-digit OTPs are never stored in plaintext;
 *       they are hashed with `hash('sha256', $otp)`, expire in 10 minutes, and are verified
 *       using constant-time comparison (`hash_equals`) before delivery via Resend (`OtpMail`).
 *     - Multi-Step Registration State Machine:
 *       `pending_email_verification` -> `pending_id_upload` -> `pending_review` -> `approved` (or `rejected`).
 *     - Strict Upload Security: Rejects empty/corrupted files (<50 bytes), client-side read errors,
 *       and executable/script MIME types before uploading to Supabase Storage.
 *     - 3-Tier Account Deletion Pre-Check:
 *       * Tier 1 (Blocked): Cannot delete account while an active job/application is in progress.
 *       * Tier 2 (Warning): Warns user if a completed job still has an open 7-day rating window.
 *       * Tier 3 (Allowed): Freely allows soft-deletion and records identity in `BannedIdentity` (`self_deleted`).
 *
 * (c) Data Flow:
 *     Client Request -> Validator & Blacklist Check -> User / EmailOtp / Referral Eloquent Models
 *     -> External Services (Resend Mail, SupabaseStorageService, SemaphoreService) -> ActivityLog
 *     & WebSocket Broadcast (`UserVerificationUpdated`) -> Sanctum Bearer Token & JSON Response.
 * ============================================================================
 */

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\OtpMail;
use App\Models\EmailOtp;
use App\Models\Referral;
use App\Models\User;
use App\Models\ActivityLog;
use App\Models\Application;
use App\Models\JobPost;
use App\Services\SemaphoreService;
use App\Services\SupabaseStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    protected SemaphoreService $semaphoreService;
    protected \App\Services\SupabaseStorageService $supabaseStorageService;

    public function __construct(SemaphoreService $semaphoreService, \App\Services\SupabaseStorageService $supabaseStorageService)
    {
        $this->semaphoreService = $semaphoreService;
        $this->supabaseStorageService = $supabaseStorageService;
    }

    /**
     * Step 1 of Registration: Validate user demographics, enforce ban/suspension checks,
     * handle resumable/rejected accounts, encrypt referral contacts, and dispatch a
     * SHA-256 hashed 6-digit OTP via Resend email (`OtpMail`) with a 10-minute TTL.
     */
    public function register(Request $request)
    {
        if ($request->has('email')) {
            $request->merge(['email' => strtolower($request->email)]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed',
            'role' => 'required|in:worker,employer',
            'phone' => 'required|string|max:20',
            'barangay' => 'required|string|exists:barangays,name',
            'municipality' => 'required|string|exists:municipalities,name',
            'date_of_birth' => 'required|date|before_or_equal:-18 years|after:-91 years',
            'referrer_contact' => 'nullable|string|max:20',
            'referrer_name' => 'nullable|string|max:255'
        ], [
            'date_of_birth.required' => 'The date of birth is required.',
            'date_of_birth.before_or_equal' => 'You must be at least 18 years old to register.',
            'date_of_birth.after' => 'You must be 90 years old or younger to register.'
        ], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $existingUser = User::withTrashed()->where('email', $request->email)->first();
        if ($existingUser) {
            if ($existingUser->is_permanently_banned) {
                return response()->json(['message' => 'This account has been permanently banned from SIKAP.'], 403);
            }
            if ($existingUser->is_suspended && (!$existingUser->suspended_until || $existingUser->suspended_until > now())) {
                $reason = $existingUser->suspension_reason ? " Reason: {$existingUser->suspension_reason}" : '';
                return response()->json(['message' => "This account is currently suspended.{$reason}"], 403);
            }
        }

        $existingPhoneUser = User::withTrashed()->where('phone', $request->phone)->first();
        if ($existingPhoneUser) {
            if ($existingPhoneUser->is_permanently_banned) {
                return response()->json(['message' => 'This phone number is associated with a permanently banned account.'], 403);
            }
            if ($existingPhoneUser->is_suspended && (!$existingPhoneUser->suspended_until || $existingPhoneUser->suspended_until > now())) {
                $reason = $existingPhoneUser->suspension_reason ? " Reason: {$existingPhoneUser->suspension_reason}" : '';
                return response()->json(['message' => "This phone number is associated with a suspended account.{$reason}"], 403);
            }
        }

        if ($existingUser && $existingUser->trashed()) {
            $existingUser->restore();
            $existingUser->update([
                'registration_status' => 'pending_email_verification',
                'verification_status' => 'pending',
                'email_verified_at' => null,
                'document_url' => null,
                'document_back_url' => null,
                'selfie_url' => null,
                'business_documents' => null,
            ]);
        }
        if ($existingUser) {
            $status = $existingUser->getRegistrationStatus();

            if ($status === 'approved') {
                return response()->json(['message' => 'Email already in use, try logging in to you your account.'], 409);
            }

            if ($status === 'pending_email_verification') {
                $existingUser->update([
                    'name' => $request->name,
                    'password' => Hash::make($request->password),
                    'role' => $request->role,
                    'has_worker_profile' => $request->role === 'worker',
                    'has_employer_profile' => $request->role === 'employer',
                    'phone' => $request->phone,
                    'date_of_birth' => $request->date_of_birth,
                    'barangay' => $request->barangay,
                    'municipality' => $request->municipality,
                    'verification_status' => 'pending',
                    'registration_status' => 'pending_email_verification'
                ]);

                if ($request->referrer_contact) {
                    Referral::updateOrCreate(
                        ['new_user_id' => $existingUser->id],
                        [
                            'referrer_contact' => encrypt($request->referrer_contact),
                            'referrer_name' => $request->referrer_name
                        ]
                    );
                }

                EmailOtp::query()
                    ->where('email', $request->email)
                    ->where(function ($query) use ($existingUser) {
                        $query->where('user_id', $existingUser->id)
                            ->orWhereNull('user_id');
                    })->delete();
                $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                EmailOtp::query()->create([
                    'user_id' => $existingUser->id,
                    'email' => $request->email,
                    'otp_hash' => hash('sha256', $otp),
                    'expires_at' => now()->addMinutes(10)
                ]);

                Log::info("OTP code generated for " . $request->email . ": " . $otp);

                try {
                    Mail::to($request->email)->send(new OtpMail($otp));
                } catch (\Exception $e) {
                    Log::error('Email sending failed: ' . $e->getMessage(), []);
                }

                return response()->json(['message' => 'Registration resumed. Please check your email for OTP.'], 200);
            }

            if ($status === 'pending_id_upload') {
                return response()->json([
                    'message' => 'Email already exists. Please complete your ID upload to continue registration.',
                    'registration_status' => $status,
                    'next_step' => 'upload_id'
                ], 409);
            }

            if ($status === 'pending_review') {
                return response()->json([
                    'message' => 'Your registration is under review. You will be notified once it is approved.',
                    'registration_status' => $status
                ], 409);
            }

            if ($status === 'rejected') {
                // Reset the rejected user so they can re-register with the same email
                $existingUser->update([
                    'name' => $request->name,
                    'password' => Hash::make($request->password),
                    'role' => $request->role,
                    'has_worker_profile' => $request->role === 'worker',
                    'has_employer_profile' => $request->role === 'employer',
                    'phone' => $request->phone,
                    'date_of_birth' => $request->date_of_birth,
                    'barangay' => $request->barangay,
                    'municipality' => $request->municipality,
                    'registration_status' => 'pending_email_verification',
                    'verification_status' => 'pending',
                    'verification_badge' => false,
                    'email_verified_at' => null,
                    'document_url' => null,
                    'document_back_url' => null,
                    'selfie_url' => null,
                    'business_documents' => null,
                ]);

                if ($request->referrer_contact) {
                    Referral::updateOrCreate(
                        ['new_user_id' => $existingUser->id],
                        [
                            'referrer_contact' => encrypt($request->referrer_contact),
                            'referrer_name' => $request->referrer_name
                        ]
                    );
                }

                // Generate and send new OTP
                EmailOtp::query()
                    ->where('email', $request->email)
                    ->where(function ($query) use ($existingUser) {
                        $query->where('user_id', $existingUser->id)
                            ->orWhereNull('user_id');
                    })->delete();

                $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                EmailOtp::query()->create([
                    'user_id' => $existingUser->id,
                    'email' => $request->email,
                    'otp_hash' => hash('sha256', $otp),
                    'expires_at' => now()->addMinutes(10)
                ]);

                Log::info("OTP code generated for " . $request->email . ": " . $otp);

                try {
                    Mail::to($request->email)->send(new OtpMail($otp));
                } catch (\Exception $e) {
                    Log::error('Email sending failed: ' . $e->getMessage(), []);
                }

                return response()->json([
                    'message' => 'Your previous application was rejected. Registration has been reset. Please check your email for a new OTP.',
                ], 200);
            }

            return response()->json(['message' => 'Unable to process registration for this email.'], 409);
        }

        $user = User::query()->create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'has_worker_profile' => $request->role === 'worker',
            'has_employer_profile' => $request->role === 'employer',
            'phone' => $request->phone,
            'date_of_birth' => $request->date_of_birth,
            'barangay' => $request->barangay,
            'municipality' => $request->municipality,
            'verification_status' => 'pending',
            'registration_status' => 'pending_email_verification'
        ]);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'account_created',
            'description' => "Account created for {$user->name} (Role: {$user->role}).",
            'target_id' => $user->id,
            'target_type' => User::class,
        ]);

        if ($request->referrer_contact) {
            Referral::updateOrCreate(
                ['new_user_id' => $user->id],
                [
                    'referrer_contact' => encrypt($request->referrer_contact),
                    'referrer_name' => $request->referrer_name
                ]
            );
        }

        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        EmailOtp::query()->create([
            'user_id' => $user->id,
            'email' => $request->email,
            'otp_hash' => hash('sha256', $otp),
            'expires_at' => now()->addMinutes(10)
        ]);

        Log::info("OTP code generated for " . $request->email . ": " . $otp);

        try {
            Mail::to($request->email)->send(new OtpMail($otp));
        } catch (\Exception $e) {
            Log::error('Email sending failed: ' . $e->getMessage(), []);
        }

        return response()->json(['message' => 'Registration initiated. Please check your email for OTP.'], 201);
    }

    /**
     * Step 2 of Registration (`verifyOtp`):
     * Validates the 6-digit OTP against the stored `otp_hash` using constant-time SHA-256 comparison
     * (`hash_equals($otpRecord->otp_hash, hash('sha256', $request->otp))`), advances `registration_status`
     * to `pending_id_upload`, consumes the OTP record, and issues a Sanctum Bearer token.
     */
    public function verifyOtp(Request $request)
    {
        if ($request->has('email')) {
            $request->merge(['email' => strtolower($request->email)]);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'otp' => 'required|digits:6'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::query()->where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['message' => 'Registration not found. Please register first.'], 404);
        }

        $status = $user->getRegistrationStatus();
        if ($status === 'approved') {
            return response()->json(['message' => 'This account is already approved. Please log in.'], 409);
        }

        if ($status === 'pending_id_upload') {
            return response()->json([
                'message' => 'Email already verified. Please upload your government ID to complete registration.',
                'registration_status' => $status,
                'next_step' => 'upload_id'
            ], 409);
        }

        if ($status === 'pending_review') {
            return response()->json(['message' => 'Your application is under review. Please wait for approval.'], 409);
        }



        $otpRecord = EmailOtp::query()
            ->where('email', $request->email)
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhereNull('user_id');
            })
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        if (!$otpRecord || !hash_equals($otpRecord->otp_hash, hash('sha256', $request->otp))) {
            return response()->json(['message' => 'OTP expired or invalid. Request a new one.'], 422);
        }

        $registrationStatus = 'pending_id_upload';

        $user->update([
            'email_verified_at' => now(),
            'registration_status' => $registrationStatus,
            'verification_status' => 'pending'
        ]);

        EmailOtp::destroy($otpRecord->id);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Email verified successfully. Please upload your government ID to complete registration.',
            'user_id' => $user->id,
            'token' => $token,
            'registration_status' => $registrationStatus,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'has_worker_profile' => (bool) $user->has_worker_profile,
                'has_employer_profile' => (bool) $user->has_employer_profile,
                'registration_status' => $registrationStatus,
                'verification_status' => $user->verification_status,
                'verification_badge' => (bool) $user->verification_badge,
                'document_url' => $user->document_url,
            ]
        ]);
    }

    public function resendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::query()->where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['message' => 'Registration expired or not found. Please register again.'], 404);
        }

        $status = $user->getRegistrationStatus();
        if ($status !== 'pending_email_verification') {
            return response()->json([
                'message' => 'OTP can only be resent while email verification is pending.',
                'registration_status' => $status
            ], 409);
        }

        $latestOtp = EmailOtp::query()
            ->where('email', $request->email)
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhereNull('user_id');
            })
            ->latest()
            ->first();

        if ($latestOtp && $latestOtp->created_at > now()->subMinute()) {
            return response()->json(['message' => 'Please wait before requesting a new OTP.'], 429);
        }

        EmailOtp::query()
            ->where('email', $request->email)
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhereNull('user_id');
            })->delete();

        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        EmailOtp::query()->create([
            'user_id' => $user->id,
            'email' => $request->email,
            'otp_hash' => hash('sha256', $otp),
            'expires_at' => now()->addMinutes(10)
        ]);

        try {
            Mail::to($request->email)->send(new OtpMail($otp));
        } catch (\Exception $e) {
            Log::error('Email sending failed: ' . $e->getMessage(), []);
        }

        return response()->json(['message' => 'OTP resent.']);
    }

    public function updateEmail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_email' => 'required|email',
            'new_email' => 'required|email'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::query()->where('email', $request->current_email)->first();
        if (!$user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        if ($user->getRegistrationStatus() !== 'pending_email_verification') {
            return response()->json(['message' => 'Email can only be updated during the email verification step.'], 403);
        }

        if (strtolower($user->email) === strtolower($request->new_email)) {
            return response()->json(['message' => 'The new email address must be different from your current email.'], 422);
        }

        $existingUser = User::query()->where('email', $request->new_email)->first();
        if ($existingUser && $existingUser->id !== $user->id) {
            return response()->json(['message' => 'Email already in use, try logging in to you your account.'], 409);
        }

        $user->update([
            'email' => $request->new_email,
            'email_verified_at' => null,
            'verification_status' => 'pending',
            'registration_status' => 'pending_email_verification'
        ]);

        EmailOtp::query()
            ->where('user_id', $user->id)
            ->delete();

        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        EmailOtp::query()->create([
            'user_id' => $user->id,
            'email' => $request->new_email,
            'otp_hash' => hash('sha256', $otp),
            'expires_at' => now()->addMinutes(10)
        ]);

        try {
            Mail::to($request->email)->queue(new OtpMail($otp));
        } catch (\Exception $e) {
            Log::error('Email sending failed: ' . $e->getMessage(), []);
        }

        return response()->json(['message' => 'Email updated. A verification OTP has been sent to your new email address.']);
    }

    public function status(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::query()->where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['message' => 'User not found. Please register first.'], 404);
        }

        $status = $user->getRegistrationStatus();
        $payload = [
            'registration_status' => $status,
            'message' => '',
            'next_step' => null,
            'user_id' => $user->id,
            'email' => $user->email
        ];

        switch ($status) {
            case 'pending_email_verification':
                $payload['message'] = 'Please verify your email to continue registration.';
                $payload['next_step'] = 'verify_email';
                break;
            case 'pending_id_upload':
                $payload['message'] = 'Email verified. Please upload your government ID to complete registration.';
                $payload['next_step'] = 'upload_id';
                break;
            case 'pending_review':
                $payload['message'] = 'Your account is under review. Please wait for admin approval.';
                $payload['next_step'] = 'wait_for_review';
                break;
            case 'approved':
                $payload['message'] = 'Your account is approved.';
                $payload['next_step'] = 'complete';
                break;
            case 'rejected':
                $payload['message'] = 'Your registration was rejected. Please log in and re-upload your ID to continue.';
                $payload['next_step'] = 'upload_id';
                break;
            default:
                $payload['message'] = 'Registration status unknown.';
                $payload['next_step'] = 'contact_support';
                break;
        }

        return response()->json($payload);
    }

    public function login(Request $request)
    {
        if ($request->has('email')) {
            $request->merge(['email' => strtolower($request->email)]);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email',
            'password' => 'required|string'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::query()->where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        // We no longer block login based on registration_status. 
        // The frontend will receive the token and use RootNavigator to route the user
        // to the correct completion screen (OTPVerify, IDUpload, PendingVerify).
        // The backend endpoints are protected by EnsureRegistrationStatus middleware.

        if ($user->is_suspended) {
            return response()->json(['message' => 'Account suspended.'], 403);
        }

        if (
            $user->email_verified_at &&
            $user->registration_status === 'approved' &&
            $user->verification_status === 'pending' &&
            empty($user->document_url)
        ) {
            $user->update(['registration_status' => 'pending_id_upload']);
            $user->registration_status = 'pending_id_upload';
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'has_worker_profile' => (bool) $user->has_worker_profile,
                'has_employer_profile' => (bool) $user->has_employer_profile,
                'registration_status' => $user->registration_status ?? 'approved',
                'verification_status' => $user->verification_status,
                'verification_badge' => $user->verification_badge,
                'rejection_reason' => $user->rejection_reason,
                'document_url' => $user->document_url,
                'worker_profile' => $user->workerProfile ? $user->workerProfile->load('skills') : null,
                'employer_profile' => $user->employerProfile,
            ]
        ]);
    }

    public function uploadId(Request $request)
    {
        try {
            $user = $request->user();
            $status = $user->getRegistrationStatus();

            // For workers, registration_status must be pending_id_upload.
            // For employers, registration_status is approved upon email verification, but they can still submit
            // verification documents (ID / business documents) for admin verification review.
            if ($user->role === 'employer') {
                if ($user->verification_status === 'approved') {
                    return response()->json(['message' => 'Your account is already approved.'], 409);
                }
                if ($status !== 'pending_id_upload' && $user->verification_status === 'pending' && ($user->document_url || $user->business_documents)) {
                    return response()->json([
                        'message' => 'Your application is already under review.',
                        'registration_status' => $status
                    ], 403);
                }
            } else {
                if ($status !== 'pending_id_upload') {
                    if ($status === 'pending_email_verification') {
                        return response()->json([
                            'message' => 'Please verify your email before uploading your ID.',
                            'registration_status' => $status,
                            'next_step' => 'verify_email'
                        ], 403);
                    }

                    if ($status === 'pending_review') {
                        return response()->json([
                            'message' => 'Your application is already under review.',
                            'registration_status' => $status
                        ], 403);
                    }

                    if ($status === 'approved') {
                        return response()->json(['message' => 'Your account is already approved.'], 409);
                    }
                }
            }

            Log::info('Upload ID attempt', [
                'user_id' => $user->id,
                'user_role' => $user->role,
                'has_id_file' => $request->hasFile('id_file'),
                'has_selfie_file' => $request->hasFile('selfie_file'),
                'all_files' => array_keys($request->allFiles())
            ]);

            if ($request->hasFile('id_file')) {
                Log::info('ID file info', [
                    'original_name' => $request->file('id_file')->getClientOriginalName(),
                    'mime_type' => $request->file('id_file')->getMimeType(),
                    'size' => $request->file('id_file')->getSize(),
                    'extension' => $request->file('id_file')->getClientOriginalExtension()
                ]);
            }

            if ($request->hasFile('selfie_file')) {
                Log::info('Selfie file info', [
                    'original_name' => $request->file('selfie_file')->getClientOriginalName(),
                    'mime_type' => $request->file('selfie_file')->getMimeType(),
                    'size' => $request->file('selfie_file')->getSize(),
                    'extension' => $request->file('selfie_file')->getClientOriginalExtension()
                ]);
            }

            $imageDocRule = function ($attribute, $value, $fail) {
                if (!$value instanceof \Illuminate\Http\UploadedFile) {
                    return;
                }
                // 1. Check size: if empty or corrupted (< 50 bytes), fail clearly
                if ($value->getSize() < 50) {
                    $fail("The {$attribute} file is invalid or empty. Please select a valid file.");
                    return;
                }

                // Check for client-side storage read error string (e.g. "File not found")
                $firstBytes = @file_get_contents($value->getRealPath(), false, null, 0, 30);
                if ($firstBytes && str_contains(strtolower($firstBytes), 'file not found')) {
                    $fail("The {$attribute} could not be read from device storage. Please re-select the file.");
                    return;
                }

                // 2. Allowed extensions
                $allowedExts = ['jpeg', 'jpg', 'png', 'webp', 'heic', 'heif', 'jfif', 'pdf'];
                $ext = strtolower($value->getClientOriginalExtension() ?: ($value->guessExtension() ?: ''));
                if (!in_array($ext, $allowedExts)) {
                    $fail("The {$attribute} must be a valid image or PDF document (jpg, jpeg, png, webp, heic, pdf).");
                    return;
                }

                // 3. Reject only explicitly dangerous script/executable MIME types
                $rawMime = $value->getMimeType() ?: ($value->getClientMimeType() ?: '');
                $mime = strtolower(trim(explode(';', $rawMime)[0]));
                $dangerousMimes = [
                    'text/x-php', 'application/x-php', 'application/x-executable',
                    'application/x-msdownload', 'application/x-sh', 'text/x-python',
                    'application/javascript', 'text/javascript', 'text/html',
                ];
                if (!empty($mime) && in_array($mime, $dangerousMimes)) {
                    $fail("The {$attribute} must be a valid image or PDF document.");
                }
            };

            $imageOnlyRule = function ($attribute, $value, $fail) {
                if (!$value instanceof \Illuminate\Http\UploadedFile) {
                    return;
                }
                // 1. Check size
                if ($value->getSize() < 50) {
                    $fail("The {$attribute} photo is invalid or empty. Please select a valid photo.");
                    return;
                }

                // Check for client-side storage read error string (e.g. "File not found")
                $firstBytes = @file_get_contents($value->getRealPath(), false, null, 0, 30);
                if ($firstBytes && str_contains(strtolower($firstBytes), 'file not found')) {
                    $fail("The {$attribute} could not be read from device storage. Please re-select the photo.");
                    return;
                }

                // 2. Allowed extensions
                $allowedExts = ['jpeg', 'jpg', 'png', 'webp', 'heic', 'heif', 'jfif'];
                $ext = strtolower($value->getClientOriginalExtension() ?: ($value->guessExtension() ?: ''));
                if (!in_array($ext, $allowedExts)) {
                    $fail("The {$attribute} must be a photo (jpg, jpeg, png, webp, heic).");
                    return;
                }

                // 3. Reject non-photos / dangerous MIME types
                $rawMime = $value->getMimeType() ?: ($value->getClientMimeType() ?: '');
                $mime = strtolower(trim(explode(';', $rawMime)[0]));
                $dangerousMimes = [
                    'text/x-php', 'application/x-php', 'application/x-executable',
                    'application/x-msdownload', 'application/x-sh', 'text/x-python',
                    'application/javascript', 'text/javascript', 'text/html',
                    'application/pdf', 'application/x-pdf',
                ];
                if (!empty($mime) && in_array($mime, $dangerousMimes)) {
                    $fail("The {$attribute} must be a photo.");
                }
            };

            $rules = [
                'id_file' => ['required', 'file', 'max:10240', $imageDocRule],
                'id_back_file' => ['required', 'file', 'max:10240', $imageDocRule],
            ];

            if ($user->role === 'worker') {
                $rules['selfie_file'] = ['required', 'file', 'max:10240', $imageOnlyRule];
            } elseif ($user->role === 'employer') {
                $rules['business_documents'] = 'nullable|array|max:3';
                $rules['business_documents.*'] = ['file', 'max:10240', $imageDocRule];
            }

            $customAttributes = [
                'id_file' => 'ID (front)',
                'id_back_file' => 'ID (back)',
                'selfie_file' => 'selfie with ID',
            ];

            $validator = Validator::make($request->all(), $rules, [], $customAttributes);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            $safeExtension = function ($file, $fallback = 'jpg') {
                $ext = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?: $fallback));
                if (empty($ext) || $ext === 'bin') {
                    $ext = $fallback;
                }
                return $ext;
            };

            $idFile = $request->file('id_file');
            $idExt = $safeExtension($idFile, 'jpg');
            $idPath = 'ids/' . $user->id . '_id_' . time() . '.' . $idExt;
            $idUrl = $this->supabaseStorageService->upload($idFile, $idPath);

            $backFile = $request->file('id_back_file');
            $backExt = $safeExtension($backFile, 'jpg');
            $backPath = 'ids/' . $user->id . '_id_back_' . time() . '.' . $backExt;
            $backUrl = $this->supabaseStorageService->upload($backFile, $backPath);

            $updateData = [
                'document_url' => $idUrl,
                'document_back_url' => $backUrl,
                'verification_status' => 'pending',
                'registration_status' => 'pending_review',
                'verification_badge' => false,
                'rejection_reason' => null,
            ];

            if ($request->hasFile('selfie_file')) {
                $selfieFile = $request->file('selfie_file');
                $selfieExt = $safeExtension($selfieFile, 'jpg');
                $selfiePath = 'selfies/' . $user->id . '_selfie_' . time() . '.' . $selfieExt;
                $selfieUrl = $this->supabaseStorageService->upload($selfieFile, $selfiePath);
                $updateData['selfie_url'] = $selfieUrl;
            }

            if ($request->hasFile('business_documents')) {
                $businessDocs = [];
                foreach ($request->file('business_documents') as $key => $doc) {
                    $docExt = $safeExtension($doc, 'pdf');
                    $docPath = 'business_docs/' . $user->id . '_' . $key . '_' . time() . '.' . $docExt;
                    $docUrl = $this->supabaseStorageService->upload($doc, $docPath);
                    $businessDocs[] = $docUrl;
                }
                $updateData['business_documents'] = $businessDocs;
            }

            $user->update($updateData);

            try {
                broadcast(new \App\Events\UserVerificationUpdated($user->id, [
                    'registration_status' => 'pending_review',
                    'verification_status' => 'pending',
                    'verification_badge' => false,
                    'rejection_reason' => null,
                ]));
            } catch (\Throwable $e) {
                Log::warning('UserVerificationUpdated broadcast failed on uploadId: ' . $e->getMessage());
            }

            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'verification_submitted',
                'description' => "Verification documents submitted for review.",
                'target_id' => $user->id,
                'target_type' => User::class,
            ]);

            \App\Services\AnalyticsService::clearCache();

            return response()->json([
                'message' => 'ID and selfie uploaded. Account is pending admin approval.',
                'registration_status' => 'pending_review',
                'user' => $user->fresh(),
            ]);

        } catch (\Exception $e) {
            Log::error('Upload ID Error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'error' => 'Upload failed',
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ], 500);
        }
    }

    public function logout(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $token = $user->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    public function switchRole(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        
        $newRole = $user->role === 'worker' ? 'employer' : 'worker';
        $needsOnboarding = false;

        if ($newRole === 'worker') {
            $hasWorkerProfile = $user->has_worker_profile && $user->workerProfile && $user->workerProfile->skills()->count() > 0;
            if (!$hasWorkerProfile) {
                $needsOnboarding = true;
            }
        } elseif ($newRole === 'employer') {
            if (!$user->has_employer_profile && !$user->employerProfile) {
                $needsOnboarding = true;
            }
        }

        $reputationScore = 0;
        if ($newRole === 'employer') {
            $reputationScore = $user->employerProfile?->reputation_score ?? 0;
        } elseif ($newRole === 'worker') {
            $reputationScore = $user->workerProfile?->reputation_score ?? 0;
        }

        // Switch role and sync role-specific reputation score
        $user->update([
            'role' => $newRole,
            'reputation_score' => $reputationScore,
        ]);

        return response()->json([
            'new_role' => $newRole,
            'needs_onboarding' => $needsOnboarding,
            'user' => $user->fresh([
                'workerProfile.skills',
                'workerProfile.experiences',
                'workerProfile.references',
                'employerProfile',
                'reviewsReceived.reviewer:id,name,avatar_url',
            ]),
        ]);
    }

    public function forgotPassword(Request $request)
    {
        if ($request->has('email')) {
            $request->merge(['email' => strtolower($request->email)]);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email'
        ], [
            'email.exists' => 'If an account exists with this email, an OTP has been sent.'
        ], []);

        if ($validator->fails()) {
            // Return success anyway to prevent email enumeration, or return 404 for UX. 
            // Let's return 404 for better UX in mobile app.
            return response()->json(['message' => 'User not found with this email.'], 404);
        }

        $user = User::query()->where('email', $request->email)->first();
        
        if ($user->getRegistrationStatus() !== 'approved' && $user->getRegistrationStatus() !== 'pending_id_upload' && $user->getRegistrationStatus() !== 'pending_review') {
             return response()->json(['message' => 'Account is not fully registered yet.'], 403);
        }

        \App\Models\PasswordResetOtp::query()->where('email', $request->email)->delete();

        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        \App\Models\PasswordResetOtp::query()->create([
            'email' => $request->email,
            'otp_hash' => hash('sha256', $otp),
            'expires_at' => now()->addMinutes(10)
        ]);

        try {
            Mail::to($request->email)->queue(new \App\Mail\PasswordResetMail($otp));
        } catch (\Exception $e) {
            Log::error('Password reset email sending failed: ' . $e->getMessage(), []);
        }

        return response()->json(['message' => "The email has been sent to {$request->email}"]);
    }

    public function verifyResetOtp(Request $request)
    {
        if ($request->has('email')) {
            $request->merge(['email' => strtolower($request->email)]);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'otp' => 'required|digits:6'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $otpRecord = \App\Models\PasswordResetOtp::query()
            ->where('email', $request->email)
            ->where('expires_at', '>', now())
            ->first();

        if (!$otpRecord || !hash_equals($otpRecord->otp_hash, hash('sha256', $request->otp))) {
            return response()->json(['message' => 'OTP expired or invalid.'], 422);
        }

        $resetToken = Str::random(64);
        
        $otpRecord->update([
            'reset_token' => hash('sha256', $resetToken)
        ]);

        return response()->json([
            'message' => 'OTP verified successfully.',
            'reset_token' => $resetToken
        ]);
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'reset_token' => 'required|string',
            'password' => 'required|min:8|confirmed'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $hashedToken = hash('sha256', $request->reset_token);

        $otpRecord = \App\Models\PasswordResetOtp::query()
            ->where('reset_token', $hashedToken)
            ->where('expires_at', '>', now())
            ->first();

        if (!$otpRecord) {
            return response()->json(['message' => 'Reset token is invalid or has expired.'], 422);
        }

        $user = User::query()->where('email', $otpRecord->email)->first();
        
        if (!$user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $user->update([
            'password' => Hash::make($request->password)
        ]);

        $otpRecord->delete();

        return response()->json(['message' => 'Password reset successfully. You can now log in.']);
    }

    public function deleteAccountPrecheck(Request $request)
    {
        $user = $request->user();

        // 1. Check for active/in-progress work (Tier 1 - Blocked)
        $hasActiveWorkerApp = Application::where('worker_id', $user->id)
            ->whereIn('status', ['accepted', 'employer_confirmed', 'pending_negotiation'])
            ->exists();

        $hasActiveEmployerJob = JobPost::where('employer_id', $user->id)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->whereNull('deleted_at')
            ->whereHas('applications', function ($q) {
                $q->whereIn('status', ['accepted', 'employer_confirmed', 'pending_negotiation']);
            })
            ->exists();

        if ($hasActiveWorkerApp || $hasActiveEmployerJob) {
            return response()->json([
                'can_delete' => false,
                'tier' => 'blocked',
                'reason' => 'active_job',
                'message' => 'You have an active job in progress. Please complete or cancel it before deleting your account.'
            ]);
        }

        // 2. Check for completed jobs with open rating window (Tier 2 - Warning)
        $hasOpenRatingWindowWorker = Application::where('worker_id', $user->id)
            ->where('status', 'completed')
            ->whereHas('job', function ($q) {
                $q->where('rating_window_expires_at', '>', now());
            })
            ->whereDoesntHave('reviews', function ($q) use ($user) {
                $q->where('reviewer_id', $user->id);
            })
            ->exists();

        $hasOpenRatingWindowEmployer = JobPost::where('employer_id', $user->id)
            ->where('status', 'completed')
            ->where('rating_window_expires_at', '>', now())
            ->whereHas('applications', function ($q) use ($user) {
                $q->where('status', 'completed')
                  ->whereDoesntHave('reviews', function ($rq) use ($user) {
                      $rq->where('reviewer_id', $user->id);
                  });
            })
            ->exists();

        if ($hasOpenRatingWindowWorker || $hasOpenRatingWindowEmployer) {
            return response()->json([
                'can_delete' => true,
                'tier' => 'warning',
                'has_warning' => true,
                'warning_message' => 'You have a completed job with an open rating window. The other party can still rate you based on completed work, and any unsent rating from you will be lost.'
            ]);
        }

        // 3. Freely allowed (Tier 3)
        return response()->json([
            'can_delete' => true,
            'tier' => 'allowed',
            'has_warning' => false
        ]);
    }

    public function deleteAccount(Request $request)
    {
        $user = $request->user();

        // Run precheck
        $hasActiveWorkerApp = Application::where('worker_id', $user->id)
            ->whereIn('status', ['accepted', 'employer_confirmed', 'pending_negotiation'])
            ->exists();

        $hasActiveEmployerJob = JobPost::where('employer_id', $user->id)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->whereNull('deleted_at')
            ->whereHas('applications', function ($q) {
                $q->whereIn('status', ['accepted', 'employer_confirmed', 'pending_negotiation']);
            })
            ->exists();

        if ($hasActiveWorkerApp || $hasActiveEmployerJob) {
            return response()->json([
                'message' => 'You have an active job in progress. Please complete or cancel it before deleting your account.'
            ], 422);
        }

        $reason = $request->input('reason', 'User self-deleted account');

        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $reason) {
            // Withdraw any pending worker applications
            Application::where('worker_id', $user->id)
                ->where('status', 'pending')
                ->update(['status' => 'withdrawn']);

            // Record self_deleted in BannedIdentity
            \App\Models\BannedIdentity::create([
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => strtolower($user->email),
                'phone' => $user->phone,
                'role' => $user->role,
                'type' => 'self_deleted',
                'reason' => $reason,
                'is_active' => true,
            ]);

            // Soft-delete user (triggers JobPost auto-archiving via User::deleted event)
            $user->delete();

            // Revoke all tokens
            $user->tokens()->delete();
        });

        return response()->json(['message' => 'Your account has been deleted.']);
    }
}
