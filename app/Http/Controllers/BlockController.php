<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Application;
use App\Models\BlockedUser;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BlockController extends Controller
{
    /**
     * List users blocked by the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        $blocked = BlockedUser::with('blocked:id,name,role,avatar_url,barangay,municipality')
            ->where('blocker_id', $userId)
            ->latest()
            ->paginate(20);

        return response()->json($blocked);
    }

    /**
     * Block a user.
     */
    public function store(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();

        if ($authUser->id === $id) {
            return response()->json(['message' => 'You cannot block yourself.'], 422);
        }

        $targetUser = User::find($id);
        if (!$targetUser) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        if ($targetUser->role === 'admin') {
            return response()->json(['message' => 'Admin accounts cannot be blocked.'], 422);
        }

        // Active Contract Safeguard: Prevent blocking if an active job is in progress between them
        $hasActiveContract = Application::where(function ($q) use ($authUser, $targetUser) {
            $q->where(function ($sub) use ($authUser, $targetUser) {
                $sub->where('worker_id', $authUser->id)
                    ->whereHas('job', fn($jq) => $jq->where('employer_id', $targetUser->id));
            })->orWhere(function ($sub) use ($authUser, $targetUser) {
                $sub->where('worker_id', $targetUser->id)
                    ->whereHas('job', fn($jq) => $jq->where('employer_id', $authUser->id));
            });
        })->whereIn('status', ['accepted', 'employer_confirmed'])->exists();

        if ($hasActiveContract) {
            return response()->json([
                'message' => 'Cannot block this user while a job contract is actively in progress. Please conclude or cancel the job first.'
            ], 422);
        }

        BlockedUser::firstOrCreate([
            'blocker_id' => $authUser->id,
            'blocked_id' => $targetUser->id,
        ]);

        ActivityLog::create([
            'admin_id' => null,
            'action' => 'block_user',
            'description' => "User {$authUser->name} (ID: {$authUser->id}) blocked user {$targetUser->name} (ID: {$targetUser->id}).",
            'target_id' => $targetUser->id,
            'target_type' => User::class,
            'metadata' => [
                'blocker_id' => $authUser->id,
                'blocked_id' => $targetUser->id,
            ],
        ]);

        return response()->json([
            'message' => 'User blocked successfully.',
            'is_blocked' => true,
        ]);
    }

    /**
     * Unblock a user.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $authUser = $request->user();

        $deleted = BlockedUser::where('blocker_id', $authUser->id)
            ->where('blocked_id', $id)
            ->delete();

        if ($deleted) {
            $targetUser = User::find($id);
            $targetName = $targetUser ? $targetUser->name : "ID: {$id}";

            ActivityLog::create([
                'admin_id' => null,
                'action' => 'unblock_user',
                'description' => "User {$authUser->name} (ID: {$authUser->id}) unblocked user {$targetName} (ID: {$id}).",
                'target_id' => $id,
                'target_type' => User::class,
                'metadata' => [
                    'blocker_id' => $authUser->id,
                    'blocked_id' => $id,
                ],
            ]);
        }

        return response()->json([
            'message' => 'User unblocked successfully.',
            'is_blocked' => false,
        ]);
    }
}
