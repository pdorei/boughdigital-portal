<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Enums\UpworkProposalStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Upwork\UpdateProposalRequest;
use App\Http\Resources\Upwork\UpworkProposalResource;
use App\Models\UpworkProposal;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Approve, edit, remove, mark sent, and Apply. Apply (submit) is the only
 * route that fires the Claude apply task, and only with an explicit
 * confirmation from the person pressing it.
 */
class UpworkProposalController extends Controller
{
    public function __construct(
        private UpworkProposalService $proposals,
        private UpworkSubmissionService $submissions,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('manage-upwork');

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'submission', 'all', ...array_column(UpworkProposalStatus::cases(), 'value')])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return UpworkProposalResource::collection($this->proposals->list($filters));
    }

    public function show(int $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        // A submission past its 20 minutes shows as unknown right away.
        $this->submissions->expireStale();

        return $this->respond($this->proposals->find($upworkProposal));
    }

    /**
     * Apply: Robert confirmed in the modal. Fires the apply task once.
     */
    public function submit(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        $request->validate(['confirmed' => ['accepted']], ['confirmed.accepted' => 'Confirm the submission first.']);

        $proposal = $this->submissions->start($upworkProposal, $request->user());

        return $this->respond($proposal, $proposal->submission_error
            ? 'Submitting via Claude. '.$proposal->submission_error
            : 'Submitting via Claude. Follow it in the Claude session.');
    }

    /**
     * Robert checked Upwork and the proposal was not sent (after "needs
     * confirmation" or an unknown result). It can then be retried.
     */
    public function notSent(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        return $this->respond($this->submissions->markNotSent($upworkProposal, $request->user()), 'Marked as not sent. You can apply again or copy it into Upwork.');
    }

    public function update(UpdateProposalRequest $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        $proposal = $this->proposals->update($upworkProposal, $request->validated(), $request->user());

        return $this->respond($proposal, 'Proposal saved.');
    }

    public function approve(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        return $this->respond($this->proposals->approve($upworkProposal, $request->user()), 'Proposal approved.');
    }

    public function reject(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return $this->respond($this->proposals->reject($upworkProposal, $request->user(), $data['reason'] ?? null), 'Proposal removed.');
    }

    public function markSent(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        $data = $request->validate(['connects_spent' => ['nullable', 'integer', 'min:0', 'max:1000']]);

        return $this->respond($this->proposals->markSent($upworkProposal, $request->user(), $data['connects_spent'] ?? null), 'Proposal marked as sent.');
    }

    private function respond(UpworkProposal $proposal, ?string $message = null): JsonResponse
    {
        $proposal = $this->proposals->find($proposal->id);

        return response()->json(array_filter([
            'data' => new UpworkProposalResource($proposal),
            'apply' => [
                'enabled' => $this->submissions->enabled(),
                'blocked_reason' => $this->submissions->blockedReason($proposal),
                'freelancer_name' => config('upwork.submission.freelancer_name'),
                'token_minutes' => (int) config('upwork.submission.token_minutes', 20),
            ],
            'message' => $message,
        ], fn ($value) => $value !== null));
    }
}
