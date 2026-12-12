<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;

class AdminLogController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $query = ActivityLog::with(['admin:id,name,email,avatar_url', 'target']);

        // Optional filtering by action type
        if ($request->action) {
            $query->where('action', $request->action);
        }

        // Optional filtering by date range (accept both 'from'/'date_from' and 'to'/'date_to')
        $fromDate = $request->from ?: $request->date_from;
        if ($fromDate) {
            $query->where('created_at', '>=', $fromDate . ' 00:00:00');
        }
        $toDate = $request->to ?: $request->date_to;
        if ($toDate) {
            $query->where('created_at', '<=', $toDate . ' 23:59:59');
        }

        // Optional search term across description, action, target_type, and admin name/email
        if ($request->search) {
            $searchTerm = trim($request->search);
            $query->where(function ($q) use ($searchTerm) {
                $q->where('description', 'LIKE', '%' . $searchTerm . '%')
                  ->orWhere('action', 'LIKE', '%' . $searchTerm . '%')
                  ->orWhere('target_type', 'LIKE', '%' . $searchTerm . '%')
                  ->orWhereHas('admin', function ($aq) use ($searchTerm) {
                      $aq->where('name', 'LIKE', '%' . $searchTerm . '%')
                         ->orWhere('email', 'LIKE', '%' . $searchTerm . '%');
                  });
            });
        }

        // Optional explicit admin name filter
        if ($request->admin_name) {
            $adminName = trim($request->admin_name);
            $query->whereHas('admin', function ($aq) use ($adminName) {
                $aq->where('name', 'LIKE', '%' . $adminName . '%');
            });
        }

        if ($request->boolean('all')) {
            $logs = $query->orderBy('created_at', 'desc')->get();
            return response()->json(['data' => $logs]);
        }

        $perPage = (int) $request->get('per_page', 20);
        $logs = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json($logs);
    }
}
