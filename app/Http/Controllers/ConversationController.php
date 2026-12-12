<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\MessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    public function __construct(private MessageService $messageService) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = $user->id;
        
        // Support explicit role query: ?role=worker | employer | all
        // Defaults to authenticated user's active role if none provided
        $role = $request->query('role');
        if (!$role && in_array($user->role, ['worker', 'employer'])) {
            $role = $user->role;
        }

        $conversations = Conversation::forRole($userId, $role)
            ->with([
                'employer:id,name,avatar_url',
                'worker:id,name,avatar_url',
                'application:id,job_post_id,status,final_agreed_price',
                'application.job:id,title,employer_id',
            ])
            ->withCount(['messages as unread_count' => function ($q) use ($userId) {
                $q->whereNull('read_at')->where('sender_id', '!=', $userId)->whereNotNull('sender_id');
            }])
            ->orderByDesc('last_message_at')
            ->paginate(20);
        
        $myBlockedIds = $user->blockedUsers()->pluck('blocked_id')->toArray();
        $blockedMeIds = $user->blockedByUsers()->pluck('blocker_id')->toArray();

        $conversations->getCollection()->transform(function ($conv) use ($userId, $myBlockedIds, $blockedMeIds) {
            $otherUser = $userId === $conv->employer_id ? $conv->worker : $conv->employer;
            $otherId = $userId === $conv->employer_id ? $conv->worker_id : $conv->employer_id;
            $isBlockedByMe = in_array($otherId, $myBlockedIds);
            $isBlockedByOther = in_array($otherId, $blockedMeIds);
            $isOtherDeleted = !$otherUser || (bool) $otherUser->deleted_at;

            return [
                'id'                   => $conv->id,
                'application_id'       => $conv->application_id,
                'job_id'               => $conv->application->job_post_id ?? $conv->application->job->id ?? null,
                'job_title'            => $conv->application->job->title ?? 'Job',
                'status'               => $conv->status,
                'final_agreed_price'   => $conv->application?->final_agreed_price ? (float) $conv->application->final_agreed_price : null,
                'employer_id'          => $conv->employer_id,
                'worker_id'            => $conv->worker_id,
                'my_role'              => $userId === $conv->employer_id ? 'employer' : 'worker',
                'other_user'           => $otherUser ? [
                    'id'         => $otherUser->id,
                    'name'       => $isOtherDeleted ? 'Deleted Account' : $otherUser->name,
                    'avatar_url' => $isOtherDeleted ? null : $otherUser->avatar_url,
                    'role'       => $userId === $conv->employer_id ? 'worker' : 'employer',
                    'is_deleted' => $isOtherDeleted,
                ] : [
                    'id'         => $otherId,
                    'name'       => 'Deleted Account',
                    'avatar_url' => null,
                    'role'       => $userId === $conv->employer_id ? 'worker' : 'employer',
                    'is_deleted' => true,
                ],
                'last_message_preview' => $conv->last_message_preview,
                'last_message_at'      => $conv->last_message_at,
                'unread_count'         => $conv->unread_count,
                'is_blocked_by_me'     => $isBlockedByMe,
                'is_blocked_by_other'  => $isBlockedByOther,
                'is_blocked'           => $isBlockedByMe || $isBlockedByOther,
            ];
        });
        
        return response()->json($conversations);
    }

    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $userId = $user->id;
        abort_unless($conversation->isParticipant($userId), 403, 'Access denied.');
        
        $conversation->load([
            'employer:id,name,avatar_url',
            'worker:id,name,avatar_url',
            'application:id,status,job_post_id,final_agreed_price',
            'application.job:id,title,compensation,rate_unit,duration,duration_unit',
        ]);
        
        $otherUser = $userId === $conversation->employer_id ? $conversation->worker : $conversation->employer;
        $otherUserId = $userId === $conversation->employer_id ? $conversation->worker_id : $conversation->employer_id;
        $isBlockedByMe = $user->isBlocking($otherUserId);
        $isBlockedByOther = $user->isBlockedBy($otherUserId);
        $isOtherDeleted = !$otherUser || (bool) $otherUser->deleted_at;
        
        $hasReviewed = false;
        if ($conversation->application_id) {
            $hasReviewed = \App\Models\Review::query()
                ->where('application_id', $conversation->application_id)
                ->where('reviewer_id', $userId)
                ->exists();
        }
        
        return response()->json([
            'id'                 => $conversation->id,
            'application_id'     => $conversation->application_id,
            'job_id'             => $conversation->application->job_post_id ?? $conversation->application->job->id ?? null,
            'employer_id'        => $conversation->employer_id,
            'worker_id'          => $conversation->worker_id,
            'job_title'          => $conversation->application->job->title ?? 'Job',
            'job_compensation'   => $conversation->application?->job?->compensation ? (float) $conversation->application->job->compensation : null,
            'job_rate_unit'      => $conversation->application?->job?->rate_unit,
            'application_status' => $conversation->application?->status ?? null,
            'has_reviewed'       => $hasReviewed,
            'status'             => $conversation->status,
            'final_agreed_price' => $conversation->application?->final_agreed_price ? (float) $conversation->application->final_agreed_price : null,
            'my_role'            => $userId === $conversation->employer_id ? 'employer' : 'worker',
            'other_user'         => $otherUser ? [
                'id'         => $otherUser->id,
                'name'       => $isOtherDeleted ? 'Deleted Account' : $otherUser->name,
                'avatar_url' => $isOtherDeleted ? null : $otherUser->avatar_url,
                'role'       => $userId === $conversation->employer_id ? 'worker' : 'employer',
                'is_deleted' => $isOtherDeleted,
            ] : [
                'id'         => $otherUserId,
                'name'       => 'Deleted Account',
                'avatar_url' => null,
                'role'       => $userId === $conversation->employer_id ? 'worker' : 'employer',
                'is_deleted' => true,
            ],
            'last_message_at'    => $conversation->last_message_at,
            'is_blocked_by_me'   => $isBlockedByMe,
            'is_blocked_by_other'=> $isBlockedByOther,
            'is_blocked'         => $isBlockedByMe || $isBlockedByOther,
        ]);
    }

    public function unlock(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        abort_unless($conversation->employer_id === $user->id, 403, 'Only the employer can unlock this chat.');
        abort_unless(in_array($conversation->status, ['locked', 'unlock_requested']), 422, 'Conversation is already open.');
        
        $conversation->update(['status' => 'open']);
        
        // Resolve any open unlock_request action cards
        $openCards = $conversation->messages()
            ->where('card_type', 'unlock_request')
            ->where('card_resolved', false)
            ->get();
        foreach ($openCards as $card) {
            $this->messageService->resolveCard($card, $user, ['reopened_by' => $user->id]);
        }

        try {
            broadcast(new \App\Events\ConversationUpdated($conversation));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on unlock: ' . $e->getMessage());
        }

        // Notify worker
        $this->messageService->insertSystemMessage($conversation, $user->name . ' reopened this conversation.');
        
        // Notify worker via push
        $conversation->loadMissing(['employer', 'worker']);
        if ($conversation->worker) {
            $this->messageService->notifyRecipient(
                $conversation,
                new \App\Models\Message(['message_type' => 'system', 'body' => 'Chat reopened']),
                $user,
                $conversation->worker
            );
        }
        
        return response()->json(['message' => 'Conversation unlocked.']);
    }

    public function declineUnlock(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        abort_unless($conversation->employer_id === $user->id, 403, 'Only the employer can decline this request.');
        abort_unless($conversation->status === 'unlock_requested', 422, 'There is no pending unlock request.');
        
        $conversation->update(['status' => 'locked']);
        
        // Resolve any open unlock_request action cards as declined
        $openCards = $conversation->messages()
            ->where('card_type', 'unlock_request')
            ->where('card_resolved', false)
            ->get();
        foreach ($openCards as $card) {
            $this->messageService->resolveCard($card, $user, ['declined' => true, 'declined_by' => $user->id]);
        }

        try {
            broadcast(new \App\Events\ConversationUpdated($conversation));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on declineUnlock: ' . $e->getMessage());
        }

        $this->messageService->insertSystemMessage($conversation, $user->name . ' declined to reopen this conversation.');
        
        $conversation->loadMissing(['employer', 'worker']);
        if ($conversation->worker) {
            $this->messageService->notifyRecipient(
                $conversation,
                new \App\Models\Message(['message_type' => 'system', 'body' => $user->name . ' declined to reopen the chat']),
                $user,
                $conversation->worker
            );
        }

        return response()->json(['message' => 'Unlock request declined.']);
    }

    public function requestUnlock(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        abort_unless($conversation->worker_id === $user->id, 403, 'Only the worker can request to reopen this chat.');
        abort_unless($conversation->status === 'locked', 422, 'Conversation is not locked or already has a pending request.');
        
        $conversation->update(['status' => 'unlock_requested']);

        try {
            broadcast(new \App\Events\ConversationUpdated($conversation));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on requestUnlock: ' . $e->getMessage());
        }
        
        // Insert action card for employer
        $this->messageService->insertActionCard($conversation, 'unlock_request', [
            'worker_id'   => $user->id,
            'worker_name' => $user->name,
        ]);
        
        // Push notify employer
        $conversation->loadMissing(['employer', 'worker']);
        $employer = $conversation->employer;
        if ($employer) {
            $this->messageService->notifyRecipient(
                $conversation,
                new \App\Models\Message(['message_type' => 'system', 'body' => $user->name . ' requested to reopen the chat']),
                $user,
                $employer
            );
        }
        
        return response()->json(['message' => 'Unlock request sent to employer.']);
    }
}
