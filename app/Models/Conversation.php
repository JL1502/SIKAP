<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $fillable = [
        'application_id', 'employer_id', 'worker_id',
        'status', 'last_message_at', 'last_message_preview',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function employer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employer_id')->withTrashed();
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id')->withTrashed();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at', 'asc');
    }

    public function isParticipant(int $userId): bool
    {
        return $this->employer_id === $userId || $this->worker_id === $userId;
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('employer_id', $userId)->orWhere('worker_id', $userId);
        });
    }

    public function scopeForRole($query, int $userId, ?string $role = null)
    {
        if ($role === 'worker') {
            return $query->where('worker_id', $userId);
        }

        if ($role === 'employer') {
            return $query->where('employer_id', $userId);
        }

        return $this->scopeForUser($query, $userId);
    }
}
