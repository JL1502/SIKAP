<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $fillable = [
        'conversation_id', 'sender_id', 'body', 'image_url',
        'message_type', 'card_type', 'card_data', 'card_resolved',
        'card_resolved_at', 'card_resolved_by', 'read_at',
    ];

    protected $casts = [
        'card_data' => 'array',
        'card_resolved' => 'boolean',
        'card_resolved_at' => 'datetime',
        'read_at' => 'datetime',
    ];

    /**
     * Chat images are stored in the private Supabase bucket, so the raw
     * "public" URL is not viewable. Return a (cached) signed URL instead.
     */
    public function getImageUrlAttribute($value): ?string
    {
        if (!$value || app()->runningUnitTests()) {
            return $value;
        }
        try {
            return app(\App\Services\SupabaseStorageService::class)->getSignedUrl($value);
        } catch (\Throwable $e) {
            return $value;
        }
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'card_resolved_by');
    }
}
