<?php

namespace App\Http\Controllers;

use App\Models\JobPost;
use App\Models\JobReaction;
use App\Services\ExpoPushService;
use Illuminate\Http\Request;

class JobReactionController extends Controller
{
    protected ExpoPushService $expoPushService;

    public function __construct(ExpoPushService $expoPushService)
    {
        $this->expoPushService = $expoPushService;
    }

    /**
     * Toggle a heart reaction on a job post (workers only).
     * POST /jobs/{id}/react
     */
    public function toggle(Request $request, $id)
    {
        $user = $request->user('sanctum');
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $job = JobPost::with('employer')->findOrFail($id);

        $existing = JobReaction::where('user_id', $user->id)
            ->where('job_post_id', $job->id)
            ->where('type', 'heart')
            ->first();

        if ($existing) {
            $existing->delete();
            $reacted = false;
        } else {
            JobReaction::create([
                'user_id'     => $user->id,
                'job_post_id' => $job->id,
                'type'        => 'heart',
            ]);
            $reacted = true;

            // Notify the employer who posted this job
            if ($job->employer && $job->employer_id !== $user->id) {
                $workerName = $user->name ?: 'A worker';
                $jobTitle = $job->title;
                $this->expoPushService->sendToUser(
                    $job->employer,
                    'Interested Worker',
                    "{$workerName} is interested in your job posting \"{$jobTitle}\".",
                    [
                        'type' => 'job_interest',
                        'job_id' => (int) $job->id,
                        'worker_id' => (int) $user->id,
                    ]
                );
            }
        }

        $reactionsCount = JobReaction::where('job_post_id', $job->id)->where('type', 'heart')->count();

        return response()->json([
            'reacted'         => $reacted,
            'reactions_count' => $reactionsCount,
        ]);
    }

    /**
     * Web preview page for shared job posts.
     * GET /jobs/{id}
     */
    public function webPreview(Request $request, $id)
    {
        $job = JobPost::with('employer')->findOrFail($id);

        return view('jobs.preview', compact('job'));
    }
}
