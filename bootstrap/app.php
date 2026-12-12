<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToGroup('api', \App\Http\Middleware\AuthenticateFromQueryToken::class);
        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'registration_status' => \App\Http\Middleware\EnsureRegistrationStatus::class,
            'admin_role' => \App\Http\Middleware\EnsureAdminRole::class,
            'reauth' => \App\Http\Middleware\EnsureReauthenticated::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                    return response()->json([
                        'message' => 'The requested record was not found.',
                        'error' => 'not_found',
                    ], 404);
                }

                // Keep standard HTTP exceptions (400, 401, 403, 404, 422, 429) as thrown by abort() / validation
                if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    $statusCode = $e->getStatusCode();
                    if ($statusCode === 404) {
                        return response()->json([
                            'message' => ($e->getMessage() && !str_contains($e->getMessage(), 'No query results')) 
                                ? $e->getMessage() 
                                : 'The requested resource was not found.',
                            'error' => 'not_found',
                        ], 404);
                    }
                    if ($statusCode < 500) {
                        return response()->json([
                            'message' => $e->getMessage() ?: 'An error occurred.',
                        ], $statusCode);
                    }
                }

                if ($e instanceof \Illuminate\Validation\ValidationException) {
                    return null; // Let Laravel render validation errors normally
                }

                if ($e instanceof \Illuminate\Auth\AuthenticationException) {
                    return response()->json(['message' => 'Unauthenticated.'], 401);
                }

                // For all unhandled 500-level exceptions, log the error internally and return a clean generic message
                \Illuminate\Support\Facades\Log::error($e);

                return response()->json([
                    'message' => 'An unexpected server error occurred. Please try again later.',
                ], 500);
            }
        });
    })->create();
