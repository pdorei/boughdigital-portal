<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Workspaces\WaitingWorkService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The counts on the home page, loaded again when something changes. */
class DashboardController extends Controller
{
    public function __invoke(Request $request, TenantContext $tenant, WaitingWorkService $waiting): JsonResponse
    {
        return response()->json(['data' => $waiting->dashboard($tenant->workspace(), $request->user())]);
    }
}
