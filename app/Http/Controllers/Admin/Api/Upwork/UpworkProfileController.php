<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Http\Controllers\Controller;
use App\Http\Requests\Upwork\UpworkProfileRequest;
use App\Http\Requests\Upwork\UpworkSampleRequest;
use App\Http\Resources\Upwork\UpworkSampleResource;
use App\Models\UpworkSample;
use App\Services\Upwork\UpworkProfileService;
use App\Services\Upwork\UpworkSampleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Upwork > Profile: the freelancer summary, won proposals and the work
 * samples library used when Claude writes proposals. Super Admin only
 * (manage-upwork), checked here and in the form requests.
 */
class UpworkProfileController extends Controller
{
    public function __construct(
        private UpworkProfileService $profile,
        private UpworkSampleService $samples,
    ) {}

    public function show(): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => [
            ...$this->profile->get(),
            'samples' => UpworkSampleResource::collection($this->samples->list()),
        ]]);
    }

    public function update(UpworkProfileRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->profile->update($request->validated(), $request->user()),
            'message' => 'Profile saved.',
        ]);
    }

    public function storeSample(UpworkSampleRequest $request): JsonResponse
    {
        $sample = $this->samples->create($request->safe()->except('file'), $request->file('file'), $request->user());

        return response()->json(['data' => new UpworkSampleResource($sample), 'message' => 'Sample added.'], 201);
    }

    /**
     * POST (multipart) so a replacement file can be sent with the details.
     */
    public function updateSample(UpworkSampleRequest $request, UpworkSample $upworkSample): JsonResponse
    {
        $sample = $this->samples->update($upworkSample, $request->safe()->except('file'), $request->file('file'), $request->user());

        return response()->json(['data' => new UpworkSampleResource($sample), 'message' => 'Sample saved.']);
    }

    public function destroySample(Request $request, UpworkSample $upworkSample): JsonResponse
    {
        $this->authorize('manage-upwork');

        $this->samples->delete($upworkSample, $request->user());

        return response()->json(['message' => 'Sample deleted.']);
    }

    public function downloadSample(UpworkSample $upworkSample): Response
    {
        $this->authorize('manage-upwork');

        return $this->samples->download($upworkSample);
    }
}
