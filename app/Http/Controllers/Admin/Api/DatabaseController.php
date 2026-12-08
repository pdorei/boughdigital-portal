<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Database\RunMigrationsRequest;
use App\Services\Database\DatabaseMaintenanceService;
use Illuminate\Http\JsonResponse;

class DatabaseController extends Controller
{
    public function show(DatabaseMaintenanceService $maintenance): JsonResponse
    {
        return response()->json(['data' => $maintenance->status()], headers: ['Cache-Control' => 'no-store']);
    }

    public function migrate(RunMigrationsRequest $request, DatabaseMaintenanceService $maintenance): JsonResponse
    {
        $maintenance->runPending($request->user(), $request->validated('revision'));

        return response()->json(['message' => 'Pending migrations ran successfully.']);
    }
}
