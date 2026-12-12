<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminConversationController extends Controller
{
    /**
     * Aggregate stats only — no message content exposed.
     */
    public function stats(Request $request): JsonResponse
    {
        $totalConversations = Conversation::count();
        $activeConversations = Conversation::where('status', 'open')->count();
        $lockedConversations = Conversation::where('status', 'locked')->count();
        $messagesToday = Message::whereDate('created_at', today())
            ->whereIn('message_type', ['text', 'image'])
            ->count();
        $avgMessagesPerConversation = Message::whereIn('message_type', ['text', 'image'])
            ->selectRaw('conversation_id, count(*) as cnt')
            ->groupBy('conversation_id')
            ->get()
            ->avg('cnt') ?? 0;
        
        return response()->json([
            'total_conversations'         => $totalConversations,
            'active_conversations'        => $activeConversations,
            'locked_conversations'        => $lockedConversations,
            'messages_today'             => $messagesToday,
            'avg_messages_per_hire'      => round($avgMessagesPerConversation, 1),
        ]);
    }
}
