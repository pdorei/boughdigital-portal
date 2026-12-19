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
 * Nothing is ever sent without a person: Apply is off by default (Automation
 * settings), needs a single-use token issued for that proposal a moment
 * before, and the confirm modal posts the token back. Every gate is checked
 * on the server:
 *
 * - Apply switched on, real API (not fixtures), Upwork connected
 * - the schema-check lock open for "apply" (UpworkSchemaCheck)
 * - exactly one freelancer organization (never an agency, see the submitter)
 * - the proposal approved, not expired, with a bid and Upwork's job type
 * - no rate-limit cooldown, budget left, Connects cap and floor respected
 * - no other proposal being sent (one at a time: a cache lock plus the
 *   "submitting" status, with the proposal row locked while it changes)
 *
 * Only an explicit SUCCESS from Upwork marks the proposal sent. A failure,
 * an error code, PENDING or an exception puts it back to Approved with the
 * reason, so a person checks Upwork before trying again.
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
            return 'Apply is switched off. Turn it on in Upwork > Automation to send proposals from here.';
        }

        if (UpworkDriver::problem() || UpworkDriver::usesFixtures()) {
            return UpworkDriver::problem() ?? 'Fixture mode (UPWORK_DRIVER=fake) cannot send proposals.';
        }

        if (! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected()) {
            return 'Upwork is not connected.';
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
            return 'Upwork\'s job type is unknown (job details were not fetched), so the bid cannot be sent safely. Send it in Upwork instead.';
        }

        if ($proposal->proposal_type !== $proposal->bid_type->value) {
            return 'The bid type does not match the job type Upwork reported.';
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

        $token = Str::random(48);

        $expiresAt = DB::transaction(function () use ($proposal, $token) {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            $this->failIf($this->blockedReason($locked));

            $expiresAt = now()->addMinutes(self::TOKEN_TTL_MINUTES);
            $locked->forceFill([
                'submit_token_hash' => hash('sha256', $token),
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
                'sends_as' => $identity['organization_title'] ?: 'your freelancer profile',
            ],
        ];
    }

    /**
     * Step 2: the person confirmed. Spends the token and sends the proposal.
     */
    public function apply(UpworkProposal $proposal, string $token, User $user): UpworkProposal
    {
        $lock = Cache::lock(self::LOCK, 120);

        if (! $lock->get()) {
            $this->failIf('Another proposal is being sent. Try again in a moment.');
        }

        try {
            $identity = DB::transaction(function () use ($proposal, $token) {
                $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

                if (! $this->tokenMatches($locked, $token)) {
                    $this->failIf('This confirmation has expired or was already used. Open Apply again.');
                }

                $this->failIf($this->blockedReason($locked));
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
                ])->save();

                return $identity;
            });

            $proposal->refresh();

            try {
                $result = $this->submitter->submit($proposal, $identity);
            } catch (UpworkApplyBlocked $exception) {
                return $this->fail($proposal, $user, $exception->getMessage());
            } catch (UpworkApiException|UpworkRateLimitedException|UpworkAuthenticationException|UpworkScopeException $exception) {
                if ($exception instanceof UpworkAuthenticationException) {
                    $this->integrations->markError(PlatformIntegrationProvider::Upwork, $exception->getMessage());
                }

                return $this->fail($proposal, $user, 'Upwork did not accept the request: '.$exception->getMessage().' Check Upwork before trying again.');
            } catch (Throwable $exception) {
                $this->fail($proposal, $user, 'Sending failed unexpectedly. Check Upwork before trying again.');

                throw $exception;
            }

            if ($result['status'] === 'SUCCESS' && in_array($result['error'], [null, 'OK'], true) && $result['proposal_id'] !== null) {
                return $this->succeed($proposal, $user, $result['proposal_id']);
            }

            $reason = match (true) {
                $result['status'] === 'PENDING' => 'Upwork answered PENDING, so it is not known whether the proposal was sent. Check Upwork before trying again.',
                filled($result['error']) && $result['error'] !== 'OK' => 'Upwork refused the proposal ('.$result['error'].').',
                default => 'Upwork did not confirm the proposal (status '.($result['status'] ?? 'missing').'). Check Upwork before trying again.',
            };

            return $this->fail($proposal, $user, $reason, $result['error']);
        } finally {
            $lock->release();
        }
    }

    /**
     * Puts proposals left "submitting" by a crash back to Approved, so they
     * neither block Apply forever nor get sent twice without a person looking.
     */
    public function releaseStale(): int
    {
        return UpworkProposal::query()
            ->where('status', UpworkProposalStatus::Submitting)
            ->where('submission_started_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update([
                'status' => UpworkProposalStatus::Approved->value,
                'submission_error' => 'The last submission did not finish. Check Upwork before trying again.',
                'updated_at' => now(),
            ]);
    }

    private function tokenMatches(UpworkProposal $proposal, string $token): bool
    {
        return filled($proposal->submit_token_hash)
            && $proposal->submit_token_used_at === null
            && $proposal->submit_token_expires_at !== null
            && $proposal->submit_token_expires_at->isFuture()
            && hash_equals((string) $proposal->submit_token_hash, hash('sha256', $token));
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
        });

        $proposal->refresh();
        $this->log(ActivityEvent::UpworkProposalSubmitted, $proposal, $user, ['upwork_proposal_id' => $upworkProposalId]);

        return $proposal;
    }

    /**
     * Back to Approved with the reason; never marked sent.
     */
    private function fail(UpworkProposal $proposal, User $user, string $reason, ?string $code = null): UpworkProposal
    {
        DB::transaction(function () use ($proposal, $reason): void {
            UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id)->forceFill([
                'status' => UpworkProposalStatus::Approved,
                'submission_error' => mb_substr($reason, 0, 1000),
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
            'job_title' => $proposal->job->title,
            'upwork_job_id' => $proposal->job->upwork_job_id,
            'bid_amount' => $proposal->bid_amount,
            ...$details,
        ]);
    }

    private function failIf(?string $reason): void
    {
        if ($reason !== null) {
            throw ValidationException::withMessages(['apply' => $reason]);
        }
    }
}
