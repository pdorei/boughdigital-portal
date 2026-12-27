<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Upwork\UpworkSettingsRequest;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Http\JsonResponse;

class UpworkSettingsController extends Controller
{
    public function __construct(private UpworkSettingsService $settings) {}

    public function show(): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        return response()->json(['data' => $this->payload($this->settings->settings())]);
    }

    public function update(UpworkSettingsRequest $request): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        return response()->json([
            'data' => $this->payload($this->settings->update($request->validated(), $request->user())),
            'message' => 'Upwork settings saved.',
        ]);
    }

    /** Whether the server allows automatic checking; the page cannot change it. */
    private function payload(array $settings): array
    {
        return [...$settings, 'automatic_available' => (bool) config('upwork.automatic_checking', false)];
    }
}
