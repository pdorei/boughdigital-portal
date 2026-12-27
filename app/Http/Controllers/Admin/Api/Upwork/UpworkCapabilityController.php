<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Http\Controllers\Controller;
use App\Models\UpworkProposal;
use App\Services\Upwork\UpworkActivityService;
use App\Services\Upwork\UpworkCapabilities;
use Illuminate\Http\JsonResponse;

/** Reading from Upwork after a proposal was sent. Super Admin only; the service refuses while a read is locked. */
class UpworkCapabilityController extends Controller
{
    public function __construct(private UpworkActivityService $activity, private UpworkCapabilities $capabilities) {}

    public function check(string $name): JsonResponse
    {
        $this->allowed($name);
        $this->activity->checkAccess($name);

        return response()->json(['data' => $this->capabilities->summary(), 'message' => 'Upwork allows this. It is on now.']);
    }

    public function read(string $name): JsonResponse
    {
        $this->allowed($name);
        $changed = $this->activity->read($name);

        return response()->json(['data' => $this->capabilities->summary(), 'message' => $changed ? "Read from Upwork. Proposals changed: {$changed}." : 'Read from Upwork. Nothing changed.']);
    }

    public function messages(UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $this->activity->messages($upworkProposal)]);
    }

    private function allowed(string $name): void
    {
        $this->authorize('manage-upwork');
        abort_unless(isset(UpworkCapabilities::READS[$name]), 404);
    }
}
