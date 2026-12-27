<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\UpworkProposal;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\Client\UpworkScopeException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Apply: sends one approved proposal to Upwork through createJobProposal.
 *
 * Nothing is ever sent without a person: Apply is off by default (Search settings
 * settings), needs a single-use token issued for that proposal a moment
 * before, and the confirm modal posts the token back. Every gate is checked
 * on the server:
 *
 * - Apply switched on, real API (not fixtures), Upwork connected
 * - the schema-check lock open for "apply" (UpworkSchemaCheck)
 * - exactly one freelancer organization (never an agency, see the submitter)
 * - the proposal approved, not expired, with a bid and the job type Upwork
 *   confirmed in the job details
 * - the content unchanged since approval: the token is hashed together with
 *   contentHash(), and approved_content_hash must match it
 * - no rate-limit cooldown, budget left, Connects cap and floor respected
 * - the Connects cost entered by the person (the API does not tell it) fits the
 *   balance and what is left of the daily limit
 * - no other proposal being sent (one at a time: a cache lock plus the
 *   "submitting" status, with the proposal row locked while it changes)
 *
 * Outcomes:
 * - explicit SUCCESS with a newProposalId: Sent.
 * - explicit refusal (FAILURE or an error code in the answer, or Upwork
 *   refusing the request itself: rate limit, rejected token, missing scope),
 *   or a check that stopped it before anything was sent: back to Approved.
 * - anything else (PENDING, SUCCESS without an id, no answer, a timeout or
 *   connection error, a server error, a crash): submission_unknown. Upwork
 *   may have the proposal, so it cannot be sent again until a person checks
 *   Upwork and records "It was sent" or "It wasn't sent". A newProposalId is
 *   kept when Upwork gave one.
 */
class UpworkApplyService
{
    public const TOKEN_TTL_MINUTES = 5;

    /** A submission still "submitting" after this long did not finish. */
    public const STALE_MINUTES = 15;

    private const LOCK = 'upwork:apply';

    public function __construct(
        private UpworkSettingsService $settings,
        private PlatformIntegrationService $integrations,
        private UpworkApiBudget $budget,
        private UpworkSchemaCheck $schema,
        private UpworkProposalSubmitter $submitter,
        private UpworkProposalService $proposals,
        private UpworkLeadService $leads,
        private UpworkConnects $connects,
        private ActivityLogger $activity,
    ) {}

    /**
     * Whether Apply is switched on (memoised per request for list resources).
     */
    public function enabled(): bool
    {
        return once(fn (): bool => (bool) $this->settings->get('apply.enabled', false));
    }

    /**
     * Why this proposal cannot be sent now, from stored state only (no
     * Upwork call), or null.
     */
    public function blockedReason(UpworkProposal $proposal): ?string
    {
        if (! $this->enabled()) {
            return 'Sending through Upwork is switched off. Turn it on in Upwork > Search settings to send proposals from here.';
        }

        if (UpworkDriver::problem() || UpworkDriver::usesFixtures()) {
            return UpworkDriver::problem() ?? 'Fixture mode (UPWORK_DRIVER=fake) cannot send proposals.';
        }

        if (! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected()) {
            return 'Upwork is not connected.';
        }

        if ($reason = $this->proposalBlockedReason($proposal)) {
            return $reason;
        }

        if ($until = $this->budget->coolingDownUntil()) {
            return 'Upwork rate limit: wait until '.$until->setTimezone(config('upwork.timezone'))->format('H:i').'.';
        }

        if (! $this->budget->allows('submit')) {
            return 'Today\'s Upwork API budget is used up.';
        }

        if ($blocked = $this->proposals->connectsBlockedReason($this->settings->get('bidding', []))) {
            return $blocked;
        }

        $busy = UpworkProposal::query()->where('status', UpworkProposalStatus::Submitting)->whereKeyNot($proposal->id)->exists();

        return $busy ? 'Another proposal is being sent. Try again in a moment.' : null;
    }

    /**
     * Why this proposal itself cannot be sent, whatever the settings: its
     * status, expiry, bid, job type and approved content. Shown in the
     * drawer; Copy all and open in Upwork still works.
     */
    public function proposalBlockedReason(UpworkProposal $proposal): ?string
    {
        if ($proposal->status === UpworkProposalStatus::SubmissionUnknown) {
            return 'Upwork may already have this proposal. Check the job on Upwork, then record whether it was sent.';
        }

        if ($proposal->status !== UpworkProposalStatus::Approved) {
            return 'Only an approved proposal can be sent.';
        }

        if ($proposal->expires_at && $proposal->expires_at->isPast()) {
            return 'This proposal has expired.';
        }

        if ($proposal->bid_amount === null || (float) $proposal->bid_amount <= 0) {
            return 'Set the bid before sending.';
        }

        if ($proposal->proposal_type === null) {
            return 'Job type not confirmed by Upwork.';
        }

        if ($proposal->proposal_type !== $proposal->bid_type->value) {
            return 'The bid type does not match the job type Upwork confirmed.';
        }

        if ($proposal->approved_content_hash === null) {
            // Approved before sends were tied to the approved text.
            return 'This approval does not record the approved text. Approve it again before sending.';
        }

        if (! hash_equals($proposal->approved_content_hash, $proposal->contentHash())) {
            return 'The proposal changed after it was approved. Approve it again before sending.';
        }

        return null;
    }

    /**
     * Step 1: checks every gate (the schema lock and identity may each make
     * one counted call) and issues a single-use token for this proposal.
     *
     * @return array{token: string, expires_at: string, summary: array<string, mixed>}
     */
    public function issueToken(UpworkProposal $proposal): array
    {
        $this->releaseStale();

        $proposal->refresh();
        $this->failIf($this->blockedReason($proposal));

        try {
            $this->failIf($this->schema->lockReason('apply'));
            $identity = $this->submitter->identity();
        } catch (UpworkApplyBlocked $exception) {
            $this->failIf($exception->getMessage());
        } catch (UpworkApiException|UpworkRateLimitedException|UpworkAuthenticationException|UpworkScopeException $exception) {
            $this->failIf('Could not check Upwork before sending: '.$exception->getMessage());
        }

        $this->connects->refresh();
        $token = Str::random(48);

        $expiresAt = DB::transaction(function () use ($proposal, $token) {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            $this->failIf($this->blockedReason($locked));

            $expiresAt = now()->addMinutes(self::TOKEN_TTL_MINUTES);
            $locked->forceFill([
                // Bound to the approved content: any change makes the token useless.
                'submit_token_hash' => $this->tokenHash($token, $locked),
                'submit_token_expires_at' => $expiresAt,
                'submit_token_used_at' => null,
            ])->save();

            return $expiresAt;
        });

        $job = $proposal->job;

        return [
            'token' => $token,
            'expires_at' => $expiresAt->toISOString(),
            'summary' => [
                'job_title' => $job->title,
                'client_url' => $job->url,
                'proposal_type' => $proposal->proposal_type,
                'bid_amount' => (float) $proposal->bid_amount,
                'screening_answers' => count($proposal->screening_answers ?? []),
                // Exactly what will be sent, for the confirm modal.
                'cover_letter' => (string) $proposal->cover_letter,
                'answers' => array_values(array_map(fn (array $item) => ['question' => (string) ($item['question'] ?? ''), 'answer' => (string) ($item['answer'] ?? '')], $proposal->screening_answers ?? [])),
                'connects' => $this->connectsSummary(),
                'sends_as' => $identity['organization_title'] ?: 'your freelancer profile',
            ],
        ];
    }

    /**
     * Step 2: the person confirmed, with the Connects cost they saw on the job. Spends the token and sends the
     * proposal. The cost counts towards the daily limit from this moment, also while the outcome is unknown.
     */
    public function apply(UpworkProposal $proposal, string $token, User $user, int $connects): UpworkProposal
    {
        $lock = Cache::lock(self::LOCK, 120);

        if (! $lock->get()) {
            $this->failIf('Another proposal is being sent. Try again in a moment.');
        }

        try {
            $identity = DB::transaction(function () use ($proposal, $token, $connects) {
                $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

                if (! $this->tokenMatches($locked, $token)) {
                    $this->failIf('This confirmation has expired or was already used. Open Apply again.');
                }

                $this->failIf($this->blockedReason($locked));
                $this->failIf($this->connectsRefusal($connects), 'connects');
                $this->failIf($this->schema->storedLockReason('apply'));

                $identity = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting('apply_identity');
                if (! is_array($identity) || blank($identity['organization_id'] ?? null)) {
                    $this->failIf('The freelancer identity is not known. Open Apply again.');
                }

                $locked->forceFill([
                    'submit_token_used_at' => now(),
                    'status' => UpworkProposalStatus::Submitting,
                    'submission_started_at' => now(),
                    'submission_error' => null,
                    'connects_spent' => $connects,
                ])->save();

                return $identity;
            });

            $proposal->refresh();

            try {
                $result = $this->submitter->submit($proposal, $identity);
            } catch (UpworkApplyBlocked|UpworkBudgetExceededException $exception) {
                // Stopped before anything was sent.
                return $this->fail($proposal, $user, $exception->getMessage());
            } catch (UpworkRateLimitedException|UpworkAuthenticationException|UpworkScopeException $exception) {
                // Upwork refused the request itself, so the proposal was not created.
                if ($exception instanceof UpworkAuthenticationException) {
                    $this->integrations->markError(PlatformIntegrationProvider::Upwork, $exception->getMessage());
                }

                return $this->fail($proposal, $user, 'Upwork refused the request: '.$exception->getMessage());
            } catch (UpworkApiException $exception) {
                // Timeout, connection error, server error or an unclear GraphQL error.
                return $this->unknown($proposal, $user, 'We couldn\'t confirm whether Upwork received it ('.$exception->getMessage().'). Check the job on Upwork, then record whether it was sent.');
            } catch (Throwable $exception) {
                $this->unknown($proposal, $user, 'Sending stopped unexpectedly, so we couldn\'t confirm whether Upwork received it. Check the job on Upwork, then record whether it was sent.');

                throw $exception;
            }

            if ($result['status'] === 'SUCCESS' && in_array($result['error'], [null, 'OK'], true) && $result['proposal_id'] !== null) {
                return $this->succeed($proposal, $user, $result['proposal_id']);
            }

            if ($result['status'] === 'FAILURE' || (filled($result['error']) && $result['error'] !== 'OK')) {
                return $this->fail($proposal, $user, 'Upwork refused the proposal ('.($result['error'] ?: 'FAILURE').').', $result['error']);
            }

            $reason = $result['status'] === 'PENDING'
                ? 'Upwork answered PENDING, so we couldn\'t confirm whether it was sent. Check the job on Upwork, then record whether it was sent.'
                : 'Upwork did not confirm the proposal (status '.($result['status'] ?? 'missing').'), so we couldn\'t confirm whether it was sent. Check the job on Upwork, then record whether it was sent.';

            return $this->unknown($proposal, $user, $reason, $result['proposal_id']);
        } finally {
            $lock->release();
        }
    }

    /**
     * A send left "submitting" by a crash may have reached Upwork: after 15
     * minutes it becomes submission_unknown (never back to Approved), so it
     * stops blocking other sends but cannot be sent again until a person
     * checks Upwork.
     */
    public function releaseStale(): int
    {
        return UpworkProposal::query()
            ->where('status', UpworkProposalStatus::Submitting)
            ->where('submission_started_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update([
                'status' => UpworkProposalStatus::SubmissionUnknown->value,
                'submission_error' => 'The send did not finish, so we couldn\'t confirm whether Upwork received it. Check the job on Upwork, then record whether it was sent.',
                'updated_at' => now(),
            ]);
    }

    private function tokenHash(string $token, UpworkProposal $proposal): string
    {
        return hash('sha256', $token.'|'.$proposal->contentHash());
    }

    private function tokenMatches(UpworkProposal $proposal, string $token): bool
    {
        return filled($proposal->submit_token_hash)
            && $proposal->submit_token_used_at === null
            && $proposal->submit_token_expires_at !== null
            && $proposal->submit_token_expires_at->isFuture()
            && hash_equals((string) $proposal->submit_token_hash, $this->tokenHash($token, $proposal));
    }

    private function succeed(UpworkProposal $proposal, User $user, string $upworkProposalId): UpworkProposal
    {
        DB::transaction(function () use ($proposal, $upworkProposalId): void {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            $locked->forceFill([
                'status' => UpworkProposalStatus::Sent,
                'sent_at' => now(),
                'upwork_proposal_id' => $upworkProposalId,
                'submission_error' => null,
            ])->save();
            $locked->job->forceFill(['status' => UpworkJobStatus::ProposalSent])->save();
            $this->settings->adjustConnectsBalance((int) $locked->connects_spent);
        });

        $this->connects->forget();
        $proposal->refresh();
        $this->log(ActivityEvent::UpworkProposalSubmitted, $proposal, $user, ['upwork_proposal_id' => $upworkProposalId, 'connects_spent' => $proposal->connects_spent]);
        $this->leads->sent($proposal, $user);

        return $proposal;
    }

    /**
     * Upwork may have it: submission_unknown, keeping any newProposalId.
     * Sending stays blocked until a person records what happened.
     */
    private function unknown(UpworkProposal $proposal, User $user, string $reason, ?string $upworkProposalId = null): UpworkProposal
    {
        DB::transaction(function () use ($proposal, $reason, $upworkProposalId): void {
            UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id)->forceFill(array_filter([
                'status' => UpworkProposalStatus::SubmissionUnknown,
                'submission_error' => mb_substr($reason, 0, 1000),
                'upwork_proposal_id' => $upworkProposalId,
            ], fn ($value) => $value !== null))->save();
        });

        $proposal->refresh();
        $this->log(ActivityEvent::UpworkProposalSubmissionUnknown, $proposal, $user, ['upwork_proposal_id' => $upworkProposalId]);

        return $proposal;
    }

    /**
     * Back to Approved with the reason: Upwork explicitly refused it, or it
     * was stopped before anything was sent. Never marked sent.
     */
    private function fail(UpworkProposal $proposal, User $user, string $reason, ?string $code = null): UpworkProposal
    {
        DB::transaction(function () use ($proposal, $reason): void {
            UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id)->forceFill([
                'status' => UpworkProposalStatus::Approved,
                'submission_error' => mb_substr($reason, 0, 1000),
                // Nothing was sent, so nothing was spent.
                'connects_spent' => null,
            ])->save();
        });

        $proposal->refresh();
        $this->log(ActivityEvent::UpworkProposalSubmitFailed, $proposal, $user, ['error_code' => $code]);

        return $proposal;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function log(ActivityEvent $event, UpworkProposal $proposal, User $user, array $details): void
    {
        $this->activity->log($event, null, $user, $proposal, [
            'bid_amount' => $proposal->bid_amount,
            ...$details,
        ]);
    }

    /** @return array{balance: ?int, source: ?string, used_today: int, daily_limit: ?int} */
    private function connectsSummary(): array
    {
        $balance = $this->connects->balance();
        $limit = (int) $this->settings->get('bidding.daily_connects_cap', 0);

        return ['balance' => $balance['amount'], 'source' => $balance['source'], 'used_today' => $this->proposals->connectsUsedToday(), 'daily_limit' => $limit > 0 ? $limit : null];
    }

    private function connectsRefusal(int $cost): ?string
    {
        ['balance' => $balance, 'used_today' => $used, 'daily_limit' => $limit] = $this->connectsSummary();

        return match (true) {
            $balance !== null && $cost > $balance => "This job costs {$cost} Connects and the balance is {$balance}. Nothing was sent.",
            $limit !== null && $used + $cost > $limit => "This job costs {$cost} Connects. {$used} of today's limit of {$limit} are already used, so nothing was sent.",
            default => null,
        };
    }

    private function failIf(?string $reason, string $field = 'apply'): void
    {
        if ($reason !== null) {
            throw ValidationException::withMessages([$field => $reason]);
        }
    }
}
