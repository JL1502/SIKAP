<?php

/**
 * ============================================================================
 * 2-Tier Bilingual Profanity & Content Moderation Service (ProfanityService.php)
 * ============================================================================
 *
 * (a) Purpose in the SIKAP Architecture:
 *     Provides centralized, cached bilingual (English, Tagalog, and local Sorsogon
 *     vernacular) profanity detection and automated moderation reporting across
 *     job posts, applications, reviews, chat messages, and support tickets.
 *
 * (b) Key Business Rules Enforced — 2-Tier Profanity Filter (`block` vs. `flag`):
 *     - Tier 1 (`block` — Hard Rejection): Severe slurs and explicit profanity
 *       return `['action' => 'block', 'word' => ...]` immediately. When paired with
 *       the custom `no_profanity` validator in `AppServiceProvider`, the HTTP request
 *       is rejected with HTTP 422 before any database write occurs.
 *     - Tier 2 (`flag` — Context Review & Auto-Moderation Report): Words that may be
 *       offensive in some contexts but benign in blue-collar job descriptions (e.g.,
 *       tools, chemicals, or mild expressions) are permitted to save so legitimate
 *       users are not blocked. However, `createFlagReport()` automatically creates a
 *       system-generated `Report` (`type = 'flagged_content'`, `reporter_id = null`)
 *       and increments the live Admin SSE notification counter (`admin_pending_reports_count`).
 *     - Severity Precedence: If a text contains both a `flag` word and a `block` word,
 *       the scanner continues until it finds a `block` word so the highest severity wins.
 *     - Resilient Caching: Caches the dictionary (`profanity_words_list_v2`) for 1 hour
 *       (3600s) and falls back to a built-in bilingual block list if the DB is unreachable.
 *
 * (c) Data Flow:
 *     Input Text -> `ProfanityService::check()` -> Regex Word-Boundary Scan (`/\b...\b/iu`)
 *     against Cached `ProfanityWord` Dictionary -> Returns `block` | `flag` | `null`
 *     -> On `flag`: `createFlagReport()` -> `Report` Model + Admin Cache Stream + `ActivityLog`.
 * ============================================================================
 */

namespace App\Services;

use App\Models\ProfanityWord;
use App\Models\Report;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class ProfanityService
{
    /**
     * Check $text against the profanity word list.
     *
     * Returns null if the text is clean.
     * Returns ['action' => 'block'|'flag', 'word' => $matchedWord] on a match.
     * When multiple words match, returns the highest-severity one (block > flag).
     */
    public static function check(string $text): ?array
    {
        $words = self::getWordList();

        $flagMatch = null;

        foreach ($words as $entry) {
            if (preg_match('/\b' . preg_quote($entry['word'], '/') . '\b/iu', $text)) {
                if ($entry['action'] === 'block') {
                    // Hard block: return immediately — highest severity wins
                    return ['action' => 'block', 'word' => $entry['word']];
                }
                // Flag: record first match but keep scanning for a block-tier word
                if ($flagMatch === null) {
                    $flagMatch = ['action' => 'flag', 'word' => $entry['word']];
                }
            }
        }

        return $flagMatch;
    }

    /**
     * Auto-create a system-generated moderation Report for flag-tier content.
     * The report surfaces in the Moderation page just like a user-filed report.
     *
     * @param Model  $model        The saved model (Review, Application, SupportTicket, Report)
     * @param string $matchedWord  The flag-tier word that triggered this
     * @param string $excerpt      A short excerpt of the content (for context in the report description)
     */
    public static function createFlagReport(Model $model, string $matchedWord, string $excerpt): void
    {
        // Map Eloquent model class to the string type stored in reports.reportable_type
        $typeMap = [
            \App\Models\Review::class        => 'review',
            \App\Models\Application::class   => 'application',
            \App\Models\SupportTicket::class => 'support_ticket',
            \App\Models\Report::class        => 'report',
            \App\Models\Message::class       => 'message',
            \App\Models\JobPost::class       => 'job_post',
            \App\Models\User::class          => 'user',
        ];

        $reportableType = $typeMap[get_class($model)] ?? class_basename($model);

        // Truncate excerpt to 200 chars for the description
        $safeExcerpt = mb_strlen($excerpt) > 200
            ? mb_substr($excerpt, 0, 197) . '...'
            : $excerpt;

        $sourceLabel = match ($reportableType) {
            'message' => 'Chat Message',
            'job_post' => 'Job Post',
            'review' => 'Review & Rating',
            'application' => 'Job Application',
            'user' => 'User Profile',
            default => ucwords(str_replace('_', ' ', $reportableType)),
        };

        $cleanDescription = "Flagged Term: \"{$matchedWord}\" • Source: {$sourceLabel} • Excerpt: \"{$safeExcerpt}\"";

        try {
            $report = Report::create([
                'reporter_id'    => null,   // null = system-generated auto-moderator
                'reportable_type'=> $reportableType,
                'reportable_id'  => $model->getKey(),
                'type'           => 'flagged_content',
                'description'    => $cleanDescription,
                'status'         => 'open',
            ]);

            // Trigger real-time admin notification stream
            Cache::increment('admin_pending_reports_count');
            Cache::put('admin_last_report_id', $report->id, now()->addDay());
            Cache::put('admin_last_report_at', now()->toIso8601String(), now()->addDay());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Auto-flag report failed: ' . $e->getMessage());
            return;
        }

        // Activity log is optional (admin_id may be NOT NULL in the schema)
        try {
            \App\Models\ActivityLog::create([
                'admin_id' => null,
                'action' => 'auto_flag_profanity',
                'description' => "Auto-flagged content for moderation: \"{$matchedWord}\" (Type: {$reportableType}).",
                'target_id' => $report->id,
                'target_type' => Report::class,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Auto-flag activity log skipped: ' . $e->getMessage());
        }
    }

    /**
     * Load the word list from cache.
     * Cache key matches the one used by AppServiceProvider (shared 1-hour TTL).
     * Returns array of ['word' => string, 'action' => 'block'|'flag'].
     */
    private static function getWordList(): array
    {
        return Cache::remember('profanity_words_list_v2', 3600, function () {
            try {
                return ProfanityWord::select('word', 'action')->get()
                    ->map(fn($w) => ['word' => $w->word, 'action' => $w->action])
                    ->toArray();
            } catch (\Exception $e) {
                // Fallback: treat the hardcoded block-only list as block tier
                return array_map(fn($w) => ['word' => $w, 'action' => 'block'], [
                    'fuck', 'shit', 'asshole', 'bitch', 'cunt', 'dick', 'pussy', 'bastard',
                    'putangina', 'tangina', 'puta', 'kupal', 'salsal', 'kantot', 'iyot',
                    'pekpek', 'titi', 'puke', 'bayag',
                ]);
            }
        });
    }

    /**
     * Bust both cache keys so the next request re-fetches from DB.
     * Call after any add/update/delete on profanity_words.
     */
    public static function clearCache(): void
    {
        Cache::forget('profanity_words_list');    // used by AppServiceProvider no_profanity validator
        Cache::forget('profanity_words_list_v2'); // used by ProfanityService::check()
    }
}
