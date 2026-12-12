<?php

/**
 * ============================================================================
 * Admin KYC Identity & Business Verification Controller (AdminVerificationController.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Enables Administrators to review pending Worker government IDs + selfies and
 *     Employer business permits/IDs, cross-reference applicants against the banned/
 *     suspended identity registry (`BannedIdentity`), and approve, reject, or request
 *     document corrections.
 *
 * (b) Key Business Rules Enforced:
 *     - Ephemeral Signed Document URLs: Stored Supabase paths (`document_url`,
 *       `document_back_url`, `selfie_url`, `business_documents`) are private and are
 *       transformed on-the-fly into temporary signed URLs via `SupabaseStorageService::getSignedUrl()`.
 *     - Automated Blacklist Cross-Matching (`attachBlacklistMatches`): Every verification
 *       record is automatically compared against `BannedIdentity::findMatches()` by
 *       email, phone, and substring name matching so admins can spot ban-evasion attempts.
 *     - 3-Outcome Verification State Machine (`verify`):
 *       * `approved`: Sets `verification_status = 'approved'`, `registration_status = 'approved'`,
 *         grants `verification_badge = true`, and unlocks full platform access.
 *       * `rejected`: Sets statuses to `rejected`, records `rejection_reason`, and purges
 *         stored document URLs so the user must re-upload fresh documents.
 *       * `correction_needed`: Reverts `registration_status` to `pending_id_upload` and
 *         `verification_status` to `pending`, prompting the user to re-upload clearer files.
 *     - Multi-Channel Notification & Real-Time UI Unlock: Dispatches SMS (`SemaphoreService`),
 *       mobile push (`ExpoPushService`), and WebSocket broadcast (`UserVerificationUpdated`)
 *       so a user waiting on the mobile "Pending Review" screen is routed into the app immediately.
 *
 * (c) Data Flow:
 *     Admin Request -> Role Guard (`role === 'admin'`) -> `User` Query + `SupabaseStorageService`
 *     Signed URLs + `BannedIdentity` Match Enrichment -> On `verify()`: `User::update()`
 *     + `ActivityLog` + `SemaphoreService` SMS + `ExpoPushService` + `UserVerificationUpdated`
 *     Broadcast + `AnalyticsService::clearCache()` -> JSON Response.
 * ============================================================================
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\ActivityLog;
use App\Services\SemaphoreService;
use App\Services\SupabaseStorageService;
use App\Services\ExpoPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminVerificationController extends Controller
{
    protected SemaphoreService $semaphoreService;
    protected SupabaseStorageService $storageService;
    protected ExpoPushService $expoPushService;

    public function __construct(
        SemaphoreService $semaphoreService,
        SupabaseStorageService $storageService,
        ExpoPushService $expoPushService
    ) {
        $this->semaphoreService = $semaphoreService;
        $this->storageService = $storageService;
        $this->expoPushService = $expoPushService;
    }

    /**
     * Lists user verification submissions filtered by status (`pending` default,
     * `approved`, `rejected`, or `all`), generating temporary signed URLs for private
     * ID/selfie/business files and attaching any `BannedIdentity` matches.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $status = $request->get('status');
        $perPage = (int) $request->get('per_page', 100);

        $query = User::query()->where('role', '!=', 'admin');

        if ($status === 'approved') {
            $query->where(function ($q) {
                $q->where('verification_status', 'approved')
                  ->orWhere('registration_status', 'approved')
                  ->orWhere('verification_badge', true);
            });
        } elseif ($status === 'rejected') {
            $query->where(function ($q) {
                $q->where('verification_status', 'rejected')
                  ->orWhere('registration_status', 'rejected');
            });
        } elseif ($status === 'all') {
            // All records across all statuses for complete audit / reports
        } else {
            // Default: Show only pending verifications (strictly exclude approved and rejected)
            $query->where(function ($q) {
                $q->where('verification_status', 'pending')
                  ->orWhereNull('verification_status')
                  ->orWhereIn('registration_status', ['pending_review', 'pending_id_upload', 'pending_email_verification', 'pending'])
                  ->orWhereNull('registration_status');
            })
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'approved')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('verification_status', '!=', 'rejected')
                  ->orWhereNull('verification_status');
            })
            ->where(function ($q) {
                $q->where('registration_status', '!=', 'approved')
                  ->orWhereNull('registration_status');
            })
            ->where(function ($q) {
                $q->where('registration_status', '!=', 'rejected')
                  ->orWhereNull('registration_status');
            })
            ->where(function ($q) {
                $q->where('verification_badge', false)
                  ->orWhereNull('verification_badge');
            });
        }

        $activeBans = \App\Models\BannedIdentity::with(['admin:id,name,email'])
            ->active()
            ->latest()
            ->get();

        $prepareVerificationUser = function ($u) use ($activeBans) {
            // Avoid N+1 queries from completed_jobs_count, ratings_count, and reputation_score
            // which are not used by the Admin Verifications queue.
            $u->setAppends(['member_since']);
            $u->makeHidden(['reputation_score']);
            return $this->attachBlacklistMatches($u, $activeBans);
        };

        if ($request->boolean('all')) {
            $users = $query->latest()->get();
            $serialized = [];
            foreach ($users as $u) {
                $prepared = $prepareVerificationUser($u);
                $isApprovedOrRejected = $prepared->verification_status === 'approved'
                    || $prepared->registration_status === 'approved'
                    || (bool) $prepared->verification_badge
                    || $prepared->verification_status === 'rejected'
                    || $prepared->registration_status === 'rejected';
                // Only sign private KYC storage URLs for active pending review items;
                // skip synchronous Supabase HTTP signing for historical approved/rejected rows.
                User::$deferDocumentSigning = $isApprovedOrRejected;
                try {
                    $serialized[] = $prepared->toArray();
                } finally {
                    User::$deferDocumentSigning = false;
                }
            }
            return response()->json(['data' => $serialized]);
        }

        $users = $query->latest()->paginate($perPage);
        $users->getCollection()->transform($prepareVerificationUser);

        return response()->json($users);
    }

    /**
     * Cross-references a user's email, phone number, and name against `BannedIdentity`
     * records so administrators reviewing KYC documents are alerted to potential ban evasion.
     */
    protected function attachBlacklistMatches($u, $activeBans = null)
    {
        if ($activeBans === null) {
            $matches = \App\Models\BannedIdentity::findMatches($u->email, $u->phone, $u->name);
        } else {
            $uEmail = !empty($u->email) ? strtolower($u->email) : null;
            $uPhone = !empty($u->phone) ? $u->phone : null;
            $uName = !empty($u->name) && strlen(trim($u->name)) > 2 ? strtolower(trim($u->name)) : null;

            $matches = $activeBans->filter(function ($m) use ($uEmail, $uPhone, $uName) {
                if ($uEmail && !empty($m->email) && strtolower($m->email) === $uEmail) {
                    return true;
                }
                if ($uPhone && !empty($m->phone) && $m->phone === $uPhone) {
                    return true;
                }
                if ($uName && !empty($m->name)) {
                    $mName = strtolower(trim($m->name));
                    if ($mName !== '' && (str_contains($uName, $mName) || str_contains($mName, $uName))) {
                        return true;
                    }
                }
                return false;
            });
        }
        
        $filteredMatches = $matches->filter(function ($m) use ($u) {
            return $m->user_id !== $u->id || $m->is_active;
        });

        $u->blacklist_matches = $filteredMatches->map(function ($m) use ($u) {
            $matchedFields = [];
            if (!empty($u->email) && strtolower($m->email) === strtolower($u->email)) {
                $matchedFields[] = 'email';
            }
            if (!empty($u->phone) && $m->phone === $u->phone) {
                $matchedFields[] = 'phone';
            }
            if (!empty($u->name) && !empty($m->name) && (
                str_contains(strtolower($u->name), strtolower($m->name)) || 
                str_contains(strtolower($m->name), strtolower($u->name))
            )) {
                $matchedFields[] = 'name';
            }

            return [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'phone' => $m->phone,
                'type' => $m->type,
                'reason' => $m->reason ?: 'No reason specified',
                'admin_name' => $m->admin?->name ?? 'System Administrator',
                'suspended_until' => $m->suspended_until?->toIso8601String(),
                'created_at' => $m->created_at?->toIso8601String(),
                'created_at_formatted' => $m->created_at ? $m->created_at->format('M d, Y') : null,
                'matched_fields' => $matchedFields,
            ];
        })->values()->all();

        return $u;
    }

    /**
     * Processes an admin's KYC decision (`approved`, `rejected`, or `correction_needed`),
     * logs the audit action, sends SMS + Expo Push notifications, and broadcasts
     * `UserVerificationUpdated` over WebSockets to immediately update the user's app state.
     */
    public function verify(Request $request, int $id)
    {
        $user = $request->user();

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:approved,rejected,correction_needed',
            'rejection_reason' => 'nullable|string|max:255'
        ], [], []);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $targetUser = User::findOrFail($id);

        if ($request->status === 'approved') {
            $hasDocs = !empty($targetUser->document_url)
                || !empty($targetUser->document_back_url)
                || !empty($targetUser->selfie_url)
                || (!empty($targetUser->business_documents) && (is_array($targetUser->business_documents) ? count($targetUser->business_documents) > 0 : true));

            if (!$hasDocs) {
                return response()->json([
                    'message' => 'Cannot approve verification: User has not uploaded identification documents.'
                ], 422);
            }
        }

        $registrationStatus = $request->status === 'approved'
            ? 'approved'
            : ($request->status === 'rejected' ? 'rejected' : 'pending_id_upload');

        $verificationStatus = $request->status === 'approved' ? 'approved' : ($request->status === 'rejected' ? 'rejected' : 'pending');

        $targetUser->update([
            'verification_status' => $verificationStatus,
            'registration_status' => $registrationStatus,
            'verification_badge' => $request->status === 'approved',
            'rejection_reason' => $request->status === 'rejected' ? $request->rejection_reason : null,
            ...($request->status === 'rejected' ? [
                'document_url' => null,
                'document_back_url' => null,
                'selfie_url' => null,
                'business_documents' => null,
            ] : []),
        ]);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => $request->status === 'approved' ? 'approve_user' : ($request->status === 'rejected' ? 'reject_user' : 'correction_user'),
            'description' => "Admin {$user->name} " . ($request->status === 'approved' ? 'approved' : ($request->status === 'rejected' ? 'rejected' : 'requested correction for')) . " user {$targetUser->name} (ID: {$targetUser->id})." . ($request->rejection_reason ? " Reason: {$request->rejection_reason}" : ""),
            'target_id' => $targetUser->id,
            'target_type' => User::class,
        ]);

        $hasBusinessDocs = !empty($targetUser->business_documents) && (is_array($targetUser->business_documents) ? count($targetUser->business_documents) > 0 : true);
        $docType = ($targetUser->role === 'employer' && $hasBusinessDocs) ? 'business document' : 'valid ID';
        if ($request->status === 'approved') {
            $title = "Verification Approved";
            $message = "SIKAP: Your {$docType} and account have been approved! You can now use the platform.";
        } elseif ($request->status === 'rejected') {
            $title = "Verification Rejected";
            $message = "SIKAP: Your {$docType} submission was rejected." . ($request->rejection_reason ? " Reason: {$request->rejection_reason}" : " Please check the app and re-upload.");
        } else {
            $title = "Verification Correction Needed";
            $message = "SIKAP: Your {$docType} needs correction. Please re-upload in the app.";
        }

        $this->semaphoreService->send((string)$targetUser->phone, (string)$message, null);
        $this->expoPushService->sendToUser($targetUser, $title, $message, [
            'type' => 'verification_update',
            'status' => $request->status,
        ]);

        try {
            broadcast(new \App\Events\UserVerificationUpdated($targetUser->id, [
                'registration_status' => $registrationStatus,
                'verification_status' => $verificationStatus,
                'verification_badge' => (bool) ($request->status === 'approved'),
                'rejection_reason' => $request->status === 'rejected' ? $request->rejection_reason : null,
            ]));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('UserVerificationUpdated broadcast failed: ' . $e->getMessage());
        }

        \App\Services\AnalyticsService::clearCache();

        return response()->json(['message' => 'User verification status updated.']);
    }
}
