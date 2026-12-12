<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Message $message) {}

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('conversation.' . $this->message->conversation_id),
        ];

        $conversation = $this->message->relationLoaded('conversation')
            ? $this->message->conversation
            : \App\Models\Conversation::find($this->message->conversation_id);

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
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'conversation_id' => $this->message->conversation_id,
            'sender_id' => $this->message->sender_id,
            'body' => $this->message->body,
            'image_url' => $this->message->image_url,
            'message_type' => $this->message->message_type,
            'card_type' => $this->message->card_type,
            'card_data' => $this->message->card_data,
            'card_resolved' => (bool) $this->message->card_resolved,
            'created_at' => $this->message->created_at?->toISOString() ?? now()->toISOString(),
            'read_at' => $this->message->read_at?->toISOString(),
            'sender' => $this->message->sender ? [
                'id' => $this->message->sender->id,
                'name' => $this->message->sender->name,
                'avatar_url' => $this->message->sender->avatar_url,
            ] : null,
        ];
    }
}
