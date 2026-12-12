<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profanity_words', function (Blueprint $table) {
            $table->enum('action', ['block', 'flag'])->default('block')->after('word');
        });

        // Seed flag-tier words — context-dependent terms that should route to
        // human review rather than hard-blocking. Claire should review/adjust
        // based on real usage. These appear in the Word Filter UI like any
        // admin-added word: editable, deletable, and switchable between tiers.
        $flagWords = [
            // Terms with neutral/self-identifying and potentially insulting use
            'bakla', 'tomboy', 'bading', 'silahis',
            // Common casual-frustration words — usually banter, but can be genuine insults
            'gago', 'tanga', 'bobo', 'ulol',
        ];

        foreach ($flagWords as $word) {
            // Upsert: if word already exists as 'block', upgrade it to 'flag'
            DB::table('profanity_words')
                ->where('word', $word)
                ->update(['action' => 'flag']);

            // If not found above, insert fresh
            DB::table('profanity_words')
                ->insertOrIgnore([
                    'word'       => $word,
                    'action'     => 'flag',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('profanity_words', function (Blueprint $table) {
            $table->dropColumn('action');
        });
    }
};
