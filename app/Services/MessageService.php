<?php

/**
 * ============================================================================
 * In-App Chat & Interactive Action Card Service (MessageService.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Manages real-time in-app conversations between Employers and shortlisted
 *     Workers, orchestrating system announcements, interactive hiring workflow
 *     action cards, card deduplication/synchronization, and conversation locking.
 *
 * (b) Key Business Rules Enforced:
 *     - Chat Creation on Shortlist (Stage 2): A conversation is only created once
 *       an employer shortlists an applicant (`createConversation`), preventing
 *       unsolicited spam before Stage 2 of Progressive Data Disclosure.
 *     - Single-Active-Card Deduplication (`actionGroups`): Ensures at most one
 *       interactive card per logical action group (`job_proposal`, `accept_or_reject`,
 *       `cancel_hire`, `flag_offline`, `mark_complete`, `worker_contact`, etc.)
 *       exists in a conversation at any time.
 *     - Bidirectional State Synchronization (`syncApplicationCards`): Guarantees
 *       that even if hiring actions are triggered outside the chat screen (e.g., from
 *       the Applicant Management screen), the chat's action cards are automatically
 *       resolved and updated to match the current `Application` status.
 *     - Conversation Auto-Locking (`lockConversation`): Transitions the conversation
 *       to `locked` when an application is withdrawn, declined, cancelled, or when
 *       both parties complete their post-job ratings and reviews.
 *
 * (c) Data Flow:
 *     `ApplicationService` / `ConversationController` -> `MessageService`
 *     -> `Conversation` & `Message` Eloquent Models -> Laravel Reverb / Pusher
 *     WebSocket Broadcasts (`MessageSent`, `ConversationUpdated`) + `ExpoPushService`.
 * ============================================================================
 */

namespace App\Services;

use App\Models\Application;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;

class MessageService
{
    public function __construct(private ExpoPushService $pushService) {}

    /**
     * Create a conversation for an application and seed initial action cards.
     */
    public function createConversation(Application $application): Conversation
    {
        $conversation = Conversation::create([
            'application_id' => $application->id,
            'employer_id'    => $application->job->employer_id,
            'worker_id'      => $application->worker_id,
            'status'         => 'open',
        ]);

        $employer = $application->job?->employer;
        $worker = $application->worker;
        $job = $application->job;

        $employerName = $employer?->name ?? 'The employer';
        $workerName = $worker?->name ?? 'The applicant';
        $jobTitle = $job?->title ?? 'the job';

        // System message announcing the shortlist at the start of the chat
        $this->insertSystemMessage(
            $conversation,
            "{$employerName} shortlisted your application for '{$jobTitle}'."
        );

        // Action card: Shortlisted card guiding next steps and allowing final price confirmation
        $this->insertActionCard($conversation, 'job_request', [
            'application_id' => $application->id,
            'job_id'         => $job?->id,
            'job_title'      => $jobTitle,
            'employer_name'  => $employerName,
            'worker_name'    => $workerName,
            'compensation'   => $job?->compensation ? (float) $job->compensation : null,
            'rate_unit'      => $job?->rate_unit,
        ]);

        return $conversation;
    }


    public function insertSystemMessage(Conversation $conversation, string $body, array $cardData = []): Message
    {
        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => null,
            'body'            => $body,
            'message_type'    => 'system',
            'card_data'       => !empty($cardData) ? $cardData : null,
        ]);
        $this->touchConversation($conversation, $body);

        try {
            broadcast(new \App\Events\MessageSent($msg));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on system message: ' . $e->getMessage());
        }

        return $msg;
    }

    public function insertActionCard(Conversation $conversation, string $cardType, array $cardData = []): Message
    {
        // Define action groups: only one card should ever exist per action in a conversation
        $actionGroups = [
            'job_proposal'     => ['job_request', 'confirm_hire'],
            'accept_or_reject' => ['accept_or_reject'],
            'cancel_hire'      => ['cancel_hire'],
            'flag_offline'     => ['flag_offline'],
            'mark_complete'    => ['mark_complete'],
            'worker_contact'   => ['worker_contact_reveal'],
            'employer_contact' => ['employer_contact_reveal'],
            'unlock_request'   => ['unlock_request'],
        ];

        $matchedTypes = [$cardType];
        foreach ($actionGroups as $types) {
            if (in_array($cardType, $types)) {
                $matchedTypes = $types;
                break;
            }
        }

        // Remove any previous action cards of the same action so only one exists
        $conversation->messages()
            ->where('message_type', 'action_card')
            ->whereIn('card_type', $matchedTypes)
            ->delete();

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => null,
            'message_type'    => 'action_card',
            'card_type'       => $cardType,
            'card_data'       => $cardData,
            'card_resolved'   => false,
        ]);

        try {
            broadcast(new \App\Events\MessageSent($msg));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on action card: ' . $e->getMessage());
        }

        return $msg;
    }

    public function resolveCard(Message $message, User $resolvedBy, array $extraData = []): void
    {
        $updatedData = $message->card_data ?? [];
        if (!empty($extraData)) {
            $updatedData = array_merge($updatedData, $extraData);
        }

        $message->update([
            'card_resolved'    => true,
            'card_resolved_at' => now(),
            'card_resolved_by' => $resolvedBy->id,
            'card_data'        => $updatedData,
        ]);

        try {
            broadcast(new \App\Events\MessageSent($message));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on resolve card: ' . $e->getMessage());
        }
    }

    /**
     * Deduplicate action cards in this conversation to ensure there is only one per action.
     */
    public function deduplicateActionCards(Conversation $conversation): void
    {
        $actionGroups = [
            ['job_request', 'confirm_hire'],
            ['accept_or_reject'],
            ['cancel_hire'],
            ['flag_offline'],
            ['mark_complete'],
            ['worker_contact_reveal'],
            ['employer_contact_reveal'],
            ['unlock_request'],
        ];

        foreach ($actionGroups as $types) {
            $cards = $conversation->messages()
                ->where('message_type', 'action_card')
                ->whereIn('card_type', $types)
                ->orderBy('id', 'desc')
                ->get();

            if ($cards->count() > 1) {
                // Keep the latest card, delete earlier duplicate cards
                $cards->slice(1)->each(fn($dup) => $dup->delete());
            }
        }

        // Remove cancel_hire if the application was accepted or completed
        if ($conversation->application && in_array($conversation->application->status, ['accepted', 'completed'])) {
            $conversation->messages()
                ->where('card_type', 'cancel_hire')
                ->delete();
        }

        // If flag_offline has is_flagged = true, delete mark_complete so employer does not see "Mark Job as Complete"
        $isFlagged = $conversation->messages()
            ->where('card_type', 'flag_offline')
            ->where('card_data->is_flagged', true)
            ->exists();
        if ($isFlagged && $conversation->application?->status !== 'completed') {
            $conversation->messages()
                ->where('card_type', 'mark_complete')
                ->delete();
        }
    }

    /**
     * Synchronize hiring pipeline action cards to ensure they match current application status.
     * This guarantees that even if actions occurred outside of chat (e.g. from applicant screens),
     * the chat displays all corresponding action cards and confirmations.
     */
    public function syncApplicationCards(Conversation $conversation): void
    {
        $app = $conversation->application;
        if (!$app) return;

        // Clean up any duplicate action cards in this conversation
        $this->deduplicateActionCards($conversation);

        $user = auth()->user() ?? $conversation->employer;
        $status = $app->status;
        $price = $app->final_agreed_price ? (float) $app->final_agreed_price : null;

        // 1. If employer confirmed, accepted, or completed: ensure initial job_request / confirm_hire card is resolved with price
        if (in_array($status, ['employer_confirmed', 'accepted', 'completed']) && $price) {
            $unresolvedJobRequest = $conversation->messages()
                ->whereIn('card_type', ['job_request', 'confirm_hire'])
                ->where('card_resolved', false)
                ->first();
            if ($unresolvedJobRequest && $user) {
                $this->resolveCard($unresolvedJobRequest, $user, ['price' => $price, 'final_agreed_price' => $price]);
            }
        }

        // 2. If status is employer_confirmed: ensure accept_or_reject and cancel_hire cards exist
        if ($status === 'employer_confirmed' && $price) {
            $hasAcceptCard = $conversation->messages()->where('card_type', 'accept_or_reject')->exists();
            if (!$hasAcceptCard) {
                $this->insertActionCard($conversation, 'accept_or_reject', [
                    'application_id'     => $app->id,
                    'price'              => $price,
                    'final_agreed_price' => $price,
                ]);
            }
            $hasCancelCard = $conversation->messages()->where('card_type', 'cancel_hire')->exists();
            if (!$hasCancelCard) {
                $this->insertActionCard($conversation, 'cancel_hire', [
                    'application_id'     => $app->id,
                    'price'              => $price,
                ]);
            }
        }

        // 3. If status is accepted: ensure accept_or_reject is resolved, and active job cards exist
        if ($status === 'accepted') {
            $unresolvedAccept = $conversation->messages()
                ->where('card_type', 'accept_or_reject')
                ->where('card_resolved', false)
                ->first();
            if ($unresolvedAccept && $user) {
                $this->resolveCard($unresolvedAccept, $user, ['price' => $price, 'final_agreed_price' => $price]);
            } elseif (!$conversation->messages()->where('card_type', 'accept_or_reject')->exists() && $price) {
                $msg = $this->insertActionCard($conversation, 'accept_or_reject', [
                    'application_id'     => $app->id,
                    'price'              => $price,
                    'final_agreed_price' => $price,
                ]);
                if ($user) $this->resolveCard($msg, $user, ['price' => $price, 'final_agreed_price' => $price]);
            }

            // Ensure active job cards exist (only insert mark_complete if worker hasn't already flagged work complete)
            $isFlaggedOffline = $conversation->messages()
                ->where('card_type', 'flag_offline')
                ->where('card_data->is_flagged', true)
                ->exists();

            if (!$isFlaggedOffline) {
                $hasMarkComplete = $conversation->messages()->where('card_type', 'mark_complete')->exists();
                if (!$hasMarkComplete) {
                    $this->insertActionCard($conversation, 'mark_complete', [
                        'application_id'     => $app->id,
                        'job_id'             => $app->job_post_id,
                        'job_title'          => (string) ($app->job->title ?? 'Job'),
                        'worker_name'        => (string) ($app->worker->name ?? 'Worker'),
                        'employer_name'      => (string) ($app->job->employer?->name ?? 'Employer'),
                        'final_agreed_price' => $price,
                    ]);
                }
            } else {
                $conversation->messages()->where('card_type', 'mark_complete')->delete();
            }
            $hasFlagOffline = $conversation->messages()->where('card_type', 'flag_offline')->exists();
            if (!$hasFlagOffline) {
                $this->insertActionCard($conversation, 'flag_offline', [
                    'application_id'     => $app->id,
                    'job_id'             => $app->job_post_id,
                    'job_title'          => (string) ($app->job->title ?? 'Job'),
                    'worker_name'        => (string) ($app->worker->name ?? 'Worker'),
                    'employer_name'      => (string) ($app->job->employer?->name ?? 'Employer'),
                    'is_flagged'         => false,
                    'final_agreed_price' => $price,
                ]);
            }
            $hasContactReveal = $conversation->messages()->where('card_type', 'worker_contact_reveal')->exists();
            if (!$hasContactReveal && $app->worker) {
                $this->insertActionCard($conversation, 'worker_contact_reveal', [
                    'worker_id'   => $app->worker_id,
                    'worker_name' => $app->worker->name,
                    'phone'       => $app->worker->phone,
                ]);
            }
        }

        // 4. If status is completed: ensure mark_complete and flag_offline are resolved
        if ($status === 'completed') {
            $openCards = $conversation->messages()
                ->whereIn('card_type', ['mark_complete', 'flag_offline'])
                ->where('card_resolved', false)
                ->get();
            if ($user) {
                foreach ($openCards as $card) {
                    $this->resolveCard($card, $user);
                }
            }
        }
    }

    public function lockConversation(Conversation $conversation, string $systemMessage): void
    {
        $this->insertSystemMessage($conversation, $systemMessage);
        $conversation->update(['status' => 'locked']);

        try {
            broadcast(new \App\Events\ConversationUpdated($conversation));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast failed on lockConversation: ' . $e->getMessage());
        }
    }

    public function notifyRecipient(Conversation $conversation, Message $message, User $sender, User $recipient): void
    {
        $preview = $message->message_type === 'image' ? '📷 Image' : substr($message->body ?? '', 0, 80);
        $this->pushService->sendMessageNotification($recipient, $sender->name, $preview, $conversation->id);
    }

    private function touchConversation(Conversation $conversation, string $preview): void
    {
        $conversation->update([
            'last_message_at'      => now(),
            'last_message_preview' => substr($preview, 0, 100),
        ]);
    }
}
