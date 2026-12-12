<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessagesRead implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $conversationId,
        public int $readerId,
    ) {}

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('conversation.' . $this->conversationId),
        ];

        $conversation = \App\Models\Conversation::find($this->conversationId);
        if ($conversation) {
            if ($conversation->employer_id) {
                $channels[] = new PrivateChannel('user.' . $conversation->employer_id);
            }
            if ($conversation->worker_id) {
                $channels[] = new PrivateChannel('user.' . $conversation->worker_id);
            }
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'messages.read';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reader_id' => $this->readerId,
            'read_at' => now()->toISOString(),
        ];
    }
}
