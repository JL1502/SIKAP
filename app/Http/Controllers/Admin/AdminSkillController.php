<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Skill;
use App\Models\WorkerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AdminSkillController extends Controller
{
    /**
     * List all catalog skills and aggregated worker custom skill suggestions.
     */
    public function index(): JsonResponse
    {
        $catalog = Skill::withCount('workers')
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        $catalogNamesLower = $catalog
            ->pluck('name')
            ->map(fn (string $name) => mb_strtolower(trim($name)))
            ->all();

        $suggestions = $this->aggregateCustomSkills($catalogNamesLower);

        return response()->json([
            'catalog'     => $catalog,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Add a new curated skill to the catalog and promote any matching worker custom skills.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name'     => 'required|string|max:100',
            'category' => 'required|string|max:60',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $name = trim($request->input('name'));
        $category = trim($request->input('category'));
        $nameLower = mb_strtolower($name);

        $existing = Skill::whereRaw('LOWER(name) = ?', [$nameLower])->first();
        if ($existing) {
            return response()->json([
                'message' => 'Skill already exists in the catalog.',
                'skill'   => $existing,
            ], 409);
        }

        $promotedCount = 0;

        $skill = DB::transaction(function () use ($name, $category, $nameLower, &$promotedCount) {
            $created = Skill::create([
                'name'     => $name,
                'category' => $category,
            ]);

            $profiles = WorkerProfile::whereNotNull('custom_skills')->get();
            foreach ($profiles as $profile) {
                $custom = is_array($profile->custom_skills) ? $profile->custom_skills : [];
                $matched = false;
                $remaining = [];

                foreach ($custom as $entry) {
                    if (is_string($entry) && mb_strtolower(trim($entry)) === $nameLower) {
                        $matched = true;
                    } else {
                        $remaining[] = $entry;
                    }
                }

                if ($matched) {
                    $profile->skills()->syncWithoutDetaching([$created->id]);
                    $profile->custom_skills = array_values($remaining);
                    $profile->save();
                    $promotedCount++;
                }
            }

            return $created;
        });

        Cache::forget('skills_list');

        return response()->json([
            'skill'          => $skill->loadCount('workers'),
            'promoted_count' => $promotedCount,
            'message'        => 'Skill added to catalog.',
        ], 201);
    }

    /**
     * Remove a skill from the global catalog.
     */
    public function destroy(int $id): JsonResponse
    {
        $skill = Skill::find($id);
        if (!$skill) {
            return response()->json(['message' => 'Skill not found.'], 404);
        }

        $skill->workers()->detach();
        $skill->delete();

        Cache::forget('skills_list');

        return response()->json(['message' => 'Skill deleted from catalog.']);
    }

    /**
     * Dismiss a worker-submitted custom skill suggestion from all worker profiles.
     */
    public function dismissCustom(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $targetLower = mb_strtolower(trim($request->input('name')));
        $removedFrom = 0;

        DB::transaction(function () use ($targetLower, &$removedFrom) {
            $profiles = WorkerProfile::whereNotNull('custom_skills')->get();
            foreach ($profiles as $profile) {
                $custom = is_array($profile->custom_skills) ? $profile->custom_skills : [];
                $filtered = array_values(array_filter(
                    $custom,
                    fn ($entry) => !(is_string($entry) && mb_strtolower(trim($entry)) === $targetLower)
                ));

                if (count($filtered) !== count($custom)) {
                    $profile->custom_skills = $filtered;
                    $profile->save();
                    $removedFrom++;
                }
            }
        });

        return response()->json([
            'removed_from_workers' => $removedFrom,
            'message'              => 'Custom skill suggestion dismissed.',
        ]);
    }

    /**
     * Aggregate worker custom_skills entries that are not already in the catalog.
     *
     * @param  array<int, string>  $catalogNamesLower
     * @return array<int, array{name: string, worker_count: int}>
     */
    private function aggregateCustomSkills(array $catalogNamesLower): array
    {
        $counts = [];
        $displayNames = [];

        $profiles = WorkerProfile::whereNotNull('custom_skills')->get(['id', 'custom_skills']);
        foreach ($profiles as $profile) {
            $custom = is_array($profile->custom_skills) ? $profile->custom_skills : [];
            $seenInProfile = [];

            foreach ($custom as $entry) {
                if (!is_string($entry)) {
                    continue;
                }
                $trimmed = trim($entry);
                if ($trimmed === '') {
                    continue;
                }
                $lower = mb_strtolower($trimmed);
                if (in_array($lower, $catalogNamesLower, true) || isset($seenInProfile[$lower])) {
                    continue;
                }

                $seenInProfile[$lower] = true;
                $counts[$lower] = ($counts[$lower] ?? 0) + 1;
                $displayNames[$lower] ??= $trimmed;
            }
        }

        $suggestions = [];
        foreach ($counts as $lower => $count) {
            $suggestions[] = [
                'name'         => $displayNames[$lower],
                'worker_count' => $count,
            ];
        }

        usort($suggestions, fn ($a, $b) => $b['worker_count'] <=> $a['worker_count'] ?: strcmp($a['name'], $b['name']));

        return $suggestions;
    }
}
