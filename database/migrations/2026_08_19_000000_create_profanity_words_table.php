<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('profanity_words', function (Blueprint $table) {
            $table->id();
            $table->string('word')->unique();
            $table->timestamps();
        });

        // Seed with the initial banned words list
        $initialWords = [
            'fuck', 'shit', 'asshole', 'bitch', 'cunt', 'dick', 'pussy', 'bastard',
            'gago', 'tarantado', 'putangina', 'tangina', 'puta', 'kupal', 'gaga',
            'salsal', 'ulol', 'ulul', 'kantot', 'iyot', 'pekpek', 'titi', 'puke', 'bayag'
        ];

        foreach ($initialWords as $word) {
            DB::table('profanity_words')->insert([
                'word' => $word,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profanity_words');
    }
};
