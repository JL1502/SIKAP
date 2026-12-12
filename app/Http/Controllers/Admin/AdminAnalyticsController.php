<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;

class AdminAnalyticsController extends Controller
{
    protected \App\Services\AnalyticsService $analyticsService;

    public function __construct(\App\Services\AnalyticsService $analyticsService)
    {
        $this->analyticsService = $analyticsService;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $from = $request->get('from', now()->subYear()->toDateString());
        $to = $request->get('to', now()->addDay()->toDateString());
        $interval = $request->get('interval', 'daily');

        $analytics = $this->analyticsService->all($from, $to, $interval);

        return response()->json($analytics);
    }
}
