<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnsureReauthenticated
{
    /**
     * Handle an incoming request.
     * Ensures that the administrator has completed step-up re-authentication
     * within the elevated privilege window (5 minutes).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // Extract token from header or request parameter
        $reauthToken = $request->header('X-Reauth-Token')
            ?: $request->input('reauth_token')
            ?: $request->query('reauth_token');

        if (!$reauthToken) {
            return response()->json([
                'message' => 'Re-authentication required. Please confirm your credentials to proceed.',
                'error' => 'reauth_required',
            ], 403);
        }

        $cacheKey = 'admin_reauth_' . $reauthToken;
        $session = Cache::get($cacheKey);

        if (!$session || !isset($session['user_id']) || (int)$session['user_id'] !== (int)$user->id) {
            return response()->json([
                'message' => 'Re-authentication session expired or invalid. Please re-enter your credentials.',
                'error' => 'reauth_expired',
            ], 403);
        }

        return $next($request);
    }
}
