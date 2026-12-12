<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Services\MessageService;
use App\Services\SupabaseStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MessageController extends Controller
{
    public function __construct(
        private MessageService $messageService,
        private SupabaseStorageService $storage,
    ) {}

    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        $userId = $request->user()->id;
        abort_unless($conversation->isParticipant($userId), 403, 'Access denied.');
        
        // Ensure action cards in conversation match current application stage (cached for 60s per status)
        $cacheKey = 'conv_cards_synced_' . $conversation->id . '_' . ($conversation->application?->status ?? 'none');
        if (!\Illuminate\Support\Facades\Cache::has($cacheKey)) {
            $this->messageService->syncApplicationCards($conversation);
            \Illuminate\Support\Facades\Cache::put($cacheKey, true, 60);
        }

        $messages = $conversation->messages()
            ->with('sender:id,name,avatar_url')
            ->orderBy('created_at', 'asc')
            ->cursorPaginate(50);
        
        $isEmployer = $userId === $conversation->employer_id;
        if ($isEmployer) {
            $workerName = $conversation->worker?->name ?? 'Worker';
            $messages->getCollection()->transform(function ($message) use ($workerName) {
                if ($message->message_type === 'system') {
                    $isHired = ($message->card_data['system_event'] ?? null) === 'worker_hired'
                        || str_contains($message->body, 'You are hired! The job is officially in progress');
                    if ($isHired) {
                        $name = $message->card_data['worker_name'] ?? $workerName;
                        $message->body = "🎉 {$name} is officially hired! The job is in progress. Coordinate details, stay safe, and communicate here.";
                    }
                }
                return $message;
            });
        }
        
        return response()->json($messages);
    }

    public function store(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        abort_unless($conversation->isParticipant($user->id), 403, 'Access denied.');
        abort_unless($conversation->status === 'open', 422, 'This conversation is locked.');

        // Block check: If either user has blocked the other, reject messaging
        $otherUserId = $user->id === $conversation->employer_id ? $conversation->worker_id : $conversation->employer_id;
        if ($user->isBlocking($otherUserId)) {
            return response()->json(['message' => 'You cannot send messages to a user you have blocked. Unblock them first.'], 403);
        }
        if ($user->isBlockedBy($otherUserId)) {
            return response()->json(['message' => 'You cannot send messages to this user.'], 403);
        }
        
        // Employer must engage first (via message or action card) before worker can reply
        $hasEmployerEngagement = $conversation->messages()
            ->where(function ($q) use ($conversation) {
                $q->where('sender_id', $conversation->employer_id)
                  ->orWhereIn('card_type', [
                      'job_request',
                      'confirm_hire',
                      'accept_or_reject',
                      'worker_contact_reveal',
                      'employer_contact_reveal',
                      'mark_complete',
                      'flag_offline',
                  ]);
            })
            ->exists();
        
        if (!$hasEmployerEngagement && $user->id !== $conversation->employer_id) {
            return response()->json(['message' => 'The employer will send the first message or job offer to start the conversation.'], 403);
        }
        
        $request->validate([
            'body'  => 'required_without:image|nullable|string|max:1000',
            'image' => 'required_without:body|nullable|image|max:5120',
        ]);
        
        // Profanity check for text messages
        $profanityCheck = null;
        if ($request->filled('body')) {
            $profanityCheck = \App\Services\ProfanityService::check($request->body);
            if ($profanityCheck && $profanityCheck['action'] === 'block') {
                try {
                    \App\Models\Report::create([
                        'reporter_id'     => null,
                        'reportable_type' => 'user',
                        'reportable_id'   => $user->id,
                        'type'            => 'flagged_content',
                        'description'     => "Auto-Blocked Prohibited Word: \"{$profanityCheck['word']}\" [Sender: {$user->name} (ID #{$user->id}), Conv #{$conversation->id}] — Blocked Content: \"" . mb_substr($request->body, 0, 200) . "\"",
                        'status'          => 'open',
                    ]);
                    \Illuminate\Support\Facades\Cache::increment('admin_pending_reports_count');
                } catch (\Throwable $e) {}

                return response()->json([
                    'message' => 'The message contains prohibited language.',
                    'errors'  => ['body' => ['The message contains prohibited language.']]
                ], 422);
            }
        }
        
        $imageUrl = null;
        $messageType = 'text';
        
        if ($request->hasFile('image')) {
            $imageUrl = $this->storage->upload(
                $request->file('image'),
                'chat-images/' . $conversation->id . '/' . uniqid() . '.' . $request->file('image')->extension()
            );
            $messageType = 'image';
        }
        
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $user->id,
            'body'            => $request->body,
            'image_url'       => $imageUrl,
            'message_type'    => $messageType,
        ]);
        
        // Auto-create moderation report for flag-tier language
        if ($profanityCheck && $profanityCheck['action'] === 'flag') {
            \App\Services\ProfanityService::createFlagReport($message, $profanityCheck['word'], $request->body);
            $message->setAttribute('content_warnings', [$profanityCheck['word']]);
        }
        
        $preview = $messageType === 'image' ? '📷 Image' : substr($request->body, 0, 100);
        $conversation->update([
            'last_message_at'      => now(),
            'last_message_preview' => $preview,
        ]);
        
        $message->load('sender:id,name,avatar_url');

        // Broadcast immediately over WebSocket so real-time badge updates in milliseconds
        try {
            broadcast(new \App\Events\MessageSent($message));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on store message: ' . $e->getMessage());
        }

        // Deliver push notification afterwards
        $recipientId = $otherUserId;
        if ($recipientId) {
            try {
                $recipient = \App\Models\User::find($recipientId);
                if ($recipient) {
                    $this->messageService->notifyRecipient($conversation, $message, $user, $recipient);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Push notification failed on store message: ' . $e->getMessage());
            }
        }

        return response()->json($message, 201);
    }

    public function read(Request $request, Conversation $conversation): JsonResponse
    {
        $userId = $request->user()->id;
        abort_unless($conversation->isParticipant($userId), 403, 'Access denied.');
        
        $conversation->messages()
            ->whereNull('read_at')
            ->where('sender_id', '!=', $userId)
            ->whereNotNull('sender_id')
            ->update(['read_at' => now()]);

        try {
            broadcast(new \App\Events\MessagesRead($conversation->id, $userId));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on read: ' . $e->getMessage());
        }
        
        return response()->json(['message' => 'Messages marked as read.']);
    }

    public function typing(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        abort_unless($conversation->isParticipant($user->id), 403, 'Access denied.');

        try {
            broadcast(new \App\Events\UserTyping($conversation->id, $user->id, $user->name));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on typing: ' . $e->getMessage());
        }

        return response()->json(['status' => 'ok']);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = $user->id;
        
        $role = $request->query('role');
        if (!$role && in_array($user->role, ['worker', 'employer'])) {
            $role = $user->role;
        }

        $query = Message::whereHas('conversation', fn($q) => $q->forRole($userId, $role))
            ->whereNull('read_at')
            ->where('sender_id', '!=', $userId)
            ->whereNotNull('sender_id');

        $count = (clone $query)->count();

        $latest = (clone $query)
            ->with(['sender:id,name,avatar_url'])
            ->latest('id')
            ->first();
        
        return response()->json([
            'unread_count'   => $count,
            'latest_message' => $latest ? [
                'id'              => $latest->id,
                'conversation_id' => $latest->conversation_id,
                'sender_id'       => $latest->sender_id,
                'sender_name'     => $latest->sender?->name ?? 'SIKAP',
                'body'            => $latest->body,
                'image_url'       => $latest->image_url,
                'message_type'    => $latest->message_type,
                'card_type'       => $latest->card_type,
                'created_at'      => $latest->created_at?->toISOString() ?? now()->toISOString(),
            ] : null,
        ]);
    }
}
