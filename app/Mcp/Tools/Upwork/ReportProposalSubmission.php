<?php

namespace App\Mcp\Tools\Upwork;

use App\Models\UpworkProposal;
use App\Services\Upwork\UpworkSubmissionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('report_proposal_submission')]
#[Description('Report the result of submitting the proposal, once. outcome: "sent" (with upwork_proposal_id and connects_spent), "needs_confirmation" (confirming needs a person), or "failed" (with the exact error_message). Uses up the submit_token.')]
class ReportProposalSubmission extends Tool
{
    use RunsUpworkTool;

    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_id' => $schema->integer()->required(),
            'submit_token' => $schema->string()->required(),
            'outcome' => $schema->string()->enum(['sent', 'needs_confirmation', 'failed'])->required(),
            'details' => $schema->object([
                'upwork_proposal_id' => $schema->string(),
                'connects_spent' => $schema->integer(),
                'preview_bid' => $schema->number(),
                'preview_connects' => $schema->integer(),
                'error_message' => $schema->string(),
            ]),
        ];
    }

    public function handle(Request $request, UpworkSubmissionService $submissions)
    {
        return $this->runTool('report_proposal_submission', function () use ($request, $submissions): array {
            $data = Validator::make($request->all(), [
                'proposal_id' => ['required', 'integer', 'min:1'],
                'submit_token' => ['required', 'string', 'max:200'],
                'outcome' => ['required', 'in:sent,needs_confirmation,failed'],
                'details' => ['nullable', 'array'],
                'details.upwork_proposal_id' => ['nullable', 'string', 'max:255'],
                'details.connects_spent' => ['nullable', 'integer', 'min:0', 'max:1000'],
                'details.preview_bid' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
                'details.preview_connects' => ['nullable', 'integer', 'min:0', 'max:1000'],
                'details.error_message' => ['nullable', 'string', 'max:2000'],
            ])->validate();

            $proposal = $submissions->report((int) $data['proposal_id'], $data['submit_token'], $data['outcome'], $data['details'] ?? []);

            return [$proposal, ['proposal_id' => $proposal->id, 'status' => $proposal->status->value, 'recorded' => true]];
        }, fn () => UpworkProposal::query()->find((int) $request->get('proposal_id')));
    }
}
