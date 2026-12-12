<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Models\JobPost;
use Illuminate\Support\Facades\Auth;

class SavedJobController extends Controller
{
    public function index()
    {
        $userId = Auth::id();

        $savedJobs = \App\Models\SavedJob::where('user_id', $userId)
            ->with(['jobPost' => function ($q) use ($userId) {
                $q->with('employer')
                  ->withCount(['reactions as reactions_count' => function ($r) {
                      $r->where('type', 'heart');
                  }])
                  ->withExists(['reactions as user_has_reacted' => function ($r) use ($userId) {
                      $r->where('user_id', $userId)->where('type', 'heart');
                  }]);
            }])
            ->latest()
            ->get()
            ->filter(fn($savedJob) => !is_null($savedJob->jobPost))
            ->map(function ($savedJob) {
                // Return the job post object directly with an additional flag
                $job = $savedJob->jobPost->toArray();
                $job['saved_id'] = $savedJob->id;
                return $job;
            })
            ->values();

        return response()->json(['data' => $savedJobs]);
    }

    public function toggle($id)
    {
        $job = JobPost::findOrFail($id);
        $userId = Auth::id();

        $savedJob = \App\Models\SavedJob::where('user_id', $userId)
            ->where('job_post_id', $job->id)
            ->first();

        if ($savedJob) {
            $savedJob->delete();
            return response()->json(['message' => 'Job removed from saved list.', 'saved' => false]);
        } else {
            \App\Models\SavedJob::create([
                'user_id' => $userId,
                'job_post_id' => $job->id
            ]);
            return response()->json(['message' => 'Job saved.', 'saved' => true]);
        }
    }
}
