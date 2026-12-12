<?php

namespace App\Models;


use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmployerProfile extends Model
{
    use HasFactory, SoftDeletes;

    

    protected $fillable = [
        'user_id',
        'description',
        'contact_info',
        'reputation_score'
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
