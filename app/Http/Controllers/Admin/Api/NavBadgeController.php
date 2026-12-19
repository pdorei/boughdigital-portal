<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Services\Upwork\UpworkOverviewService;
use App\Services\Upwork\UpworkSchema;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Sidebar counts, loaded by React after the page renders so a missing or
 * broken feature table can never stop an admin page from loading. Failures
 * are reported and return no badges.
 */
class NavBadgeController extends Controller
{
    public function __invoke(UpworkSchema $schema, UpworkOverviewService $upwork): JsonResponse
    {
        $this->authorize('manage-upwork');

        $badges = [];

        if ($schema->ready()) {
            try {
                $counts = $upwork->badges();
                $badges = ['upwork-review' => $counts['review'], 'upwork-proposals' => $counts['proposals']];
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return response()->json(['data' => (object) $badges]);
    }
}
