<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'admin_id',
        'action',
        'description',
        'target_id',
        'target_type',
        'ip_address',
        'user_agent',
        'before_state',
        'after_state',
        'metadata',
    ];

    protected $casts = [
        'before_state' => 'array',
        'after_state' => 'array',
        'metadata' => 'array',
    ];

    protected $appends = [
        'target_name',
    ];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function target()
    {
        return $this->morphTo();
    }

    public function getTargetNameAttribute(): string
    {
        try {
            if ($this->relationLoaded('target') && $this->target) {
                if ($this->target instanceof User) {
                    return $this->target->name . ' (' . ucfirst($this->target->role) . ')';
                }
                if ($this->target instanceof JobPost) {
                    return $this->target->title;
                }
                if ($this->target instanceof Report) {
                    return 'Report #' . $this->target->id;
                }
                if (isset($this->target->name)) {
                    return (string) $this->target->name;
                }
                if (isset($this->target->title)) {
                    return (string) $this->target->title;
                }
            }
        } catch (\Throwable $e) {
            // Silently fall back to target_type / target_id
        }

        if ($this->target_type && $this->target_id) {
            $baseName = class_basename($this->target_type);
            return "{$baseName} #{$this->target_id}";
        }

        return '-';
    }
}
