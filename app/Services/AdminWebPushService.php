<?php

namespace App\Services;

use App\Models\AdminPushSubscription;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class AdminWebPushService
{
    /**
     * Send a Web Push notification to all subscribed admin browsers.
     */
    public static function sendToAdmins(string $title, string $body, string $url = '/dashboard', string $tag = 'sikap-admin'): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $publicKey = config('services.webpush.vapid_public_key');
        $privateKey = config('services.webpush.vapid_private_key');
        $subject = config('services.webpush.vapid_subject', 'mailto:admin@sikap.ph');

        if (empty($publicKey) || empty($privateKey)) {
            return;
        }

        $subscriptions = AdminPushSubscription::all();
        if ($subscriptions->isEmpty()) {
            return;
        }

        try {
            $webPush = new WebPush([
                'VAPID' => [
                    'subject'    => $subject,
                    'publicKey'  => $publicKey,
                    'privateKey' => $privateKey,
                ],
            ]);

            $payload = json_encode([
                'title' => $title,
                'body'  => $body,
                'url'   => $url,
                'tag'   => $tag,
            ]);

            foreach ($subscriptions as $sub) {
                $webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $sub->endpoint,
                        'keys'     => [
                            'p256dh' => $sub->p256dh,
                            'auth'   => $sub->auth,
                        ],
                    ]),
                    $payload
                );
            }

            foreach ($webPush->flush() as $report) {
                if (!$report->isSuccess() && $report->isSubscriptionExpired()) {
                    AdminPushSubscription::where('endpoint', $report->getEndpoint())->delete();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Admin Web Push failed: ' . $e->getMessage());
        }
    }
}
