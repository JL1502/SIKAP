<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'admin_role',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'last_login_ip',
        'last_login_at',
        'last_activity_at',
        'current_session_token',
        'phone',
        'date_of_birth',
        'emergency_contact_name',
        'emergency_contact_phone',
        'expo_push_token',
        'barangay',
        'municipality',
        'document_url',
        'document_back_url',
        'selfie_url',
        'business_documents',
        'verification_status',
        'registration_status',
        'verification_badge',
        'is_suspended',
        'rejection_reason',
        'reputation_score',
        'email_verified_at',
        'avatar_url',
        'has_worker_profile',
        'has_employer_profile',
        'push_notifications',
        'location_services',
        'suspended_until',
        'is_permanently_banned',
        'suspension_reason',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'current_session_token',
    ];

    protected $casts = [
        'verification_badge' => 'boolean',
        'is_suspended' => 'boolean',
        'is_permanently_banned' => 'boolean',
        'suspended_until' => 'datetime',
        'email_verified_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
        'last_login_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'date_of_birth' => 'date',
        'business_documents' => 'array',
        'has_worker_profile' => 'boolean',
        'has_employer_profile' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleted(function (User $user) {
            // Auto-archive active jobs posted by this employer
            JobPost::where('employer_id', $user->id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->get()
                ->each(function ($job) {
                    $job->delete();
                });
        });
    }

    protected $appends = [
        'completed_jobs_count',
        'ratings_count',
        'member_since',
    ];

    public function getCompletedJobsCountAttribute(): int
    {
        if (array_key_exists('completed_jobs_count', $this->attributes)) {
            return (int) $this->attributes['completed_jobs_count'];
        }
        if ($this->relationLoaded('applications')) {
            return $this->applications->where('status', 'completed')->count();
        }
        return $this->applications()->where('status', 'completed')->count();
    }

    public function getRatingsCountAttribute(): int
    {
        if (array_key_exists('ratings_count', $this->attributes)) {
            return (int) $this->attributes['ratings_count'];
        }
        if (array_key_exists('reviews_received_count', $this->attributes) && (int) $this->attributes['reviews_received_count'] === 0) {
            return 0;
        }

        $role = $this->role ?? 'worker';
        $reviewerRole = $role === 'employer' ? 'worker' : 'employer';

        if ($this->relationLoaded('reviewsReceived')) {
            $count = $this->reviewsReceived->where('reviewer_role', $reviewerRole)->count();
            if ($count === 0 && $this->reviewsReceived->isNotEmpty()) {
                return $this->reviewsReceived->count();
            }
            return $count;
        }
        $count = $this->reviewsReceived()->where('reviewer_role', $reviewerRole)->count();
        if ($count === 0 && $this->reviewsReceived()->count() > 0) {
            return $this->reviewsReceived()->count();
        }
        return $count;
    }

    public function getIsSuspendedAttribute($value): bool
    {
        if (!$value) {
            return false;
        }

        if ($this->is_permanently_banned) {
            return true;
        }

        if ($this->suspended_until && now()->greaterThan($this->suspended_until)) {
            $this->updateQuietly([
                'is_suspended' => false,
                'suspended_until' => null,
                'suspension_reason' => null
            ]);
            return false;
        }

        return (bool) $value;
    }

    public function getReputationScoreAttribute($value)
    {
        if ($this->ratings_count === 0) {
            return null;
        }

        if ($this->role === 'employer') {
            $score = $this->employerProfile?->reputation_score;
            if ($score !== null && (float) $score > 0) return (float) $score;
        }

        if ($this->role === 'worker') {
            $score = $this->workerProfile?->reputation_score;
            if ($score !== null && (float) $score > 0) return (float) $score;
        }

        return ($value !== null && (float) $value > 0) ? (float) $value : null;
    }

    public function getMemberSinceAttribute(): string
    {
        return $this->created_at ? $this->created_at->format('M Y') : 'New';
    }

    public function getRegistrationStatus(): string
    {
        if (
            $this->registration_status === 'approved' &&
            $this->verification_status === 'pending' &&
            empty($this->document_url) &&
            $this->email_verified_at
        ) {
            return 'pending_id_upload';
        }

        if ($this->registration_status) {
            return $this->registration_status;
        }

        if ($this->verification_status === 'rejected') {
            return 'rejected';
        }

        if ($this->verification_status === 'approved') {
            return 'approved';
        }

        if (!$this->email_verified_at) {
            return 'pending_email_verification';
        }

        if (!$this->document_url) {
            return 'pending_id_upload';
        }

        return 'pending_review';
    }

    public function workerProfile()
    {
        return $this->hasOne(WorkerProfile::class);
    }

    public function employerProfile()
    {
        return $this->hasOne(EmployerProfile::class);
    }

    public function jobPosts()
    {
        return $this->hasMany(JobPost::class, 'employer_id');
    }

    public function applications()
    {
        return $this->hasMany(Application::class, 'worker_id');
    }

    public function referral()
    {
        return $this->hasOne(Referral::class, 'new_user_id');
    }

    public function reviewsGiven()
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    public function reviewsReceived()
    {
        return $this->hasMany(Review::class, 'reviewee_id');
    }

    public function emailOtps()
    {
        return $this->hasMany(EmailOtp::class);
    }

    public function blockedUsers()
    {
        return $this->hasMany(BlockedUser::class, 'blocker_id');
    }

    public function blockedByUsers()
    {
        return $this->hasMany(BlockedUser::class, 'blocked_id');
    }

    public function isBlocking($user): bool
    {
        $targetId = $user instanceof User ? $user->id : (int) $user;
        return $this->blockedUsers()->where('blocked_id', $targetId)->exists();
    }

    public function isBlockedBy($user): bool
    {
        $targetId = $user instanceof User ? $user->id : (int) $user;
        return $this->blockedByUsers()->where('blocker_id', $targetId)->exists();
    }

    /**
     * When true, bulk table endpoints skip synchronous Supabase Storage signing
     * for KYC document columns while preserving raw non-null paths for boolean presence checks.
     */
    public static bool $deferDocumentSigning = false;

    public function getAvatarUrlAttribute($value)
    {
        if (!$value) {
            return null;
        }

        if (self::$deferDocumentSigning) {
            return $value;
        }

        if (str_contains($value, '/storage/v1/object/')) {
            return app(\App\Services\SupabaseStorageService::class)->getSignedUrl($value);
        }

        return $value;
    }

    public function getDocumentUrlAttribute($value)
    {
        if (!$value) {
            return null;
        }

        if (self::$deferDocumentSigning) {
            return $value;
        }

        if (str_contains($value, '/storage/v1/object/')) {
            return app(\App\Services\SupabaseStorageService::class)->getSignedUrl($value);
        }

        return $value;
    }

    public function getDocumentBackUrlAttribute($value)
    {
        if (!$value) {
            return null;
        }

        if (self::$deferDocumentSigning) {
            return $value;
        }

        if (str_contains($value, '/storage/v1/object/')) {
            return app(\App\Services\SupabaseStorageService::class)->getSignedUrl($value);
        }

        return $value;
    }

    public function getSelfieUrlAttribute($value)
    {
        if (!$value) {
            return null;
        }

        if (self::$deferDocumentSigning) {
            return $value;
        }

        if (str_contains($value, '/storage/v1/object/')) {
            return app(\App\Services\SupabaseStorageService::class)->getSignedUrl($value);
        }

        return $value;
    }

    public function getBusinessDocumentsAttribute($value)
    {
        if (!$value) {
            return null;
        }

        $docs = is_array($value) ? $value : json_decode($value, true);
        if (self::$deferDocumentSigning) {
            return is_array($docs) ? $docs : $value;
        }

        if (is_array($docs)) {
            $service = app(\App\Services\SupabaseStorageService::class);
            return array_map(function ($doc) use ($service) {
                if (is_string($doc) && str_contains($doc, '/storage/v1/object/')) {
                    return $service->getSignedUrl($doc);
                }
                return $doc;
            }, $docs);
        }

        return $value;
    }
}
