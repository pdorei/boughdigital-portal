<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Services\Queue\QueueHealth;
use Illuminate\Http\JsonResponse;

/** Super Admin only, through the admin route group. */
class QueueController extends Controller
{
    public function __construct(private QueueHealth $health) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->health->show()]);
    }

    public function retry(string $uuid): JsonResponse
    {
        $this->health->retry($uuid);

        return $this->show();
    }

    public function destroy(string $uuid): JsonResponse
    {
        $this->health->forget($uuid);

        return $this->show();
    }
}
