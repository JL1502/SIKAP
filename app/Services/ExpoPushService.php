<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExpoPushService
{
    /**
     * Send a push notification to a user.
     *
     * @param User $user
     * @param string $title
     * @param string $body
     * @param array $data
     * @return bool
     */
    public function sendToUser(User $user, string $title, string $body, array $data = []): bool
    {
        try {
            $notificationData = array_merge([
                'title' => $title,
                'message' => $body,
                'role' => $user->role ?? 'worker',
            ], $data);

            $notification = $user->notifications()->create([
                'id' => \Illuminate\Support\Str::uuid(),
                'type' => 'AppNotification',
                'data' => $notificationData,
                'read_at' => null,
            ]);

            try {
                $unreadCount = $user->unreadNotifications()->count();
                broadcast(new \App\Events\NotificationSent($user->id, [
                    'id' => $notification->id,
                    'type' => 'AppNotification',
                    'data' => $notificationData,
                    'read_at' => null,
                    'created_at' => $notification->created_at?->toISOString() ?? now()->toISOString(),
                ], $unreadCount));
            } catch (\Throwable $e) {
                Log::warning('Broadcast failed on notification creation: ' . $e->getMessage());
            }
        } catch (\Throwable $e) {
            Log::error('ExpoPushService DB notification error: ' . $e->getMessage());
        }

        // 2. Deliver push notification if token is registered and notifications are enabled
        if (!$user->expo_push_token || !$user->push_notifications) {
            return false;
        }

        try {
            $response = Http::connectTimeout(1)->timeout(1)->post('https://exp.host/--/api/v2/push/send', [
                'to' => $user->expo_push_token,
                'title' => $title,
                'body' => $body,
                'data' => $data,
                'sound' => 'default',
            ]);

            if ($response->successful()) {
                return true;
            }

            Log::error('Expo Push Error: ' . $response->body());
            return false;
        } catch (\Exception $e) {
            Log::error('Expo Push Exception: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send a push notification ONLY (without creating a database notification).
     * Used for chat messages to avoid polluting the in-app Notifications tab.
     */
    public function sendPushOnly(User $user, string $title, string $body, array $data = []): bool
    {
        if (!$user->expo_push_token || !$user->push_notifications) {
            return false;
        }

        try {
            $response = Http::timeout(2)->post('https://exp.host/--/api/v2/push/send', [
                'to' => $user->expo_push_token,
                'title' => $title,
                'body' => $body,
                'data' => $data,
                'sound' => 'default',
            ]);

            if ($response->successful()) {
                return true;
            }

            Log::error('Expo Push Error: ' . $response->body());
            return false;
        } catch (\Exception $e) {
            Log::error('Expo Push Exception: ' . $e->getMessage());
            return false;
        }
    }

    public function sendMessageNotification(User $recipient, string $senderName, string $preview, int $conversationId): void
    {
        $title = 'New message from ' . $senderName;
        $body = strlen($preview) > 80 ? substr($preview, 0, 80) . '…' : $preview;
        
        $data = [
            'conversation_id' => $conversationId,
            'role'            => $recipient->role ?? 'worker',
        ];
        
        // Use sendPushOnly to avoid inserting chat messages into the in-app Notifications list
        $this->sendPushOnly($recipient, $title, $body, $data);
    }
}
