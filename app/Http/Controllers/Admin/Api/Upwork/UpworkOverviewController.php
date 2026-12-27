<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Http\Controllers\Controller;
use App\Services\Upwork\UpworkManualCheckService;
use App\Services\Upwork\UpworkOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UpworkOverviewController extends Controller
{
    public function __construct(private UpworkOverviewService $overview) {}

    public function show(): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $this->overview->summary()]);
    }

    /** Whether the pages show the real account, test data or no connection. */
    public function mode(): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $this->overview->mode()]);
    }

    /**
     * The former "Run now": a manual check of every enabled category, with
     * the same rules as "Check for new jobs" (UpworkCheckController).
     */
    public function run(Request $request, UpworkManualCheckService $checks): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $checks->start($request->user(), null), 'message' => 'Check queued.'], 202);
    }
}
