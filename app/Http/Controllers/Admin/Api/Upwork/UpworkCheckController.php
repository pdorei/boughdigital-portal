<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Http\Controllers\Controller;
use App\Models\UpworkRun;
use App\Services\Upwork\UpworkManualCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Check for new jobs": preview (estimate and disabled reason), start, and
 * the status the page polls. Super Admin only (manage-upwork).
 */
class UpworkCheckController extends Controller
{
    public function __construct(private UpworkManualCheckService $checks) {}

    public function preview(Request $request): JsonResponse
    {
        $this->authorize('manage-upwork');
        $data = $this->validated($request);

        return response()->json(['data' => $this->checks->preview($data['category_id'] ?? null, (bool) ($data['compare'] ?? false))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('manage-upwork');
        $data = $this->validated($request);

        $status = $this->checks->start($request->user(), $data['category_id'] ?? null, (bool) ($data['compare'] ?? false));

        return response()->json(['data' => $status, 'message' => 'Check queued.'], 202);
    }

    public function show(int $run): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $this->checks->status(UpworkRun::query()->findOrFail($run))]);
    }

    /**
     * @return array{category_id?: ?int, compare?: bool}
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'category_id' => ['nullable', 'integer', Rule::exists('upwork_categories', 'id')],
            'compare' => ['sometimes', 'boolean'],
        ]);
    }
}
