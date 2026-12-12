<?php

namespace App\Http\Controllers;

use App\Services\TranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TranslationController extends Controller
{
    /**
     * Translate dynamic text (e.g. job description, title, or message).
     *
     * POST /api/v1/translate
     */
    public function translate(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'text' => 'required|string|max:5000',
            'target_lang' => 'nullable|string|in:tl,en',
            'source_lang' => 'nullable|string|max:10',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $text = $request->input('text');
        $targetLang = $request->input('target_lang', 'tl');
        $sourceLang = $request->input('source_lang', 'auto');

        $translated = TranslationService::translate($text, $targetLang, $sourceLang);

        return response()->json([
            'original' => $text,
            'translated' => $translated,
            'target_lang' => $targetLang,
        ]);
    }
}
