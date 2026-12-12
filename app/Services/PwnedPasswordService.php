<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PwnedPasswordService
{
    /**
     * Check if a password appears in known data breaches via HaveIBeenPwned API (k-anonymity).
     * Returns true if breached, false if safe.
     */
    public function isBreached(string $password): bool
    {
        try {
            $sha1 = strtoupper(sha1($password));
            $prefix = substr($sha1, 0, 5);
            $suffix = substr($sha1, 5);

            $response = Http::timeout(4)
                ->withHeaders(['User-Agent' => 'SIKAP-Security-Validator'])
                ->get("https://api.pwnedpasswords.com/range/{$prefix}");

            if (!$response->successful()) {
                // If API is down or throttled, fail open to avoid locking users out
                Log::warning('HaveIBeenPwned API unreachable. Skipping breach check.');
                return false;
            }

            $lines = explode("\n", $response->body());
            foreach ($lines as $line) {
                $parts = explode(':', trim($line));
                if (count($parts) === 2 && strtoupper($parts[0]) === $suffix) {
                    $count = (int) $parts[1];
                    if ($count > 0) {
                        return true;
                    }
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('Error checking pwned password: ' . $e->getMessage());
            return false;
        }
    }
}
