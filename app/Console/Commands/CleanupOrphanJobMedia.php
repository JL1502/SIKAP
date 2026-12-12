<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use GuzzleHttp\Client;
use Carbon\Carbon;

class CleanupOrphanJobMedia extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'job-posts:cleanup-media {--retention-days=14 : Days to retain media after job is completed, archived, or deleted}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Keep media on active job posts and revoke/purge photos & videos from Supabase after completed/archived jobs pass the retention window';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $retentionDays = max(1, (int) $this->option('retention-days'));
        $cutoff = Carbon::now()->subDays($retentionDays);

        $this->info("Starting job media lifecycle & orphan cleanup (retention: {$retentionDays} days after completion/archival)...");
        Log::info('Job media lifecycle cleanup started.', ['retention_days' => $retentionDays]);

        $url = config('services.supabase.url');
        $serviceRoleKey = config('services.supabase.service_role_key');
        $bucket = 'job-posts';

        if (!$url || !$serviceRoleKey) {
            $this->error('Supabase credentials not configured.');
            return 1;
        }

        $storageUrl = rtrim(str_replace('/rest/v1', '', $url), '/');
        $client = new Client(['http_errors' => false]);

        // 1. Revoke media references on jobs that have been completed, archived, cancelled, or soft-deleted beyond the retention period
        $expiredTerminalJobs = DB::table('job_posts')
            ->where(function ($q) use ($cutoff) {
                $q->where(function ($sub) use ($cutoff) {
                    $sub->whereIn('status', ['completed', 'archived', 'cancelled'])
                        ->where('updated_at', '<=', $cutoff);
                })->orWhere(function ($sub) use ($cutoff) {
                    $sub->whereNotNull('deleted_at')
                        ->where('deleted_at', '<=', $cutoff);
                });
            })
            ->where(function ($q) {
                $q->whereNotNull('photos')
                  ->orWhereNotNull('video_url');
            })
            ->get();

        $revokedPaths = [];
        $revokedJobIds = [];

        foreach ($expiredTerminalJobs as $job) {
            $hasMedia = false;
            if ($job->photos) {
                $photos = json_decode($job->photos, true);
                if (is_array($photos) && count($photos) > 0) {
                    $hasMedia = true;
                    foreach ($photos as $photoUrl) {
                        $path = $this->extractRelativePath($photoUrl, $bucket);
                        if ($path) {
                            $revokedPaths[$path] = true;
                        }
                    }
                }
            }
            if (!empty($job->video_url)) {
                $hasMedia = true;
                $path = $this->extractRelativePath($job->video_url, $bucket);
                if ($path) {
                    $revokedPaths[$path] = true;
                }
            }

            if ($hasMedia) {
                $revokedJobIds[] = $job->id;
            }
        }

        if (!empty($revokedJobIds)) {
            DB::table('job_posts')
                ->whereIn('id', $revokedJobIds)
                ->update([
                    'photos' => json_encode([]),
                    'video_url' => null,
                ]);
            $this->info('Revoked expired media references on ' . count($revokedJobIds) . ' completed/archived job post(s).');
            Log::info('Revoked media on expired completed/archived job posts', ['job_ids' => $revokedJobIds]);
        }

        // 2. Fetch all files from Supabase storage bucket under 'job_posts/' prefix
        try {
            $response = $client->post("{$storageUrl}/storage/v1/object/list/{$bucket}", [
                'headers' => [
                    'Authorization' => "Bearer {$serviceRoleKey}",
                    'apikey' => $serviceRoleKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'prefix' => 'job_posts/',
                    'limit' => 1000,
                    'sortBy' => ['column' => 'created_at', 'order' => 'asc']
                ]
            ]);

            $files = json_decode($response->getBody(), true) ?: [];
        } catch (\Exception $e) {
            $this->error('Failed to list files from Supabase: ' . $e->getMessage());
            Log::error('Orphan cleanup list files failed', ['error' => $e->getMessage()]);
            return 1;
        }

        if (empty($files)) {
            $this->info('No files found in storage.');
            return 0;
        }

        // 3. Collect all still-retained media paths from the database
        // (All active/open/in-progress jobs + recently completed/archived jobs within retention window)
        $activeMedia = [];
        $jobPosts = DB::table('job_posts')->whereNull('deleted_at')->get();

        foreach ($jobPosts as $post) {
            if ($post->photos) {
                $photos = json_decode($post->photos, true);
                if (is_array($photos)) {
                    foreach ($photos as $photoUrl) {
                        $path = $this->extractRelativePath($photoUrl, $bucket);
                        if ($path) {
                            $activeMedia[$path] = true;
                        }
                    }
                }
            }

            if ($post->video_url) {
                $path = $this->extractRelativePath($post->video_url, $bucket);
                if ($path) {
                    $activeMedia[$path] = true;
                }
            }
        }

        // 4. Identify files in Supabase to delete:
        //    - Explicitly revoked from expired completed/archived jobs, OR
        //    - Unreferenced orphan uploads older than 24 hours
        $toDelete = [];
        $now = Carbon::now();

        foreach ($files as $file) {
            $fileName = $file['name'] ?? null;
            if (!$fileName) continue;

            $fullPath = 'job_posts/' . $fileName;

            // Keep if referenced by an active or within-retention job post
            if (isset($activeMedia[$fullPath])) {
                continue;
            }

            $createdAt = isset($file['created_at']) ? Carbon::parse($file['created_at']) : null;
            if (isset($revokedPaths[$fullPath]) || ($createdAt && $createdAt->diffInHours($now) >= 24)) {
                $toDelete[] = $fullPath;
            }
        }

        if (empty($toDelete)) {
            $this->info('No orphan or expired media files found in storage to delete.');
            return 0;
        }

        $this->info('Found ' . count($toDelete) . ' expired/orphan media file(s). Deleting from Supabase...');
        Log::info('Purging expired/orphan job media files', ['count' => count($toDelete), 'files' => $toDelete]);

        // 5. Perform batch delete from Supabase storage
        try {
            $client->delete("{$storageUrl}/storage/v1/object/{$bucket}", [
                'headers' => [
                    'Authorization' => "Bearer {$serviceRoleKey}",
                    'apikey' => $serviceRoleKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'prefixes' => $toDelete
                ]
            ]);

            $this->info('Successfully deleted expired/orphan media files from Supabase.');
            Log::info('Expired/orphan media files successfully purged.');
            return 0;
        } catch (\Exception $e) {
            $this->error('Failed to delete orphan files: ' . $e->getMessage());
            Log::error('Orphan cleanup delete files failed', ['error' => $e->getMessage()]);
            return 1;
        }
    }

    /**
     * Extracts relative path inside the bucket from a full Supabase URL.
     */
    private function extractRelativePath(?string $url, string $bucket): ?string
    {
        if (!$url) return null;

        $marker = "/object/public/{$bucket}/";
        $pos = strpos($url, $marker);
        if ($pos !== false) {
            return substr($url, $pos + strlen($marker));
        }

        $markerPrivate = "/object/{$bucket}/";
        $posPrivate = strpos($url, $markerPrivate);
        if ($posPrivate !== false) {
            return substr($url, $posPrivate + strlen($markerPrivate));
        }

        return null;
    }
}
