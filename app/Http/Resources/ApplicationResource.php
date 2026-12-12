<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'job_post_id' => $this->job_post_id,
            'status' => $this->status,
            'conversation_id' => $this->conversation?->id,
            'cover_note' => $this->cover_note,
            'applied_at' => $this->applied_at,
            'shortlisted_at' => $this->shortlisted_at ? $this->shortlisted_at->toISOString() : ($this->status !== 'pending' && $this->status !== 'withdrawn' ? $this->updated_at?->toISOString() : null),
            'created_at' => $this->created_at,
        ];

        // Check if requesting user has already reviewed this application
        $user = $request->user();
        $userReview = null;
        if ($user) {
            $userReview = \App\Models\Review::query()
                ->where('application_id', $this->id)
                ->where('reviewer_id', $user->id)
                ->first();
        }
        $data['has_reviewed'] = (bool) $userReview;
        $data['user_review'] = $userReview ? [
            'id' => $userReview->id,
            'overall_rating' => (float) $userReview->overall_rating,
            'comment' => $userReview->comment,
            'created_at' => $userReview->created_at?->toISOString(),
        ] : null;

        $data['completed_at'] = $this->completed_at;

        // final_agreed_price: only if status in [employer_confirmed, accepted, completed]
        if (in_array($this->status, ['employer_confirmed', 'accepted', 'completed'])) {
            $data['final_agreed_price'] = $this->final_agreed_price;
        }

        $worker = $this->whenLoaded('worker');
        if ($worker) {
            $isWorkerDeleted = (bool) $worker->deleted_at;
            $workerData = [
                'id' => $worker->id,
                'name' => $isWorkerDeleted ? 'Deleted Account' : $worker->name,
                'avatar_url' => $isWorkerDeleted ? null : $worker->avatar_url,
                'barangay' => $worker->barangay,
                'municipality' => $worker->municipality,
                'reputation_score' => $worker->reputation_score,
                'verification_badge' => $isWorkerDeleted ? false : $worker->verification_badge,
                'is_deleted' => $isWorkerDeleted,
                'email' => null, // NEVER disclosed
                'completed_jobs_count' => \App\Models\Application::where('worker_id', $worker->id)->where('status', 'completed')->count(),
            ];

            // Load worker profile data
            if ($worker->workerProfile && !$isWorkerDeleted) {
                $workerData['bio'] = $worker->workerProfile->bio;
                $workerData['skills'] = $worker->workerProfile->skills->pluck('name');
                $workerData['experiences'] = $worker->workerProfile->experiences;
            }

            // Load worker received reviews from other employers
            $workerData['reviews'] = \App\Models\Review::query()
                ->where('reviewee_id', $worker->id)
                ->where('reviewer_role', 'employer')
                ->with(['reviewer' => function ($q) {
                    $q->withTrashed()->select('id', 'name', 'deleted_at');
                }])
                ->latest()
                ->take(5)
                ->get()
                ->map(function ($r) {
                    $isRevDeleted = !$r->reviewer || (bool) $r->reviewer->deleted_at;
                    return [
                        'id' => $r->id,
                        'reviewer_name' => $isRevDeleted ? 'Deleted Account' : $r->reviewer->name,
                        'overall_rating' => $r->overall_rating,
                        'comment' => $r->comment,
                        'created_at' => $r->created_at ? ($r->created_at instanceof \Carbon\CarbonInterface ? $r->created_at->toDateString() : (string)$r->created_at) : null
                    ];
                });

            // character_references: revealed in Stage 2 onwards (shortlisted, pending_negotiation, etc.)
            // phone: strictly revealed in Stage 4 onwards (accepted, completed) when the worker is hired
            // If the application is rejected, withdrawn, or declined, revoke employer viewing privileges.
            $isTerminalClosed = in_array($this->status, ['rejected', 'withdrawn', 'declined']);
            $isStage2OrAbove = !$isTerminalClosed && !$isWorkerDeleted && (
                in_array($this->status, ['shortlisted', 'pending_negotiation', 'employer_requested', 'employer_confirmed', 'accepted', 'completed']) ||
                $this->references_revealed
            );

            $isStage4OrAbove = !$isTerminalClosed && !$isWorkerDeleted && (
                in_array($this->status, ['accepted', 'completed']) ||
                $this->contact_revealed
            );

            $workerData['references_locked'] = !$isStage2OrAbove;
            $workerData['contact_locked'] = !$isStage4OrAbove;

            if ($isStage2OrAbove && $worker->workerProfile) {
                $workerData['character_references'] = $worker->workerProfile->references;
            } else {
                $workerData['character_references'] = null;
            }

            if ($isStage4OrAbove) {
                $workerData['phone'] = $worker->phone;
            } else {
                $workerData['phone'] = null;
            }

            // emergency contacts: revealed in Stage 4 onwards alongside direct phone contact
            if ($isStage4OrAbove) {
                $workerData['emergency_contact_name'] = $worker->emergency_contact_name;
                $workerData['emergency_contact_phone'] = $worker->emergency_contact_phone;
            } else {
                $workerData['emergency_contact_name'] = null;
                $workerData['emergency_contact_phone'] = null;
            }

            $data['references_locked'] = !$isStage2OrAbove;
            $data['contact_locked'] = !$isStage4OrAbove;
            $data['worker'] = $workerData;
        }

        if ($this->relationLoaded('job') && $this->job) {
            $job = $this->job;
            $employer = $job->relationLoaded('employer') ? $job->employer : null;
            $isEmpDeleted = !$employer || (bool) $employer->deleted_at;

            $data['job'] = [
                'id' => $job->id,
                'reference_number' => $job->reference_number,
                'title' => $job->title,
                'description' => $job->description,
                'compensation' => $job->compensation,
                'rate_unit' => $job->rate_unit,
                'barangay' => $job->barangay,
                'municipality' => $job->municipality,
                'exact_location' => $job->exact_location,
                'category' => $job->category,
                'categories' => $job->categories,
                'duration' => $job->duration,
                'duration_unit' => $job->duration_unit,
                'schedule_date' => $job->schedule_date?->toISOString(),
                'slots' => $job->slots,
                'accepted_count' => $job->accepted_count,
                'status' => $job->status,
                'rating_window_expires_at' => $job->rating_window_expires_at?->toISOString(),
                'completed_at' => $job->completed_at,
                'photos' => $job->photos ?? [],
                'employer' => $employer ? [
                    'id' => $employer->id,
                    'name' => $isEmpDeleted ? 'Deleted Account' : $employer->name,
                    'avatar_url' => $isEmpDeleted ? null : $employer->avatar_url,
                    'barangay' => $employer->barangay,
                    'municipality' => $employer->municipality,
                    'reputation_score' => $employer->reputation_score,
                    'is_deleted' => $isEmpDeleted,
                ] : [
                    'id' => $job->employer_id,
                    'name' => 'Deleted Account',
                    'avatar_url' => null,
                    'is_deleted' => true,
                ],
            ];
        }

        return $data;
    }
}
