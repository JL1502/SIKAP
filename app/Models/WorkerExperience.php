<?php

namespace App\Models;


use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WorkerExperience extends Model
{
    use HasFactory, SoftDeletes;

    

    protected $fillable = [
        'worker_profile_id',
        'job_title',
        'employer_name',
        'duration',
        'start_date',
        'end_date',
        'is_current',
        'description'
    ];

    protected $casts = [
        'is_current' => 'boolean',
    ];

    public function workerProfile()
    {
        return $this->belongsTo(WorkerProfile::class);
    }
}
