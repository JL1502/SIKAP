<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('employer_id')->constrained('users');
            $table->foreignId('worker_id')->constrained('users');
            $table->enum('status', ['open', 'locked', 'unlock_requested'])->default('open');
            $table->timestamp('last_message_at')->nullable();
            $table->string('last_message_preview', 100)->nullable();
            $table->timestamps();
            
            $table->index(['employer_id', 'last_message_at']);
            $table->index(['worker_id', 'last_message_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
