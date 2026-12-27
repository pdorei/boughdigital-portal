<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Enums\UpworkProposalStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Upwork\UpdateProposalRequest;
use App\Http\Resources\Upwork\UpworkProposalResource;
use App\Models\UpworkProposal;
use App\Models\Workspace;
use App\Services\Upwork\UpworkApplyService;
use App\Services\Upwork\UpworkLeadService;
use App\Services\Upwork\UpworkProposalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Approve, edit, reject and mark sent, plus Apply: sending an approved
 * proposal through Upwork's API in two steps (a single-use token, then the
 * person's confirmation with that token). See UpworkApplyService.
 */
class UpworkProposalController extends Controller
{
    public function __construct(private UpworkProposalService $proposals) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('manage-upwork');

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'all', ...array_column(UpworkProposalStatus::cases(), 'value')])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return UpworkProposalResource::collection($this->proposals->list($filters));
    }

    public function show(int $upworkProposal): UpworkProposalResource
    {
        $this->authorize('manage-upwork');

        return new UpworkProposalResource($this->proposals->find($upworkProposal));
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

        return $this->respond($this->proposals->reject($upworkProposal, $request->user(), $data['reason'] ?? null), 'Proposal rejected.');
    }

    public function markSent(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        $data = $request->validate(['connects_spent' => ['nullable', 'integer', 'min:0', 'max:1000']]);

        return $this->respond($this->proposals->markSent($upworkProposal, $request->user(), $data['connects_spent'] ?? null), 'Proposal marked as sent.');
    }

    /** Counts the proposal as a lead of the chosen workspace. */
    public function addLead(Request $request, UpworkProposal $upworkProposal, UpworkLeadService $leads): JsonResponse
    {
        $this->authorize('manage-upwork');

        $data = $request->validate(['workspace_id' => ['required', 'integer', 'exists:workspaces,id']], attributes: ['workspace_id' => 'workspace']);
        $lead = $leads->add($upworkProposal, Workspace::query()->findOrFail($data['workspace_id']), $request->user());

        return $this->respond($upworkProposal, "Added to the leads of {$lead->workspace->name}.");
    }

    /**
     * After an unknown outcome: the person checked Upwork and records whether
     * the proposal was sent.
     */
    public function resolveSubmission(Request $request, UpworkProposal $upworkProposal): JsonResponse
    {
        $this->authorize('manage-upwork');

        $data = $request->validate([
            'sent' => ['required', 'boolean'],
            'connects_spent' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $proposal = $this->proposals->resolveSubmission($upworkProposal, $request->user(), (bool) $data['sent'], $data['connects_spent'] ?? null);

        return $this->respond($proposal, $data['sent'] ? 'Proposal marked as sent.' : 'Proposal is approved again and can be sent.');
    }

    /**
     * Apply step 1: checks every gate and returns a single-use token plus what
     * the confirm modal shows. Nothing is sent.
     */
    public function applyToken(UpworkProposal $upworkProposal, UpworkApplyService $apply): JsonResponse
    {
        $this->authorize('manage-upwork');

        return response()->json(['data' => $apply->issueToken($upworkProposal)]);
    }

    /**
     * Apply step 2: the person confirmed in the modal. Sends the proposal.
     */
    public function apply(Request $request, UpworkProposal $upworkProposal, UpworkApplyService $apply): JsonResponse
    {
        $this->authorize('manage-upwork');

        $data = $request->validate([
            'token' => ['required', 'string', 'size:48'],
            'confirm' => ['accepted'],
            'connects' => ['required', 'integer', 'min:0', 'max:1000'],
        ], ['confirm.accepted' => 'Confirm that the proposal should be sent to Upwork.', 'connects.required' => 'Enter the Connects this job costs. Upwork shows the number on the job.']);

        $proposal = $apply->apply($upworkProposal, $data['token'], $request->user(), (int) $data['connects']);

        // Not sent: refused (back to Approved) or outcome unknown (submission_unknown).
        return $proposal->status === UpworkProposalStatus::Sent
            ? $this->respond($proposal, 'Proposal sent to Upwork.')
            : response()->json([
                'data' => new UpworkProposalResource($this->proposals->find($proposal->id)),
                'message' => $proposal->submission_error ?? 'The proposal was not sent.',
                'errors' => ['apply' => [$proposal->submission_error ?? 'The proposal was not sent.']],
            ], 422);
    }

    private function respond(UpworkProposal $proposal, string $message): JsonResponse
    {
        return response()->json([
            'data' => new UpworkProposalResource($this->proposals->find($proposal->id)),
            'message' => $message,
        ]);
    }
}
