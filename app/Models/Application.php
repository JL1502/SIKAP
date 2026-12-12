<?php

namespace App\Models;


use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Application extends Model
{
    use HasFactory, SoftDeletes;

    

    protected $fillable = [
        'job_post_id',
        'worker_id',
        'cover_note',
        'status',
        'shortlisted_at',
        'references_revealed',
        'contact_revealed',
        'slot_locked_at',
        'employer_confirmed_at',
        'applied_at',
        'responded_at',
        'slots_filled_notified_at',
        'final_agreed_price'
    ];

    protected $casts = [
        'references_revealed' => 'boolean',
        'contact_revealed' => 'boolean',
        'shortlisted_at' => 'datetime',
        'slot_locked_at' => 'datetime',
        'employer_confirmed_at' => 'datetime',
        'applied_at' => 'datetime',
        'responded_at' => 'datetime',
        'slots_filled_notified_at' => 'datetime',
        'final_agreed_price' => 'decimal:2'
    ];

    protected $appends = [
        'completed_at',
    ];

    public function getCompletedAtAttribute(): ?string
    {
        if ($this->status !== 'completed') {
            return null;
        }
        if ($this->relationLoaded('job') && $this->job && $this->job->rating_window_expires_at) {
            return $this->job->rating_window_expires_at->copy()->subDays(7)->toISOString();
        }
        return $this->updated_at?->toISOString();
    }

    protected static function booted()
    {
        static::saved(function (Application $application) {
            $application->syncJobPostSlots();
        });

        static::deleted(function (Application $application) {
            $application->syncJobPostSlots();
        });
    }

    public function syncJobPostSlots(): void
    {
        if ($this->job_post_id) {
            $job = JobPost::find($this->job_post_id);
            $job?->syncSlotCounts();
        }
    }

    public function job()
    {
        return $this->belongsTo(JobPost::class, 'job_post_id')->withTrashed();
    }

    public function worker()
    {
        return $this->belongsTo(User::class, 'worker_id')->withTrashed();
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function conversation()
    {
        return $this->hasOne(\App\Models\Conversation::class);
    }
}
