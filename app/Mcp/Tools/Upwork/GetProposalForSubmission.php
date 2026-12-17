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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_proposal_for_submission')]
#[Description('The approved proposal to submit: job link, bid, duration, cover letter and screening answers. Works only with the proposal_id and submit_token from the task message, while the proposal is waiting for submission and within 20 minutes. Any error means: stop, do nothing on Upwork.')]
#[IsReadOnly]
class GetProposalForSubmission extends Tool
{
    use RunsUpworkTool;

    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_id' => $schema->integer()->required(),
            'submit_token' => $schema->string()->required(),
        ];
    }

    public function handle(Request $request, UpworkSubmissionService $submissions)
    {
        return $this->runTool('get_proposal_for_submission', function () use ($request, $submissions): array {
            $data = Validator::make($request->all(), [
                'proposal_id' => ['required', 'integer', 'min:1'],
                'submit_token' => ['required', 'string', 'max:200'],
            ])->validate();

            $payload = $submissions->forSubmission((int) $data['proposal_id'], $data['submit_token']);

            return [UpworkProposal::query()->find($payload['proposal_id']), $payload];
        }, fn () => UpworkProposal::query()->find((int) $request->get('proposal_id')));
    }
}
