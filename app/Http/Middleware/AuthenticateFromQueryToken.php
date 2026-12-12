<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateFromQueryToken
{
    /**
     * Handle an incoming request.
     * If request contains a token query parameter (such as for Server-Sent Events),
     * set the Authorization header so Sanctum can authenticate the request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->has('token') && !$request->headers->has('Authorization')) {
            $request->headers->set('Authorization', 'Bearer ' . $request->query('token'));
        }

        return $next($request);
    }
}
