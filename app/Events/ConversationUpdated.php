<?php

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Conversation $conversation) {}

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('conversation.' . $this->conversation->id),
        ];

        if ($this->conversation->employer_id) {
            $channels[] = new PrivateChannel('user.' . $this->conversation->employer_id);
        }
        if ($this->conversation->worker_id) {
            $channels[] = new PrivateChannel('user.' . $this->conversation->worker_id);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->conversation->id,
            'status' => $this->conversation->status,
            'last_message_at' => $this->conversation->last_message_at?->toISOString(),
            'last_message_preview' => $this->conversation->last_message_preview,
        ];
    }
}
