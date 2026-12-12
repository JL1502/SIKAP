<?php

namespace App\Http\Controllers;

use App\Models\Municipality;
use App\Models\Barangay;
use Illuminate\Http\Request;

class LocationController extends Controller
{
    /**
     * GET /api/v1/locations/municipalities
     * Returns all municipalities in Sorsogon — no auth required
     */
    public function municipalities()
    {
        $municipalities = \Illuminate\Support\Facades\Cache::remember('locations_municipalities', 86400, function () {
            return Municipality::orderBy('name')->pluck('name');
        });

        return response()->json([
            'data' => $municipalities,
            'total' => $municipalities->count(),
        ]);
    }

    /**
     * GET /api/v1/locations/barangays?municipality=Sorsogon City
     * Returns barangays for a given municipality — no auth required
     */
    public function barangays(Request $request)
    {
        $request->validate([
            'municipality' => 'required|string|exists:municipalities,name',
        ]);

        $municipalityName = $request->municipality;

        $barangays = \Illuminate\Support\Facades\Cache::remember('locations_barangays_' . $municipalityName, 86400, function () use ($municipalityName) {
            return Barangay::whereHas('municipality', function ($q) use ($municipalityName) {
                $q->where('name', $municipalityName);
            })
            ->orderBy('name')
            ->pluck('name');
        });

        return response()->json([
            'data' => $barangays,
            'municipality' => $municipalityName,
            'total' => $barangays->count(),
        ]);
    }
}
