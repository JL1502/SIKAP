<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JobPost extends Model
{
    use HasFactory, SoftDeletes;

    

    protected $fillable = [
        'employer_id',
        'reference_number',
        'title',
        'description',
        'tools_required',
        'category',
        'categories',
        'barangay',
        'municipality',
        'exact_location',
        'duration_type',
        'duration',
        'duration_unit',
        'schedule_date',
        'compensation',
        'rate_unit',
        'slots',
        'accepted_count',
        'status',
        'is_urgent',
        'rating_window_expires_at',
        'photos',
        'video_url'
    ];

    protected $casts = [
        'is_urgent' => 'boolean',
        'rating_window_expires_at' => 'datetime',
        'deleted_at' => 'datetime',
        'schedule_date' => 'datetime',
        'compensation' => 'decimal:2',
        'categories' => 'array',
        'photos' => 'array'
    ];

    protected $appends = [
        'filled_slots',
        'remaining_slots',
        'normalized_hourly_wage',
        'completed_at',
    ];

    protected static function booted(): void
    {
        static::saved(function () {
            \App\Services\AnalyticsService::clearCache();
            try {
                \Illuminate\Support\Facades\DB::table('ai_insights')->truncate();
            } catch (\Throwable $e) {}
        });

        static::deleted(function () {
            \App\Services\AnalyticsService::clearCache();
            try {
                \Illuminate\Support\Facades\DB::table('ai_insights')->truncate();
            } catch (\Throwable $e) {}
        });

        static::restored(function () {
            \App\Services\AnalyticsService::clearCache();
            try {
                \Illuminate\Support\Facades\DB::table('ai_insights')->truncate();
            } catch (\Throwable $e) {}
        });
    }

    public function getFilledSlotsAttribute(): int
    {
        if (array_key_exists('active_applications_count', $this->attributes)) {
            $activeCount = (int) $this->attributes['active_applications_count'];
        } elseif ($this->relationLoaded('applications')) {
            $activeCount = $this->applications->whereIn('status', ['employer_confirmed', 'accepted', 'completed'])->count();
        } else {
            $activeCount = $this->applications()->whereIn('status', ['employer_confirmed', 'accepted', 'completed'])->count();
        }
        return max((int) $this->accepted_count, $activeCount);
    }

    public function getRemainingSlotsAttribute(): int
    {
        $total = (int) ($this->slots ?? 1);
        return max(0, $total - $this->filled_slots);
    }

    public function getNormalizedHourlyWageAttribute(): float
    {
        $comp = (float) $this->compensation;
        if ($comp <= 0) {
            return 0.0;
        }

        $rateUnit = strtolower(trim((string) $this->rate_unit));
        $durUnit = strtolower(trim((string) $this->duration_unit));
        $durationStr = strtolower(trim((string) $this->duration));

        // If rate unit is explicitly per hour
        if ($rateUnit === 'per_hour' || $rateUnit === 'hourly' || $rateUnit === '/hr') {
            return round($comp, 2);
        }

        // Parse duration numbers and units (e.g. "2 Hours", "8 Days", "2 Months")
        $durVal = null;
        $durUnitParsed = null;
        if (!empty($durationStr)) {
            if (preg_match('/^(\d+(?:\.\d+)?)\s*([a-zA-Z]+)?/', $durationStr, $matches)) {
                $durVal = (float) $matches[1];
                $durUnitParsed = strtolower($matches[2] ?? '');
            }
        }
        if ($durVal === null && !empty($this->duration) && is_numeric($this->duration)) {
            $durVal = (float) $this->duration;
        }
        $effectiveUnit = $durUnit ?: $durUnitParsed;

        // If rate unit is per day
        if ($rateUnit === 'per_day' || $rateUnit === 'daily' || $rateUnit === '/day') {
            return round($comp / 8.0, 2);
        }

        // If rate unit is per week (40 hours)
        if ($rateUnit === 'per_week' || $rateUnit === 'weekly' || $rateUnit === '/week') {
            return round($comp / 40.0, 2);
        }

        // If rate unit is per month (160 hours)
        if ($rateUnit === 'per_month' || $rateUnit === 'monthly' || $rateUnit === '/month') {
            return round($comp / 160.0, 2);
        }

        // Fixed or project-based: calculate from duration if available
        if ($durVal && $durVal > 0 && $effectiveUnit) {
            if (str_contains($effectiveUnit, 'hour')) {
                return round($comp / $durVal, 2);
            }
            if (str_contains($effectiveUnit, 'day')) {
                return round($comp / ($durVal * 8.0), 2);
            }
            if (str_contains($effectiveUnit, 'week')) {
                return round($comp / ($durVal * 40.0), 2);
            }
            if (str_contains($effectiveUnit, 'month')) {
                return round($comp / ($durVal * 160.0), 2);
            }
        }

        // Standard 8-hour workday fallback for project/fixed
        return round($comp / 8.0, 2);
    }

    public function getCompletedAtAttribute(): ?string
    {
        if ($this->status !== 'completed') {
            return null;
        }
        if ($this->rating_window_expires_at) {
            return $this->rating_window_expires_at->copy()->subDays(7)->toISOString();
        }
        return $this->updated_at?->toISOString();
    }

    /**
     * Compute the expected final calendar day of a job from schedule_date + duration/duration_unit.
     * Returns null when no schedule_date is set.
     */
    public function getExpectedEndDate(): ?\Carbon\Carbon
    {
        if (!$this->schedule_date) {
            return null;
        }

        $startDay = $this->schedule_date->copy()->startOfDay();
        $durUnit = strtolower(trim((string) $this->duration_unit));
        $durationStr = strtolower(trim((string) $this->duration));

        $durVal = null;
        $durUnitParsed = '';
        if ($durationStr !== '' && preg_match('/^(\d+(?:\.\d+)?)\s*([a-zA-Z]+)?/', $durationStr, $matches)) {
            $durVal = (float) $matches[1];
            $durUnitParsed = strtolower($matches[2] ?? '');
        }
        if ($durVal === null && !empty($this->duration) && is_numeric($this->duration)) {
            $durVal = (float) $this->duration;
        }

        $effectiveUnit = $durUnit ?: $durUnitParsed;

        if ($durVal !== null && $durVal > 0 && $effectiveUnit !== '') {
            if (str_contains($effectiveUnit, 'day')) {
                $days = max(1, (int) ceil($durVal));
                return $days > 1 ? $startDay->copy()->addDays($days - 1) : $startDay;
            }
            if (str_contains($effectiveUnit, 'week')) {
                $weeks = max(1, (int) ceil($durVal));
                return $startDay->copy()->addWeeks($weeks)->subDay();
            }
            if (str_contains($effectiveUnit, 'month')) {
                $months = max(1, (int) ceil($durVal));
                return $startDay->copy()->addMonths($months)->subDay();
            }
        }

        return $startDay;
    }

    /**
     * Evaluate whether this job can be marked complete today or requires an early-completion reason.
     */
    public function getCompletionEligibility(): array
    {
        $today = now()->startOfDay();
        $startDay = $this->schedule_date ? $this->schedule_date->copy()->startOfDay() : null;
        $expectedEndDay = $this->getExpectedEndDate();

        $beforeStart = $startDay !== null && $today->lt($startDay);
        $isEarly = !$beforeStart && $expectedEndDay !== null && $today->lt($expectedEndDay);

        return [
            'can_complete' => !$beforeStart,
            'before_start' => $beforeStart,
            'is_early' => $isEarly,
            'schedule_date' => $startDay?->toDateString(),
            'expected_end_date' => $expectedEndDay?->toDateString(),
        ];
    }

    /**
     * Reconcile accepted_count and status with active applications.
     */
    public function syncSlotCounts(): void
    {
        $activeCount = $this->applications()
            ->whereIn('status', ['employer_confirmed', 'accepted', 'completed'])
            ->count();

        $this->accepted_count = $activeCount;

        $totalSlots = (int) ($this->slots ?? 1);
        if ($this->status === 'open' && $this->accepted_count >= $totalSlots) {
            $this->status = 'closed_in_progress';
        } elseif ($this->status === 'closed_in_progress' && $this->accepted_count < $totalSlots) {
            $this->status = 'open';
        }

        $this->saveQuietly();
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($post) {
            $date = date('Ymd');
            $count = static::withTrashed()->whereDate('created_at', today())->count() + 1;
            $post->reference_number = 'SIKAP-' . $date . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
        });
    }

    public function employer()
    {
        return $this->belongsTo(User::class, 'employer_id')->withTrashed();
    }

    public function applications()
    {
        return $this->hasMany(Application::class);
    }

    public function reactions()
    {
        return $this->hasMany(JobReaction::class);
    }

    public function reports()
    {
        return $this->hasMany(Report::class, 'reportable_id')
            ->where(function ($q) {
                $q->where('reportable_type', JobPost::class)
                  ->orWhere('reportable_type', 'job_post')
                  ->orWhere('reportable_type', 'job');
            });
    }
}
