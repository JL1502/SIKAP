<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\PwnedPasswordService;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AdminAuthController extends Controller
{
    protected TwoFactorService $twoFactorService;
    protected PwnedPasswordService $pwnedPasswordService;

    public function __construct(TwoFactorService $twoFactorService, PwnedPasswordService $pwnedPasswordService)
    {
        $this->twoFactorService = $twoFactorService;
        $this->pwnedPasswordService = $pwnedPasswordService;
    }

    /**
     * Admin Login with optional 2FA Challenge & Single Session Enforcement.
     */
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = User::where('email', strtolower($request->email))->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid administrative credentials.'], 401);
        }

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied. Administrator privileges required.'], 403);
        }

        if ($user->is_suspended) {
            return response()->json(['message' => 'Your administrative account is suspended.'], 403);
        }

        // Check if 2FA is active and confirmed
        if ($user->two_factor_secret && $user->two_factor_confirmed_at) {
            // Issue a short-lived temporary challenge token (5 min)
            $challengeToken = Str::random(64);
            \Illuminate\Support\Facades\Cache::put('admin_mfa_challenge_' . $challengeToken, [
                'user_id' => $user->id,
                'email' => $user->email,
                'created_at' => now()->timestamp,
            ], now()->addMinutes(5));

            return response()->json([
                'mfa_required' => true,
                'mfa_token' => $challengeToken,
                'email' => $user->email,
                'message' => 'Two-factor authentication required. Please enter your 6-digit authenticator code.',
            ]);
        }

        // If 2FA not enabled, issue token directly
        return $this->issueAdminSession($user, $request);
    }

    /**
     * Verify 2FA Code (TOTP or Recovery Code) and complete login.
     */
    public function mfaVerify(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'mfa_token' => 'required|string',
            'code' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $challenge = \Illuminate\Support\Facades\Cache::get('admin_mfa_challenge_' . $request->mfa_token);
        if (!$challenge) {
            return response()->json(['message' => 'MFA challenge expired or invalid. Please log in again.'], 401);
        }

        $user = User::find($challenge['user_id']);
        if (!$user || $user->role !== 'admin') {
            return response()->json(['message' => 'Admin user not found.'], 404);
        }

        $code = trim($request->code);
        $secret = decrypt($user->two_factor_secret);
        $verified = false;

        // 1. Try TOTP code verification
        if ($this->twoFactorService->verifyCode($secret, $code)) {
            $verified = true;
        }

        // 2. Try Recovery Codes verification if TOTP failed
        if (!$verified && $user->two_factor_recovery_codes) {
            $recoveryCodes = json_decode(decrypt($user->two_factor_recovery_codes), true) ?: [];
            $upperCode = strtoupper($code);

            foreach ($recoveryCodes as $idx => $recCode) {
                if (hash_equals($recCode, $upperCode)) {
                    $verified = true;
                    // Invalidate used recovery code
                    unset($recoveryCodes[$idx]);
                    $user->update([
                        'two_factor_recovery_codes' => encrypt(json_encode(array_values($recoveryCodes))),
                    ]);
                    break;
                }
            }
        }

        if (!$verified) {
            return response()->json(['message' => 'Invalid authenticator or recovery code.'], 422);
        }

        // Clear challenge
        \Illuminate\Support\Facades\Cache::forget('admin_mfa_challenge_' . $request->mfa_token);

        return $this->issueAdminSession($user, $request);
    }

    /**
     * Generate 2FA Secret & QR Code URI for setup.
     */
    public function mfaSetup(Request $request)
    {
        $user = $request->user();
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $secret = $this->twoFactorService->generateSecret();
        $recoveryCodes = $this->twoFactorService->generateRecoveryCodes();
        $qrCodeUri = $this->twoFactorService->getQrCodeUri('SIKAP Admin', $user->email, $secret);

        // Store unconfirmed secret encrypted
        $user->update([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode($recoveryCodes)),
            'two_factor_confirmed_at' => null, // Not confirmed yet
        ]);

        return response()->json([
            'secret' => $secret,
            'qr_code_uri' => $qrCodeUri,
            'recovery_codes' => $recoveryCodes,
            'message' => 'Scan the QR code or enter the secret key into Google Authenticator / Authy.',
        ]);
    }

    /**
     * Confirm 2FA setup by validating the first TOTP code.
     */
    public function mfaConfirm(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|digits:6',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = $request->user();
        if (!$user->two_factor_secret) {
            return response()->json(['message' => 'Two-factor setup has not been initiated.'], 400);
        }

        $secret = decrypt($user->two_factor_secret);
        if (!$this->twoFactorService->verifyCode($secret, $request->code)) {
            return response()->json(['message' => 'Invalid verification code. Please check the time on your authenticator app.'], 422);
        }

        $user->update([
            'two_factor_confirmed_at' => now(),
        ]);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'mfa_enabled',
            'description' => "Admin {$user->name} enabled Two-Factor Authentication (TOTP).",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'target_id' => $user->id,
            'target_type' => User::class,
        ]);

        return response()->json([
            'message' => 'Two-factor authentication successfully confirmed and activated.',
            'two_factor_enabled' => true,
        ]);
    }

    /**
     * Disable 2FA with password confirmation.
     */
    public function mfaDisable(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = $request->user();
        if (!Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid password confirmation.'], 401);
        }

        $user->update([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);

        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'mfa_disabled',
            'description' => "Admin {$user->name} disabled Two-Factor Authentication.",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'target_id' => $user->id,
            'target_type' => User::class,
        ]);

        return response()->json([
            'message' => 'Two-factor authentication has been disabled.',
            'two_factor_enabled' => false,
        ]);
    }

    /**
     * Re-Authentication for Sensitive Actions (generates 5-minute elevated reauth token).
     */
    public function reauth(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'password' => 'required_without:code|string',
            'code' => 'required_without:password|string',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $user = $request->user();
        $authenticated = false;

        if ($request->password && Hash::check($request->password, $user->password)) {
            $authenticated = true;
        } elseif ($request->code && $user->two_factor_secret) {
            $secret = decrypt($user->two_factor_secret);
            if ($this->twoFactorService->verifyCode($secret, $request->code)) {
                $authenticated = true;
            }
        }

        if (!$authenticated) {
            return response()->json(['message' => 'Re-authentication failed. Incorrect credentials.'], 401);
        }

        $reauthToken = Str::random(64);
        \Illuminate\Support\Facades\Cache::put('admin_reauth_' . $reauthToken, [
            'user_id' => $user->id,
            'created_at' => now()->timestamp,
        ], now()->addMinutes(5));

        return response()->json([
            'reauth_token' => $reauthToken,
            'expires_in' => 300,
            'message' => 'Re-authentication successful. Elevated privileges granted for 5 minutes.',
        ]);
    }

    /**
     * Get Current Authenticated Admin Profile.
     */
    public function me(Request $request)
    {
        $user = $request->user();
        $adminRole = $user->admin_role ?: 'moderator';

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'admin_role' => $adminRole,
                'two_factor_enabled' => !empty($user->two_factor_confirmed_at),
                'last_login_at' => $user->last_login_at,
                'last_login_ip' => $user->last_login_ip,
            ],
            'permissions' => $this->getPermissionsForRole($adminRole),
        ]);
    }

    /**
     * Admin Logout & Session Invalidation.
     */
    public function logout(Request $request)
    {
        $user = $request->user();
        if ($user) {
            $user->tokens()->delete();
            $user->update(['current_session_token' => null]);

            ActivityLog::create([
                'admin_id' => $user->id,
                'action' => 'admin_logout',
                'description' => "Admin {$user->name} logged out.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'target_id' => $user->id,
                'target_type' => User::class,
            ]);
        }

        return response()->json(['message' => 'Logged out successfully.']);
    }

    /**
     * Helper: Issue Sanctum Session, Enforce Single Active Session & Log Audit.
     */
    private function issueAdminSession(User $user, Request $request)
    {
        // 1. Single Active Session Enforcement: revoke all prior tokens for this admin
        $user->tokens()->delete();

        // 2. Issue new token
        $sessionToken = Str::random(32);
        $tokenResult = $user->createToken('admin_auth_token');
        $token = $tokenResult->plainTextToken;

        // 3. Update audit & session tracking
        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
            'last_activity_at' => now(),
            'current_session_token' => hash('sha256', $sessionToken),
        ]);

        $adminRole = $user->admin_role ?: 'moderator';

        // 4. Record Activity Log
        ActivityLog::create([
            'admin_id' => $user->id,
            'action' => 'admin_login',
            'description' => "Admin {$user->name} ({$adminRole}) authenticated from IP: {$request->ip()}.",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'target_id' => $user->id,
            'target_type' => User::class,
            'metadata' => [
                'ip' => $request->ip(),
                'admin_role' => $adminRole,
                'mfa_authenticated' => !empty($user->two_factor_confirmed_at),
            ],
        ]);

        return response()->json([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'admin_role' => $adminRole,
                'two_factor_enabled' => !empty($user->two_factor_confirmed_at),
                'last_login_at' => $user->last_login_at,
            ],
            'permissions' => $this->getPermissionsForRole($adminRole),
            'message' => 'Administrative authentication successful.',
        ]);
    }

    /**
     * RBAC Permission Matrix
     */
    private function getPermissionsForRole(string $role): array
    {
        $commonPermissions = [
            'view_analytics',
            'manage_verifications',
            'view_users',
            'suspend_users',
            'view_jobs',
            'moderate_jobs',
            'manage_reports',
            'manage_profanity',
            'manage_support',
            'view_archives',
        ];

        if ($role === 'superadmin') {
            return array_merge($commonPermissions, [
                'manage_admins',
                'view_audit_logs',
                'purge_archives',
                'force_delete',
                'system_settings',
                'reauth_required_actions',
            ]);
        }

        return $commonPermissions;
    }
}
