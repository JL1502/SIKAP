<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use App\Mail\SupportTicketReply;
use App\Http\Controllers\Controller;

class SupportController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            'subject' => 'required|string|max:255|no_profanity',
            'message' => 'required|string|no_profanity',
        ], [
            'subject.no_profanity' => 'The subject contains inappropriate language.',
            'message.no_profanity' => 'The message contains inappropriate language.',
        ]);

        $ticket = SupportTicket::create([
            'user_id' => $request->user()->id,
            'subject' => $request->subject,
            'message' => $request->message,
            'status' => 'open'
        ]);

        // Check for flagged words in subject or message (context review tier)
        $contentWarnings = [];
        $checkSubject = \App\Services\ProfanityService::check($request->subject);
        $checkMessage = \App\Services\ProfanityService::check($request->message);

        $flaggedWord = null;
        $excerpt = '';
        if ($checkSubject && $checkSubject['action'] === 'flag') {
            $flaggedWord = $checkSubject['word'];
            $excerpt = $request->subject;
            $contentWarnings[] = $flaggedWord;
        }
        if ($checkMessage && $checkMessage['action'] === 'flag') {
            $flaggedWord = $flaggedWord ?? $checkMessage['word'];
            $excerpt = $excerpt ? "{$excerpt} | {$request->message}" : $request->message;
            if (!in_array($checkMessage['word'], $contentWarnings)) {
                $contentWarnings[] = $checkMessage['word'];
            }
        }

        if ($flaggedWord) {
            \App\Services\ProfanityService::createFlagReport($ticket, $flaggedWord, $excerpt);
        }

        $responsePayload = [
            'message' => 'Support ticket created successfully',
            'ticket' => $ticket
        ];
        if (!empty($contentWarnings)) {
            $responsePayload['content_warnings'] = $contentWarnings;
        }

        return response()->json($responsePayload, 201);
    }

    public function index()
    {
        $tickets = SupportTicket::with('user:id,name,email,avatar_url,role')->orderBy('created_at', 'desc')->get();
        return response()->json(['data' => $tickets]);
    }

    public function myTickets(Request $request)
    {
        $userId = $request->user()->id;
        $tickets = SupportTicket::where('user_id', $userId)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json(['data' => $tickets]);
    }

    public function reply(Request $request, $id)
    {
        $request->validate([
            'admin_reply' => 'required|string',
        ]);

        $ticket = SupportTicket::with('user')->findOrFail($id);
        
        $ticket->update([
            'admin_reply' => $request->admin_reply,
            'status' => 'resolved'
        ]);

        ActivityLog::create([
            'admin_id' => $request->user()->id,
            'action' => 'reply_support',
            'description' => "Admin {$request->user()->name} replied to support ticket (ID: {$ticket->id}) by user {$ticket->user->name}.",
            'target_id' => $ticket->id,
            'target_type' => SupportTicket::class,
        ]);

        try {
            if ($ticket->user && $ticket->user->email) {
                Mail::to($ticket->user->email)->send(new SupportTicketReply($ticket));
            }
        } catch (\Throwable $e) {
            \Log::warning("Support ticket email notification skipped: " . $e->getMessage());
        }

        // Send in-app notification so user is notified directly in SIKAP
        try {
            if ($ticket->user) {
                $notifData = [
                    'title'     => 'Support Ticket Resolved',
                    'message'   => "Support replied to your ticket: \"{$ticket->subject}\"",
                    'ticket_id' => $ticket->id,
                ];

                $notification = $ticket->user->notifications()->create([
                    'id'              => (string) \Illuminate\Support\Str::uuid(),
                    'type'            => 'App\Notifications\SupportTicketReply',
                    'notifiable_type' => 'App\Models\User',
                    'notifiable_id'   => $ticket->user_id,
                    'data'            => json_encode($notifData),
                ]);

                try {
                    $unreadCount = $ticket->user->unreadNotifications()->count();
                    broadcast(new \App\Events\NotificationSent($ticket->user->id, [
                        'id' => $notification->id,
                        'type' => 'SupportTicketReply',
                        'data' => $notifData,
                        'read_at' => null,
                        'created_at' => now()->toISOString(),
                    ], $unreadCount));
                } catch (\Throwable $e) {
                    \Log::warning('Broadcast failed on support reply notification: ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            \Log::warning("In-app notification for support reply failed: " . $e->getMessage());
        }

        return response()->json([
            'message' => 'Reply sent and ticket resolved',
            'ticket' => $ticket
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|in:open,processing,resolved',
        ]);

        $ticket = SupportTicket::findOrFail($id);
        $ticket->update(['status' => $request->status]);

        ActivityLog::create([
            'admin_id' => $request->user()->id,
            'action' => 'update_support_status',
            'description' => "Admin {$request->user()->name} updated support ticket (ID: {$ticket->id}) status to {$request->status}.",
            'target_id' => $ticket->id,
            'target_type' => SupportTicket::class,
        ]);

        return response()->json([
            'message' => 'Ticket status updated',
            'ticket' => $ticket
        ]);
    }
}
