<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('job_post_id')->constrained('job_posts')->onDelete('cascade');
            $table->string('type')->default('heart');
            $table->timestamps();
            $table->unique(['user_id', 'job_post_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_reactions');
    }
};
