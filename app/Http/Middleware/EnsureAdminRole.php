<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminRole
{
    /**
     * Handle an incoming request.
     * Roles can be passed as comma-separated or multiple arguments, e.g. "superadmin" or "superadmin,moderator".
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        $user = $request->user();

        if (!$user || $user->role !== 'admin') {
            return response()->json([
                'message' => 'Access denied. Administrative privileges required.'
            ], 403);
        }

        // If no specific sub-roles are requested, any admin qualifies
        if (empty($roles)) {
            return $next($request);
        }

        // Support comma-separated role strings like "superadmin,moderator"
        $allowedRoles = [];
        foreach ($roles as $roleGroup) {
            foreach (explode(',', $roleGroup) as $r) {
                $allowedRoles[] = trim($r);
            }
        }

        // If user has no specific admin_role, default to 'moderator'
        $userAdminRole = $user->admin_role ?: 'moderator';

        if (!in_array($userAdminRole, $allowedRoles, true)) {
            return response()->json([
                'message' => 'Forbidden. This action requires ' . implode(' or ', $allowedRoles) . ' privileges.',
                'required_role' => $allowedRoles,
                'current_role' => $userAdminRole,
            ], 403);
        }

        return $next($request);
    }
}
