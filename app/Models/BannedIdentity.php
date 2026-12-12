<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BannedIdentity extends Model
{
    use HasFactory;

    protected $table = 'banned_identities';

    protected $fillable = [
        'user_id',
        'name',
        'email',
        'phone',
        'role',
        'type',
        'reason',
        'admin_id',
        'suspended_until',
        'is_active',
    ];

    protected $casts = [
        'suspended_until' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id')->withTrashed();
    }

    /**
     * Scope for active restrictions
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('suspended_until')
                  ->orWhere('suspended_until', '>', now());
            });
    }

    /**
     * Find active matches by email, phone, or name
     */
    public static function findMatches(?string $email, ?string $phone, ?string $name)
    {
        $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        return static::query()
            ->with(['admin:id,name,email'])
            ->active()
            ->where(function ($q) use ($email, $phone, $name, $like) {
                $hasCondition = false;
                if (!empty($email)) {
                    $q->where('email', strtolower($email));
                    $hasCondition = true;
                }
                if (!empty($phone)) {
                    $hasCondition ? $q->orWhere('phone', $phone) : $q->where('phone', $phone);
                    $hasCondition = true;
                }
                if (!empty($name) && strlen(trim($name)) > 2) {
                    $hasCondition ? $q->orWhere('name', $like, '%' . trim($name) . '%') : $q->where('name', $like, '%' . trim($name) . '%');
                }
            })
            ->latest()
            ->get();
    }
}
