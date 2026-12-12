<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminReportStreamController extends Controller
{
    /**
     * Server-Sent Events stream for real-time report alerts.
     * GET /admin/reports/stream
     */
    public function stream(Request $request): StreamedResponse
    {
        return response()->stream(function () {
            $count        = (int) Cache::get('admin_pending_reports_count', 0);
            $lastReportId = Cache::get('admin_last_report_id');
            $lastReportAt = Cache::get('admin_last_report_at');

            $payload = json_encode([
                'count'          => $count,
                'last_report_id' => $lastReportId,
                'last_report_at' => $lastReportAt,
            ]);

            echo "event: report_alert\n";
            echo "data: {$payload}\n\n";

            if (ob_get_level() > 0) ob_flush();
            flush();
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'close',
        ]);
    }

    /**
     * Get the latest unread reports count without blocking web workers.
     * GET /admin/reports/unread-count
     */
    public function unreadCount(Request $request)
    {
        $count        = (int) Cache::get('admin_pending_reports_count', 0);
        $lastReportId = Cache::get('admin_last_report_id');
        $lastReportAt = Cache::get('admin_last_report_at');

        return response()->json([
            'count'          => $count,
            'last_report_id' => $lastReportId,
            'last_report_at' => $lastReportAt,
        ]);
    }

    /**
     * Clear the admin report count (called when admin visits the Reports page).
     * POST /admin/reports/stream/clear
     */
    public function clear(Request $request)
    {
        Cache::put('admin_pending_reports_count', 0, now()->addDay());
        return response()->json(['ok' => true]);
    }
}
