<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Http\Controllers\Controller;
use App\Jobs\Upwork\FireUpworkDiscovery;
use App\Services\Upwork\UpworkOverviewService;
use App\Services\Upwork\UpworkRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class UpworkOverviewController extends Controller
{
    public function __construct(private UpworkOverviewService $overview) {}

    public function show(): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $this->overview->summary()]);
    }

    /**
     * Run now: fires the Claude discovery task once (ignores the interval and
     * the automation switch, not the task set-up or an open run).
     */
    public function run(UpworkRunService $runs): JsonResponse
    {
        $this->authorize('manage-upwork');

        if ($reason = $runs->blockedReason(scheduled: false)) {
            throw ValidationException::withMessages(['upwork' => $reason]);
        }

        FireUpworkDiscovery::dispatch('manual');

        return response()->json(['message' => 'Discovery task queued. The run appears here when Claude starts it.'], 202);
    }
}
