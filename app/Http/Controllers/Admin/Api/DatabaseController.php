<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Database\RollbackBatchRequest;
use App\Http\Requests\Admin\Database\RollbackMigrationRequest;
use App\Http\Requests\Admin\Database\RunMigrationsRequest;
use App\Http\Requests\Admin\Database\RunSeederRequest;
use App\Services\Database\DatabaseMaintenanceService;
use App\Services\Database\DatabaseOperationRefused;
use App\Services\Database\MaintenanceResult;
use App\Services\Database\PendingMigrations;
use Closure;
use Illuminate\Http\JsonResponse;

/**
 * Admin › Database API. Super Admin only: the /admin group gate, the
 * manage-database gate on these routes, the form requests and the service
 * each check it.
 */
class DatabaseController extends Controller
{
    public function __construct(private DatabaseMaintenanceService $maintenance) {}

    public function show(): JsonResponse
    {
        $this->authorize('manage-database');

        return response()->json(['data' => $this->maintenance->status()], headers: ['Cache-Control' => 'no-store']);
    }

    public function migrate(RunMigrationsRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->maintenance->runPending(
            $request->user(),
            $request->validated('pending'),
            $request->boolean('deployment_confirmed'),
            $request->validated('revision'),
        ));
    }

    public function rollback(RollbackBatchRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->maintenance->rollbackLastBatch($request->user(), $request->validated('confirmation')));
    }

    public function rollbackMigration(RollbackMigrationRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->maintenance->rollbackMigration(
            $request->user(),
            $request->validated('migration'),
            $request->validated('confirmation'),
        ));
    }

    public function seed(RunSeederRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->maintenance->runSeeder($request->user(), $request->validated('seeder')));
    }

    /**
     * A command that ran returns 200 with succeeded true/false and its console
     * output. A refused request (environment, lock, protection, data loss,
     * files not ready) returns its status with the reason and details.
     *
     * @param  Closure(): MaintenanceResult  $operation
     */
    private function respond(Closure $operation): JsonResponse
    {
        try {
            $result = $operation();
        } catch (DatabaseOperationRefused $refused) {
            app(PendingMigrations::class)->forget();

            return response()->json([
                'message' => $refused->getMessage(),
                'reason' => $refused->reason,
                'details' => $refused->details,
                'state' => $this->maintenance->status(),
            ], $refused->status);
        }

        // MigrationsEnded also clears it; this covers a failed or partial run.
        app(PendingMigrations::class)->forget();

        return response()->json(['data' => [
            ...$result->toArray(),
            'state' => $this->maintenance->status(),
        ]]);
    }
}
