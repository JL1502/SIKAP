<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TranslationService
{
    /**
     * Translate text to target language (default 'tl' for Tagalog/Filipino).
     * Automatically caches successful translations for 30 days.
     */
    public static function translate(string $text, string $targetLang = 'tl', string $sourceLang = 'auto'): string
    {
        $cleanText = trim($text);
        if (empty($cleanText)) {
            return $text;
        }

        // Cache key based on content hash and target language
        $cacheKey = 'sikap_trans_' . md5($cleanText . '_' . $targetLang);

        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if (!empty($cached) && $cached !== $cleanText) {
                return $cached;
            }
        }

        $translated = null;

        // 1. First attempt: Google Gemini if API key is active
        $geminiResult = self::translateWithGemini($cleanText, $targetLang);
        if (!empty($geminiResult) && $geminiResult !== $cleanText) {
            $translated = $geminiResult;
        }

        // 2. Reliable Fallback: Google Translate client
        if (!$translated) {
            $googleResult = self::translateWithGoogle($cleanText, $targetLang);
            if (!empty($googleResult) && $googleResult !== $cleanText) {
                $translated = $googleResult;
            }
        }

        // 3. Fallback to original text if both fail
        if (!$translated) {
            return $cleanText;
        }

        // 4. Polish the translation so it feels natural and colloquial for local Filipino labor
        if ($targetLang === 'tl') {
            $translated = self::polishFilipinoTradeTerms($translated);
        }

        // Cache the polished translation for 30 days
        Cache::put($cacheKey, $translated, now()->addDays(30));

        return $translated;
    }

    /**
     * Translate using Google Gemini API with few-shot context tailored for informal labor in the Philippines.
     */
    protected static function translateWithGemini(string $text, string $targetLang): ?string
    {
        $apiKey = config('services.gemini.key');
        if (!$apiKey) {
            return null;
        }

        $prompt = "You are a friendly, natural Filipino translator for SIKAP, a community blue-collar job and labor platform in Sorsogon, Philippines.
Your goal is to translate job postings, requirements, and messages into natural, conversational, everyday Filipino/Tagalog as spoken by local workers and employers.

CRITICAL RULES:
1. Avoid robotic, textbook, or overly formal Tagalog (e.g., do NOT translate 'residential painter' as 'pintor ng tirahan' — use 'pintor ng bahay' or 'residential painter').
2. Keep familiar English loanwords where natural in the trades (e.g., 'grinder', 'drill', 'tiles', 'welding', 'overtime', 'per day / arawan').
3. Use common trade vocabulary:
   - 'daily rate' / 'per day' -> 'arawan' or 'kada araw'
   - 'project-based' / 'contract' -> 'pakyawan' or 'kontrata'
   - 'bring your own tools' -> 'magdala ng sariling gamit'
   - 'helper/laborer' -> 'piyon / katulong sa trabaho'
   - 'home repair' -> 'pag-aayos o kumpuni ng bahay'
4. Return ONLY the direct translated text. Do NOT include quotes, explanations, or notes.

Text to translate:
{$text}";

        // Try modern Gemini models
        $models = ['gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-flash-latest'];

        foreach ($models as $model) {
            try {
                $response = Http::timeout(4)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                    [
                        'contents' => [
                            ['parts' => [['text' => $prompt]]]
                        ]
                    ]
                );

                if ($response->successful()) {
                    $json = $response->json();
                    $candidate = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;
                    if ($candidate && trim($candidate) !== '') {
                        return trim($candidate);
                    }
                } elseif ($response->status() === 401 || $response->status() === 403) {
                    // Invalid key or billing disabled — skip further Gemini model retries immediately
                    break;
                }
            } catch (\Throwable $e) {
                // Continue to next model or fallback
            }
        }

        return null;
    }

    /**
     * Fallback translation using Google Translate endpoint with browser User-Agent.
     */
    protected static function translateWithGoogle(string $text, string $targetLang): ?string
    {
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36'
        ];

        // 1. Try clients5 dictionary endpoint
        try {
            $url = "https://clients5.google.com/translate_a/t?client=dict-chrome-ex&sl=auto&tl=" . urlencode($targetLang) . "&q=" . urlencode($text);
            $response = Http::withHeaders($headers)->timeout(4)->get($url);

            if ($response->successful()) {
                $data = $response->json();
                if (is_array($data) && isset($data[0][0]) && is_string($data[0][0])) {
                    return trim($data[0][0]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning("clients5 translation error: " . $e->getMessage());
        }

        // 2. Try GTX public endpoint
        try {
            $url = "https://translate.googleapis.com/translate_a/single?client=gtx&sl=auto&tl=" . urlencode($targetLang) . "&dt=t&q=" . urlencode($text);
            $response = Http::withHeaders($headers)->timeout(4)->get($url);

            if ($response->successful()) {
                $data = $response->json();
                if (is_array($data) && isset($data[0]) && is_array($data[0])) {
                    $translated = '';
                    foreach ($data[0] as $segment) {
                        if (isset($segment[0])) {
                            $translated .= $segment[0];
                        }
                    }
                    if (trim($translated) !== '') {
                        return trim($translated);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning("GTX translation error: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Polish raw machine translations to replace stiff or literal terms
     * with authentic, colloquial Filipino trade and labor vocabulary.
     */
    public static function polishFilipinoTradeTerms(string $text): string
    {
        $replacements = [
            // Stiff phrases -> Natural Filipino phrases
            '/\bmga pintor ng tirahan\b/ui'     => 'mga pintor ng bahay',
            '/\bpintor ng tirahan\b/ui'         => 'pintor ng bahay',
            '/\bpag-aayos ng tirahan\b/ui'      => 'pag-aayos ng bahay',
            '/\bpagkumpuni ng tirahan\b/ui'     => 'kumpuni ng bahay',
            '/\bsariling mga tool\b/ui'         => 'sariling gamit',
            '/\bmga tool\b/ui'                  => 'mga gamit',
            '/\bbawat araw\b/ui'                => 'kada araw (arawan)',
            '/\bbawat linggo\b/ui'              => 'kada linggo',
            '/\bbawat buwan\b/ui'               => 'kada buwan',
            '/\bkabayaran:/ui'                  => 'Sahod:',
            '/\bkabayaran\b/ui'                 => 'sahod / bayad',
            '/\bmanggagawa sa konstruksiyon\b/ui'=> 'piyon / construction worker',
            '/\blaborer\b/ui'                   => 'piyon / trabahador',
            '/\bkinakailangan ang kasanayan\b/ui'=> 'kailangan may karanasan',
            '/\bbuong oras\b/ui'                => 'buong araw (full-time)',
            '/\bkalahating oras\b/ui'           => 'kalahating araw (part-time)',
            '/\bmagdala ng iyong sariling\b/ui' => 'magdala ng sariling',
            '/\bdalhin ang iyong sariling\b/ui' => 'magdala ng sariling',
            '/\bmga kinakailangan:\b/ui'        => 'Mga kailangan:',
            '/\bresponsibilidad:\b/ui'          => 'Mga gawain:',
            '/\bdeskripsyon:\b/ui'              => 'Deskripsyon:',
        ];

        return preg_replace(array_keys($replacements), array_values($replacements), $text);
    }
}
