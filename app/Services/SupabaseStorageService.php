<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Http\UploadedFile;

class SupabaseStorageService
{
    protected $client;
    protected $url;
    protected $storageUrl;
    protected $serviceRoleKey;
    protected $bucket;

    protected static array $memoryCache = [];

    public function __construct()
    {
        $this->client = new Client([
            'timeout' => 3.0,
            'connect_timeout' => 2.0,
        ]);
        $this->url = config('services.supabase.url');
        $this->serviceRoleKey = config('services.supabase.service_role_key');
        $this->bucket = config('services.supabase.bucket', 'government-ids');
        
        // Extract Supabase project URL from REST URL and trim trailing slashes
        $this->storageUrl = rtrim(str_replace('/rest/v1', '', $this->url), '/');
    }

    public function upload(UploadedFile $file, string $path, ?string $bucketName = null): string
    {
        $bucket = $bucketName ?: $this->bucket;
        $storageUrl = "{$this->storageUrl}/storage/v1/object/{$bucket}/{$path}";
        $mime = $this->resolveMimeType($file, $path);
        
        try {
            $response = $this->client->post($storageUrl, [
                'headers' => [
                    'Authorization' => "Bearer {$this->serviceRoleKey}",
                    'Content-Type' => $mime,
                    'x-upsert' => 'true',
                    'apikey' => $this->serviceRoleKey,
                ],
                'body' => fopen($file->getRealPath(), 'r')
            ]);
        } catch (\Throwable $e) {
            // Fallback to PUT in case object already exists or server expects PUT
            $response = $this->client->put($storageUrl, [
                'headers' => [
                    'Authorization' => "Bearer {$this->serviceRoleKey}",
                    'Content-Type' => $mime,
                    'x-upsert' => 'true',
                    'apikey' => $this->serviceRoleKey,
                ],
                'body' => fopen($file->getRealPath(), 'r')
            ]);
        }

        return "{$this->storageUrl}/storage/v1/object/public/{$bucket}/{$path}";
    }

    /**
     * Resolve the appropriate MIME type for Supabase Storage.
     * Prevents Supabase 415/400 errors when PHP finfo detects 'text/plain' or 'application/octet-stream'
     * on mobile uploads.
     */
    protected function resolveMimeType(UploadedFile $file, string $path): string
    {
        $mimeMap = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'jfif' => 'image/jpeg',
            'pdf'  => 'application/pdf',
            'mp4'  => 'video/mp4',
            'mov'  => 'video/quicktime',
            'avi'  => 'video/x-msvideo',
            'webm' => 'video/webm',
        ];

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: ($file->getClientOriginalExtension() ?: 'jpg'));

        $detectedMime = $file->getMimeType();
        $clientMime = $file->getClientMimeType();

        // 1. If detected MIME is valid and not generic text/plain, octet-stream, or empty
        if (!empty($detectedMime) && !in_array($detectedMime, ['text/plain', 'application/octet-stream', 'inode/x-empty'])) {
            return $detectedMime;
        }

        // 2. Try client-provided MIME if valid
        if (!empty($clientMime) && !in_array($clientMime, ['text/plain', 'application/octet-stream', 'inode/x-empty'])) {
            return $clientMime;
        }

        // 3. Fallback to extension mapping
        if (isset($mimeMap[$ext])) {
            return $mimeMap[$ext];
        }

        return 'image/jpeg';
    }

    public function getSignedUrl(?string $path, int $expiresIn = 86400): ?string
    {
        if (!$path) {
            return null;
        }

        // If already signed, return immediately
        if (str_contains($path, '?token=') || str_contains($path, '&token=')) {
            return $path;
        }

        // If it is a full public URL, extract the relative path
        $cleanPath = $path;
        if (filter_var($cleanPath, FILTER_VALIDATE_URL)) {
            $parts = explode("/object/public/{$this->bucket}/", $cleanPath);
            if (count($parts) < 2) {
                $parts = explode("/object/sign/{$this->bucket}/", $cleanPath);
            }
            if (count($parts) < 2) {
                $parts = explode("/object/{$this->bucket}/", $cleanPath);
            }
            if (count($parts) >= 2) {
                $cleanPath = explode('?', $parts[1])[0];
            } else {
                return $path;
            }
        }

        // Check in-memory and persistent cache first to avoid synchronous network roundtrips to Supabase
        $cacheKey = 'supabase_signed_url_' . md5($this->bucket . '_' . $cleanPath);
        if (isset(self::$memoryCache[$cacheKey])) {
            return self::$memoryCache[$cacheKey];
        }
        $cachedUrl = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if ($cachedUrl) {
            self::$memoryCache[$cacheKey] = $cachedUrl;
            return $cachedUrl;
        }

        $storageUrlSign = "{$this->storageUrl}/storage/v1/object/sign/{$this->bucket}/{$cleanPath}";
        
        try {
            $response = $this->client->post($storageUrlSign, [
                'headers' => [
                    'Authorization' => "Bearer {$this->serviceRoleKey}",
                    'apikey' => $this->serviceRoleKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'expiresIn' => $expiresIn
                ]
            ]);
            
            $data = json_decode($response->getBody(), true);
            if (isset($data['signedURL'])) {
                $signedUrl = $data['signedURL'];
                if (strpos($signedUrl, '/object/sign/') === 0) {
                    $signedUrl = '/storage/v1' . $signedUrl;
                }
                if (strpos($signedUrl, 'http') !== 0) {
                    $signedUrl = $this->storageUrl . $signedUrl;
                }

                // Cache for 23 hours (giving a 1-hour safe margin before expiration)
                $ttlSeconds = max(300, $expiresIn - 3600);
                self::$memoryCache[$cacheKey] = $signedUrl;
                \Illuminate\Support\Facades\Cache::put($cacheKey, $signedUrl, now()->addSeconds($ttlSeconds));

                return $signedUrl;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Failed to generate signed URL for path {$cleanPath}: " . $e->getMessage());
            // Cache fallback path briefly (15 minutes) so missing/seeded files do not trigger serial HTTP timeouts on every request
            self::$memoryCache[$cacheKey] = $path;
            \Illuminate\Support\Facades\Cache::put($cacheKey, $path, now()->addMinutes(15));
        }

        self::$memoryCache[$cacheKey] = $path;
        return $path;
    }
}
