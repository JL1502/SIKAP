<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

class EnsureRegistrationStatus
{
    public function handle(Request $request, Closure $next)
    {
        /** @var User|null $user */
        $user = Auth::user();
        if (!$user) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->is_suspended) {
            abort(403, 'Account suspended.');
        }

        if ($user->role === 'admin') {
            return $next($request);
        }

        // Heal any account that was prematurely marked 'approved' right after OTP
        // verification before uploading their required government ID.
        if (
            $user->email_verified_at &&
            $user->registration_status === 'approved' &&
            $user->verification_status === 'pending' &&
            empty($user->document_url)
        ) {
            $user->update(['registration_status' => 'pending_id_upload']);
            $user->registration_status = 'pending_id_upload';
        }

        // Legacy/factory employers without an explicit registration_status who are not
        // pending KYC or rejected are allowed through.
        if (
            $user->role === 'employer' &&
            $user->email_verified_at &&
            $user->registration_status === null &&
            $user->verification_status !== 'pending' &&
            $user->verification_status !== 'rejected'
        ) {
            return $next($request);
        }

        $status = $user->getRegistrationStatus();
        if ($status === 'approved') {
            return $next($request);
        }

        $path = $request->path();
        $allowedUploadPath = 'v1/auth/upload-id';
        $allowedLogoutPath = 'v1/auth/logout';
        $allowedEmailUpdatePath = 'api/v1/auth/email';
        $allowedEmailUpdatePathAlt = 'v1/auth/email';

        // Allow onboarding role and switching role
        $isOnboardRole = $path === 'v1/profile/onboard-role' || $path === 'api/v1/profile/onboard-role';
        $isSwitchRole = $path === 'v1/auth/switch-role' || $path === 'api/v1/auth/switch-role';
        $isSkillsRoute = $path === 'v1/skills' || $path === 'api/v1/skills';
        if ($isOnboardRole || $isSwitchRole || $isSkillsRoute) {
            return $next($request);
        }

        $isGetProfile = $request->isMethod('get') && ($path === 'v1/profile' || $path === 'api/v1/profile');

        if ($isGetProfile) {
            return $next($request);
        }

        $isSupportRequest = $request->isMethod('post') && ($path === 'v1/support' || $path === 'api/v1/support');

        if ($isSupportRequest) {
            return $next($request);
        }

        if (($status === 'pending_id_upload' || $status === 'rejected') && ($path === $allowedUploadPath || $path === 'api/' . $allowedUploadPath)) {
            return $next($request);
        }

        if ($path === $allowedLogoutPath || $path === 'api/' . $allowedLogoutPath) {
            return $next($request);
        }

        if ($status === 'pending_email_verification') {
            if ($path === $allowedEmailUpdatePath || $path === $allowedEmailUpdatePathAlt) {
                return $next($request);
            }
            return response()->json([
                'message' => 'Please verify your email to continue registration.',
                'registration_status' => $status,
                'next_step' => 'verify_email'
            ], 403);
        }

        if ($status === 'pending_id_upload') {
            return response()->json([
                'message' => 'Please upload your government ID to complete registration.',
                'registration_status' => $status,
                'next_step' => 'upload_id'
            ], 403);
        }

        if ($status === 'pending_review') {
            return response()->json([
                'message' => 'Your account is awaiting approval.',
                'registration_status' => $status
            ], 403);
        }

        if ($status === 'rejected') {
            return response()->json([
                'message' => 'Your previous application was rejected. Please log in and re-upload your ID to continue.',
                'registration_status' => $status
            ], 403);
        }

        return response()->json([
            'message' => 'Registration incomplete. Please continue the registration process.',
            'registration_status' => $status
        ], 403);
    }
}
