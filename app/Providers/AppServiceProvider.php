<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\DB;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Prohibit destructive commands (migrate:fresh, db:wipe, etc.) on the live PostgreSQL/Supabase database
        DB::prohibitDestructiveCommands(config('database.default') === 'pgsql');

        \Illuminate\Support\Facades\Validator::extend('no_profanity', function ($attribute, $value, $parameters, $validator) {
            if (!is_string($value)) {
                return true;
            }

            $bannedWords = \Illuminate\Support\Facades\Cache::remember('profanity_words_list', 3600, function () {
                try {
                    return \App\Models\ProfanityWord::where('action', '!=', 'flag')->pluck('word')->toArray();
                } catch (\Exception $e) {
                    return [
                        'fuck', 'shit', 'asshole', 'bitch', 'cunt', 'dick', 'pussy', 'bastard',
                        'putangina', 'tangina', 'puta', 'kupal', 'salsal', 'kantot', 'iyot',
                        'pekpek', 'titi', 'puke', 'bayag'
                    ];
                }
            });

            foreach ($bannedWords as $word) {
                if (preg_match('/\b' . preg_quote($word, '/') . '\b/iu', $value)) {
                    return false;
                }
            }

            return true;
        }, 'The :attribute contains inappropriate language.');

        \App\Models\Report::created(function (\App\Models\Report $report) {
            \App\Services\AdminWebPushService::sendToAdmins(
                'New Report Filed',
                "Report #{$report->id} ({$report->reason}) requires moderation review.",
                '/dashboard/moderation',
                "report-{$report->id}"
            );
        });

        \App\Models\SupportTicket::created(function (\App\Models\SupportTicket $ticket) {
            \App\Services\AdminWebPushService::sendToAdmins(
                'New Support Ticket',
                "Ticket #{$ticket->id}: {$ticket->subject}",
                '/dashboard/support',
                "ticket-{$ticket->id}"
            );
        });

        \App\Models\User::updated(function (\App\Models\User $user) {
            if ($user->wasChanged('registration_status') && $user->registration_status === 'pending_review') {
                \App\Services\AdminWebPushService::sendToAdmins(
                    'ID Verification Pending',
                    "{$user->name} submitted documents for verification.",
                    '/dashboard/verifications',
                    "verify-{$user->id}"
                );
            }
        });
    }
}

