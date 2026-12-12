<?php

namespace App\Http\Controllers;

abstract class Controller
{
    protected function resolveUser(\Illuminate\Http\Request $request): ?\App\Models\User
    {
        return $request->user('sanctum') ?: $request->user();
    }
}
