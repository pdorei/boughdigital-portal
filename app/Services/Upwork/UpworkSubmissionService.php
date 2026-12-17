<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\UpworkClaudeTask;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\UpworkProposal;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Claude\RoutineClient;
use App\Services\Claude\RoutineFireException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Submitting an approved proposal through the Claude apply task.
 *
 * Robert presses Apply and confirms; start() then issues a single-use submit
 * token (20 minutes, stored only as a SHA-256 hash), marks the proposal
 * "submitting" and fires the apply task with "proposal_id=<id>
 * submit_token=<token>". The task reads the proposal with that token
 * (forSubmission) and reports the result with it (report), which consumes it.
 *
 * start() is the only code that fires the apply task for a proposal. Only one
 * proposal may be submitting at a time. No report within 20 minutes makes the
 * result unknown: it is never assumed sent, and nothing can be retried until
 * Robert has checked Upwork.
 */
class UpworkSubmissionService
{
    private const INVALID = 'This submission is not valid: the proposal is not waiting for submission, or the token is wrong, used or expired. Stop and do nothing on Upwork.';

    public function __construct(
        private UpworkSettingsService $settings,
        private UpworkProposalService $proposals,
        private RoutineClient $routines,
        private ActivityLogger $activity,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('submit_via_claude', false);
    }

    /**
     * Why Apply is not possible for this proposal now, or null.
     */
    public function blockedReason(UpworkProposal $proposal): ?string
    {
        if (! $this->enabled()) {
            return 'Submitting through Claude is switched off (Automation).';
        }

        if (! in_array($proposal->status, [UpworkProposalStatus::Approved, UpworkProposalStatus::Failed], true)) {
            return 'Only an approved proposal (or one whose submission failed) can be applied.';
        }

        if (! $this->routines->configured(UpworkClaudeTask::Apply)) {
            return 'Set up the Upwork apply task in Connections first.';
        }

        if (UpworkProposal::query()->where('status', UpworkProposalStatus::Submitting)->whereKeyNot($proposal->id)->exists()) {
            return 'Another proposal is being submitted. Wait for its result first.';
        }

        return $this->proposals->connectsBlockedReason($this->settings->settings()['bidding']);
    }

    /**
     * Robert confirmed Apply in the portal: issue the token and fire once.
     */
    public function start(UpworkProposal $proposal, User $user): UpworkProposal
    {
        $this->expireStale();

        $started = Cache::lock('upwork:submission-start', 60)->get(function () use ($proposal, $user): UpworkProposal {
            $proposal->refresh();

            if ($reason = $this->blockedReason($proposal)) {
                throw ValidationException::withMessages(['status' => $reason]);
            }

            $previous = $proposal->status;
            $token = Str::random(48);

            $proposal->forceFill([
                'status' => UpworkProposalStatus::Submitting,
                'submit_token_hash' => hash('sha256', $token),
                'submit_token_expires_at' => now()->addMinutes((int) config('upwork.submission.token_minutes', 20)),
                'submit_token_used_at' => null,
                'submission_started_at' => now(),
                'submission_error' => null,
                'submission_checked_at' => null,
                'submission_checked_by' => null,
                'claude_session_id' => null,
                'claude_session_url' => null,
                'upwork_proposal_id' => null,
                'preview_bid' => null,
                'preview_connects' => null,
            ])->save();

            $this->log(ActivityEvent::UpworkProposalSubmitStarted, $proposal, $user);

            try {
                $result = $this->routines->fire(UpworkClaudeTask::Apply, "proposal_id={$proposal->id} submit_token={$token}");
            } catch (RoutineFireException $exception) {
                if ($exception->sessionMayExist()) {
                    // The task may be running: keep the token valid and wait for
                    // its report (or the 20-minute timeout).
                    $proposal->forceFill(['submission_error' => $exception->getMessage()])->save();

                    return $proposal;
                }

                // Nothing started: undo, so the proposal can be applied again.
                $proposal->forceFill([
                    'status' => $previous,
                    'submit_token_hash' => null,
                    'submit_token_expires_at' => null,
                    'submission_started_at' => null,
                    'submission_error' => $exception->getMessage(),
                ])->save();

                throw ValidationException::withMessages(['status' => $exception->getMessage()]);
            }

            $proposal->forceFill([
                'claude_session_id' => $result->sessionId,
                'claude_session_url' => $result->sessionUrl,
            ])->save();

            return $proposal;
        });

        if ($started === false) {
            throw ValidationException::withMessages(['status' => 'Another submission is starting. Try again in a moment.']);
        }

        return $started;
    }

    /**
     * What the apply task submits, only while the token is valid.
     *
     * @return array<string, mixed>
     */
    public function forSubmission(int $proposalId, string $token): array
    {
        $proposal = $this->proposalForToken($proposalId, $token, allowLate: false);
        $job = $proposal->job;

        return [
            'proposal_id' => $proposal->id,
            'job' => [
                'title' => $job->title,
                'url' => $job->url,
                'upwork_job_id' => $job->upwork_job_id,
            ],
            'bid_type' => $proposal->bid_type->value,
            'bid_amount' => (float) $proposal->bid_amount,
            'bid_label' => '$'.number_format((float) $proposal->bid_amount, 2).($proposal->bid_type->value === 'hourly' ? ' per hour' : ' fixed price'),
            // We do not store our own duration: this is what the client posted.
            'project_duration' => $job->duration,
            'cover_letter' => (string) $proposal->cover_letter,
            'screening_answers' => array_values(array_map(fn (array $item) => ['question' => (string) ($item['question'] ?? ''), 'answer' => (string) ($item['answer'] ?? '')], $proposal->screening_answers ?? [])),
            'apply_as' => 'freelancer',
            'freelancer_name' => config('upwork.submission.freelancer_name'),
            'boost' => false,
            'token_expires_at' => $proposal->submit_token_expires_at?->toISOString(),
            'rules' => 'Use exactly these values. Do not change a word. Apply as the freelancer, not an agency. No boost. Create ONE preview and confirm it once. Then call report_proposal_submission.',
        ];
    }

    /**
     * The apply task's result. Consumes the token.
     *
     * @param  array{upwork_proposal_id?: ?string, connects_spent?: ?int, preview_bid?: float|int|null, preview_connects?: ?int, error_message?: ?string}  $details
     */
    public function report(int $proposalId, string $token, string $outcome, array $details): UpworkProposal
    {
        return DB::transaction(function () use ($proposalId, $token, $outcome, $details): UpworkProposal {
            $proposal = $this->proposalForToken($proposalId, $token, allowLate: true, lock: true);
            $connects = isset($details['connects_spent']) ? (int) $details['connects_spent'] : null;
            $error = filled($details['error_message'] ?? null) ? Str::limit((string) $details['error_message'], 1000) : null;

            $proposal->forceFill([
                'submit_token_used_at' => now(),
                'upwork_proposal_id' => isset($details['upwork_proposal_id']) ? Str::limit((string) $details['upwork_proposal_id'], 255, '') : null,
                'preview_bid' => $details['preview_bid'] ?? null,
                'preview_connects' => $details['preview_connects'] ?? null,
                'submission_error' => $outcome === 'sent' ? null : ($error ?? ($outcome === 'failed' ? 'The apply task reported a failure without a message.' : null)),
            ]);

            match ($outcome) {
                'sent' => $proposal->forceFill([
                    'status' => UpworkProposalStatus::Sent,
                    'sent_at' => now(),
                    'connects_spent' => $connects,
                ]),
                'needs_confirmation' => $proposal->forceFill(['status' => UpworkProposalStatus::NeedsConfirmation]),
                default => $proposal->forceFill(['status' => UpworkProposalStatus::Failed]),
            };

            $proposal->save();

            if ($outcome === 'sent') {
                $proposal->job->forceFill(['status' => UpworkJobStatus::ProposalSent])->save();

                if ($connects) {
                    $this->settings->adjustConnectsBalance($connects);
                }
            }

            $this->log(ActivityEvent::UpworkProposalSubmissionReported, $proposal, null, [
                'outcome' => $outcome,
                'connects_spent' => $connects,
                'upwork_proposal_id' => $proposal->upwork_proposal_id,
            ]);

            return $proposal;
        });
    }

    /**
     * Robert checked Upwork after "needs confirmation" or an unknown result,
     * and the proposal was not sent. It becomes Failed, which can be retried.
     */
    public function markNotSent(UpworkProposal $proposal, User $user): UpworkProposal
    {
        if (! in_array($proposal->status, [UpworkProposalStatus::NeedsConfirmation, UpworkProposalStatus::SubmissionUnknown], true)) {
            throw ValidationException::withMessages(['status' => 'Only a proposal that needs confirmation or has an unknown result can be marked as not sent.']);
        }

        $proposal->forceFill([
            'status' => UpworkProposalStatus::Failed,
            'submission_error' => 'Checked on Upwork by '.$user->name.': not sent.',
            'submission_checked_at' => now(),
            'submission_checked_by' => $user->id,
        ])->save();

        $this->log(ActivityEvent::UpworkProposalSubmissionChecked, $proposal, $user, ['result' => 'not_sent']);

        return $proposal;
    }

    /**
     * Submissions with no report before the token expired. Never assumed sent.
     */
    public function expireStale(): int
    {
        return UpworkProposal::query()
            ->where('status', UpworkProposalStatus::Submitting)
            ->where('submit_token_expires_at', '<', now())
            ->update([
                'status' => UpworkProposalStatus::SubmissionUnknown,
                'submission_error' => 'No result from the apply task within '.config('upwork.submission.token_minutes', 20).' minutes. Check Upwork before retrying.',
                'updated_at' => now(),
            ]);
    }

    /**
     * The proposal the token belongs to. Every failure gives the same answer,
     * so a caller learns nothing about which check failed.
     */
    private function proposalForToken(int $proposalId, string $token, bool $allowLate, bool $lock = false): UpworkProposal
    {
        $query = UpworkProposal::query()->with('job');
        $proposal = ($lock ? $query->lockForUpdate() : $query)->find($proposalId);

        $statuses = $allowLate
            ? [UpworkProposalStatus::Submitting, UpworkProposalStatus::SubmissionUnknown]
            : [UpworkProposalStatus::Submitting];
        $deadline = $allowLate
            ? $proposal?->submission_started_at?->copy()->addMinutes((int) config('upwork.submission.late_report_minutes', 120))
            : $proposal?->submit_token_expires_at;

        $valid = $proposal
            && in_array($proposal->status, $statuses, true)
            && filled($proposal->submit_token_hash)
            && $token !== ''
            && hash_equals($proposal->submit_token_hash, hash('sha256', $token))
            && $proposal->submit_token_used_at === null
            && $deadline !== null && $deadline->isFuture();

        if (! $valid) {
            throw ValidationException::withMessages(['submit_token' => self::INVALID]);
        }

        return $proposal;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function log(ActivityEvent $event, UpworkProposal $proposal, ?User $user, array $details = []): void
    {
        $this->activity->log($event, null, $user, $proposal, [
            'job_title' => $proposal->job->title,
            'upwork_job_id' => $proposal->job->upwork_job_id,
            'bid_amount' => $proposal->bid_amount,
            ...$details,
        ]);
    }
}
