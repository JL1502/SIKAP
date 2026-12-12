<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProfanityWord;
use App\Services\ProfanityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminProfanityController extends Controller
{
    public function index()
    {
        $words = ProfanityWord::orderBy('word')->get();
        return response()->json($words);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'word' => 'required|string|min:1|max:100|unique:profanity_words,word',
            'action' => 'nullable|in:block,flag',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $word = ProfanityWord::create([
            'word' => strtolower(trim($request->word)),
            'action' => $request->input('action', 'block'),
        ]);

        // Clear caches
        ProfanityService::clearCache();

        return response()->json([
            'message' => 'Word added to profanity filter.',
            'word' => $word
        ], 201);
    }

    public function destroy(int $id)
    {
        $word = ProfanityWord::findOrFail($id);
        $word->delete();

        // Clear caches
        ProfanityService::clearCache();

        return response()->json([
            'message' => 'Word removed from profanity filter.'
        ]);
    }
}
