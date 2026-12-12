<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PasswordResetOtp extends Model
{
    use HasFactory;

    protected $fillable = [
        'email',
        'otp_hash',
        'expires_at',
        'reset_token',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];

    public $timestamps = false;
}
