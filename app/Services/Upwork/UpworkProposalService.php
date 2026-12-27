<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\UpworkDecisionOutcome;
use App\Enums\UpworkDecisionStage;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\UpworkSample;
use App\Models\User;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\Upwork\Enrichers\ProposalEnricher;
use App\Support\Pagination;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Drafts proposals for accepted jobs and handles the human steps after that.
 * Nothing here submits to Upwork: a person approves the draft, then either
 * pastes it into Upwork and marks it as sent, or confirms Apply
 * (UpworkApplyService) when that is switched on.
 *
 * Every draft and every edit passes through ContactDetailsSanitizer before it
 * is saved: contact details are removed, and a flag says what was removed.
 *
 * Drafts use the freelancer profile (UpworkProfileService::context): the
 * summary, up to 2 won proposals and up to 3 client-safe samples.
 *
 * Approval is bound to the content: approve() stores contentHash(), and any
 * edit of the bid, letter or answers returns the proposal to Pending.
 */
class UpworkProposalService
{
    public const MIN_WORDS = 150;

    public const MAX_WORDS = 220;

    private const ANSWERS_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'answers' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => ['question' => ['type' => 'string'], 'answer' => ['type' => 'string']],
                    'required' => ['question', 'answer'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['answers'],
        'additionalProperties' => false,
    ];

    /**
     * @param  iterable<ProposalEnricher>  $enrichers  tagged ProposalEnricher::TAG (none yet)
     */
    public function __construct(
        private UpworkSettingsService $settings,
        private ClaudeClient $claude,
        private UpworkPromptBuilder $prompts,
        private UpworkPrompts $versions,
        private ActivityLogger $activity,
        private ContactDetailsSanitizer $sanitizer,
        private UpworkProfileService $profile,
        private UpworkLeadService $leads,
        private iterable $enrichers = [],
    ) {}

    /**
     * @param  array<string, mixed>  $filters  status (or "open"), page, per_page
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $status = $filters['status'] ?? 'open';

        $query = UpworkProposal::query()
            ->with(['job.latestDecision', 'job.category:id,name,slug', 'approver:id,name'])
            ->when($status === 'open', fn (Builder $q) => $q->whereIn('status', UpworkProposalStatus::open()))
            ->when($status !== 'open' && $status !== 'all', fn (Builder $q) => $q->where('status', $status));

        in_array($status, ['open', UpworkProposalStatus::Pending->value, UpworkProposalStatus::Approved->value, UpworkProposalStatus::SubmissionUnknown->value], true)
            ? $query->orderBy('target_send_at')->orderBy('id')
            : $query->orderByDesc('updated_at')->orderByDesc('id');

        return Pagination::paginate($query, $filters);
    }

    public function find(int $id): UpworkProposal
    {
        $proposal = UpworkProposal::query()->with(['job.latestDecision', 'job.decisions', 'job.category:id,name,slug', 'approver:id,name', 'checker:id,name'])->findOrFail($id);

        // The samples offered to Claude, to attach in Upwork (deleted ones are left out).
        $ids = array_map('intval', $proposal->sample_ids ?? []);
        $proposal->setRelation('lead', $this->leads->find($proposal));
        $proposal->setRelation('samples', $ids === [] ? collect() : UpworkSample::query()->whereIn('id', $ids)->get()->sortBy(fn (UpworkSample $sample) => array_search($sample->id, $ids, true))->values());

        return $proposal;
    }

    /**
     * Drafts the proposal for an accepted job. Returns null when the rate
     * rules, the Connects limits or Claude stop it; the reason is recorded as
     * a decision on the job.
     *
     * @return array{proposal: ?UpworkProposal, tokens: int}
     */
    public function generate(UpworkJob $job, bool $humanApproved = false): array
    {
        if ($existing = $job->proposal) {
            return ['proposal' => $existing, 'tokens' => 0];
        }

        if ($job->status !== UpworkJobStatus::Accepted) {
            return ['proposal' => null, 'tokens' => 0];
        }

        $settings = $this->settings->settings();
        $filters = UpworkSearchFilters::effective($settings, $job->category);
        $focusBelowMinimum = UpworkSearchFilters::focusBelowMinimum($job, $filters, (float) $settings['fit']['min_fixed_budget']);
        $rate = UpworkRateRules::fromSettings($settings, $filters)->decide(
            $job->job_type,
            $job->hourly_min !== null ? (float) $job->hourly_min : null,
            $job->hourly_max !== null ? (float) $job->hourly_max : null,
            $job->fixed_budget !== null ? (float) $job->fixed_budget : null,
            $focusBelowMinimum,
        );
        $flags = [];

        if (! $rate->isBid() && ! $humanApproved) {
            $outcome = $rate->action === RateDecision::SKIP ? UpworkDecisionOutcome::Skip : UpworkDecisionOutcome::Review;
            $this->decide($job, UpworkDecisionStage::Rate, $outcome, $rate->reason, $outcome->jobStatus());

            return ['proposal' => null, 'tokens' => 0];
        }

        $amount = $rate->amount;

        if ($rate->action === RateDecision::SKIP) {
            // A person said yes despite the rate: no bid is guessed (never a
            // default hourly rate on a fixed job). It must be set before Approve.
            $amount = null;
            $flags[] = 'Approved by a person although the rate rules would skip it ('.$rate->reason.') Set the bid before approving.';
        } elseif ($rate->action === RateDecision::REVIEW) {
            $flags[] = $focusBelowMinimum ? $rate->reason : 'No client budget: set the bid before approving.';
        }

        if ($job->details_fetched_at === null) {
            $flags[] = 'Job details were not fetched, so screening questions may be missing and Upwork\'s job type is not confirmed. Send to Upwork is blocked; use Copy all and open in Upwork.';
        } elseif ($job->contract_type === null) {
            $flags[] = 'Upwork did not confirm the job type, so Send to Upwork is blocked. Use Copy all and open in Upwork.';
        }

        if ($blocked = $this->connectsBlockedReason($settings['bidding'])) {
            $this->decide($job, UpworkDecisionStage::System, UpworkDecisionOutcome::Accept, $blocked.' No proposal was drafted.', UpworkJobStatus::Accepted);

            return ['proposal' => null, 'tokens' => 0];
        }

        $tokens = 0;
        $fitReason = (string) $job->decisions()->where('stage', UpworkDecisionStage::Fit)->value('reason');
        $context = $this->profile->context($job);
        $profileVariables = ['profile' => $context['profile'], 'won_proposals' => $context['won_proposals'], 'samples' => $context['samples']];

        $version = $this->versions->current('cover_letter');

        try {
            $letter = $this->claude->message(
                model: $this->versions->model($version, 'cover_letter'),
                system: $version->system,
                prompt: $this->letterPrompt($version->template, $job, $profileVariables, $amount === null ? 'to be set' : '$'.number_format($amount, 2).($rate->bidType->value === 'hourly' ? ' per hour' : ' fixed'), $fitReason),
                maxTokens: 8000,
                purpose: 'upwork.cover_letter',
                context: $this->versions->context($version, $job),
            );
            $tokens += $letter->totalTokens();
        } catch (ClaudeException $exception) {
            $this->decide($job, UpworkDecisionStage::System, UpworkDecisionOutcome::Accept, 'Proposal could not be drafted: '.$exception->getMessage(), UpworkJobStatus::Accepted);

            return ['proposal' => null, 'tokens' => $tokens];
        }

        $answers = [];
        $questions = array_values(array_filter($job->screening_questions ?? []));

        if ($questions !== []) {
            // A failed answers call keeps the cover letter: the answers are left
            // blank and flagged, to be written before approving.
            $version = $this->versions->current('screening_answers');

            try {
                $response = $this->claude->message(
                    model: $this->versions->model($version, 'screening_answers'),
                    system: $version->system,
                    prompt: $this->prompts->renderWithContext($version->template, [
                        ...$profileVariables,
                        'job' => $this->prompts->jobSummary($job),
                        'questions' => collect($questions)->map(fn ($question, $index) => ($index + 1).'. '.$question)->implode("\n"),
                    ]),
                    schema: self::ANSWERS_SCHEMA,
                    maxTokens: 8000,
                    purpose: 'upwork.screening_answers',
                    context: $this->versions->context($version, $job),
                );
                $tokens += $response->totalTokens();
                $answers = $this->answers($response->json(), $questions);
                $failure = $answers === null ? 'Screening answers could not be generated; write them before approving.' : null;
            } catch (ClaudeException $exception) {
                $answers = null;
                $failure = 'Screening answers could not be generated ('.$exception->getMessage().'); write them before approving.';
            }

            if ($answers === null) {
                $answers = array_map(fn ($question) => ['question' => $question, 'answer' => ''], $questions);
                $flags[] = $failure;
            }
        }

        $draft = ['cover_letter' => $this->clean($letter->text), 'screening_answers' => $answers, 'flags' => $flags];

        foreach ($this->enrichers as $enricher) {
            $draft = $enricher->enrich($job, $draft);
        }

        // Last step before saving, so nothing added above can keep contact details.
        $draft = $this->sanitizeDraft($draft);
        $coverLetter = $draft['cover_letter'];
        $postedAt = $job->posted_at ?? $job->first_seen_at;

        $proposal = $job->proposal()->create([
            'bid_type' => $rate->bidType,
            // Only the contract type Upwork confirmed in the job details; never the search guess.
            'proposal_type' => $job->details_fetched_at !== null ? $job->contract_type : null,
            'bid_amount' => $amount,
            'cover_letter' => $coverLetter,
            'screening_answers' => $draft['screening_answers'] ?: null,
            'sample_ids' => $context['sample_ids'] ?: null,
            'quality_flags' => [...$draft['flags'], ...$this->qualityFlags($coverLetter)] ?: null,
            'target_send_at' => $this->targetSendAt($postedAt, $settings['bidding']),
            'expires_at' => $postedAt->copy()->addMinutes((int) $settings['bidding']['proposal_expiry_minutes']),
            'status' => UpworkProposalStatus::Pending,
        ]);

        return ['proposal' => $proposal, 'tokens' => $tokens];
    }

    /**
     * What Claude gets to write the letter.
     *
     * @param  array{profile: string, won_proposals: string, samples: string}  $profile
     */
    public function letterPrompt(string $template, UpworkJob $job, array $profile, string $bid, string $fitReason): string
    {
        return $this->prompts->renderWithContext($template, [
            'track' => $job->category?->name ?? (string) $job->track,
            'category' => $job->category?->name ?? (string) $job->track,
            'guidance' => $job->category?->proposal_guidance ?: 'none',
            'bid' => $bid,
            'fit_reason' => $fitReason ?: 'none',
            ...$profile,
            'job' => $this->prompts->jobSummary($job),
        ]);
    }

    /**
     * The row is locked while it is checked and changed, so two clicks cannot
     * both approve it.
     */
    public function approve(UpworkProposal $proposal, User $user): UpworkProposal
    {
        DB::transaction(function () use ($proposal, $user): void {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

            // An approval from before sends were tied to the approved text can be repeated.
            if (! $locked->needsReapproval()) {
                $this->ensureStatus($locked, [UpworkProposalStatus::Pending], 'Only a pending proposal can be approved.');
            }

            if ($locked->bid_amount === null || (float) $locked->bid_amount <= 0) {
                throw ValidationException::withMessages(['bid_amount' => 'Set the bid amount before approving.']);
            }

            if (blank($locked->cover_letter)) {
                throw ValidationException::withMessages(['cover_letter' => 'Write the cover letter before approving.']);
            }

            if (collect($locked->screening_answers ?? [])->contains(fn ($item) => blank($item['answer'] ?? null))) {
                throw ValidationException::withMessages(['screening_answers' => 'Answer every screening question before approving.']);
            }

            $locked->forceFill([
                'status' => UpworkProposalStatus::Approved,
                'approved_by' => $user->id,
                'approved_at' => now(),
                // Send to Upwork only uses exactly this content.
                'approved_content_hash' => $locked->contentHash(),
            ])->save();
        });

        $proposal->refresh();
        $this->log(ActivityEvent::UpworkProposalApproved, $proposal, $user);

        return $proposal;
    }

    /**
     * Saves edits. The row is locked while it changes. Editing the bid, cover
     * letter or answers of an approved proposal returns it to Pending: it has
     * to be approved again, and any Send to Upwork confirmation is void.
     *
     * @param  array{bid_amount?: ?float, cover_letter?: ?string, screening_answers?: list<array{question: string, answer: ?string}>, target_send_at?: ?string}  $data
     */
    public function update(UpworkProposal $proposal, array $data, User $user): UpworkProposal
    {
        $result = DB::transaction(function () use ($proposal, $data): ?array {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

            $this->ensureStatus($locked, [UpworkProposalStatus::Pending, UpworkProposalStatus::Approved], 'This proposal can no longer be edited.');

            // jsonb reorders object keys, so compare answers loosely (==) rather than as stored JSON.
            if (array_key_exists('screening_answers', $data) && $data['screening_answers'] == ($locked->screening_answers ?? [])) {
                unset($data['screening_answers']);
            }

            if (array_key_exists('bid_amount', $data) && $data['bid_amount'] !== null && $locked->bid_amount !== null
                && (float) $data['bid_amount'] === (float) $locked->bid_amount) {
                unset($data['bid_amount']);
            }

            // Edits are sanitized too: contact details typed in by a person are removed.
            $sanitizerFlags = [];
            if (array_key_exists('cover_letter', $data) && $data['cover_letter'] !== null) {
                $clean = $this->sanitizer->sanitize((string) $data['cover_letter']);
                $data['cover_letter'] = $clean['text'];
                $sanitizerFlags[] = ContactDetailsSanitizer::flag('cover letter', $clean['removed']);
            }
            if (array_key_exists('screening_answers', $data)) {
                $removed = [];
                $data['screening_answers'] = array_map(function (array $item) use (&$removed): array {
                    $clean = $this->sanitizer->sanitize((string) ($item['answer'] ?? ''));
                    array_push($removed, ...$clean['removed']);

                    return [...$item, 'answer' => $clean['text']];
                }, $data['screening_answers'] ?? []);
                $sanitizerFlags[] = ContactDetailsSanitizer::flag('screening answers', array_values(array_unique($removed)));
            }

            $locked->fill(collect($data)->only(['bid_amount', 'cover_letter', 'screening_answers', 'target_send_at'])->all());
            $changed = array_keys($locked->getDirty());

            if ($changed === []) {
                return null;
            }

            if (array_intersect($changed, ['cover_letter', 'screening_answers'])) {
                $locked->edited = true;
                $locked->quality_flags = [...array_filter($sanitizerFlags), ...$this->qualityFlags((string) $locked->cover_letter)] ?: null;
            }

            $reopened = $locked->status === UpworkProposalStatus::Approved
                && array_intersect($changed, ['bid_amount', 'cover_letter', 'screening_answers']) !== [];

            if ($reopened) {
                $locked->forceFill([
                    'status' => UpworkProposalStatus::Pending,
                    'approved_by' => null,
                    'approved_at' => null,
                    'approved_content_hash' => null,
                    'submit_token_hash' => null,
                    'submit_token_expires_at' => null,
                ]);
            }

            $locked->save();

            return ['changed' => $changed, 'reopened' => $reopened];
        });

        $proposal->refresh();

        if ($result !== null) {
            $this->log(ActivityEvent::UpworkProposalEdited, $proposal, $user, ['fields' => $result['changed'], 'approval_cleared' => $result['reopened']]);
        }

        return $proposal;
    }

    public function reject(UpworkProposal $proposal, User $user, ?string $reason = null): UpworkProposal
    {
        // Locked so a reject cannot race an approval, an edit or a send.
        DB::transaction(function () use ($proposal, $reason): void {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

            $this->ensureStatus($locked, [UpworkProposalStatus::Pending, UpworkProposalStatus::Approved], 'This proposal can no longer be rejected.');

            $locked->forceFill(['status' => UpworkProposalStatus::Rejected, 'rejection_reason' => $reason])->save();
            $locked->job->forceFill(['status' => UpworkJobStatus::Rejected])->save();
        });

        $proposal->refresh();
        $this->log(ActivityEvent::UpworkProposalRejected, $proposal, $user, ['has_reason' => filled($reason)]);

        return $proposal;
    }

    /**
     * Records that a person sent the approved proposal through Upwork.
     */
    public function markSent(UpworkProposal $proposal, User $user, ?int $connectsSpent = null): UpworkProposal
    {
        // Locked so two clicks cannot both mark it sent and take Connects off twice.
        DB::transaction(function () use ($proposal, $connectsSpent): void {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

            $this->ensureStatus($locked, [UpworkProposalStatus::Approved], 'Approve the proposal before marking it as sent.');

            $this->recordSent($locked, $connectsSpent);
        });

        $proposal->refresh();

        $this->log(ActivityEvent::UpworkProposalSent, $proposal, $user, ['connects_spent' => $connectsSpent]);
        $this->leads->sent($proposal, $user);

        return $proposal;
    }

    /**
     * After an unknown outcome (submission_unknown) a person checked Upwork:
     * "It was sent" marks it Sent (with optional Connects), "It wasn't sent"
     * puts it back to Approved so it can be sent again.
     */
    public function resolveSubmission(UpworkProposal $proposal, User $user, bool $sent, ?int $connectsSpent = null): UpworkProposal
    {
        DB::transaction(function () use ($proposal, $user, $sent, $connectsSpent): void {
            $locked = UpworkProposal::query()->lockForUpdate()->findOrFail($proposal->id);

            $this->ensureStatus($locked, [UpworkProposalStatus::SubmissionUnknown], 'Only a proposal whose send could not be confirmed can be resolved here.');

            $locked->forceFill(['submission_checked_at' => now(), 'submission_checked_by' => $user->id]);

            if ($sent) {
                // Without another figure the cost entered before sending stays.
                $this->recordSent($locked, $connectsSpent ?? $locked->connects_spent);

                return;
            }

            $locked->forceFill([
                'status' => UpworkProposalStatus::Approved,
                'submission_error' => 'Checked in Upwork: it was not sent.',
                'connects_spent' => null,
            ])->save();
        });

        $proposal->refresh();

        $this->log(ActivityEvent::UpworkProposalSubmissionResolved, $proposal, $user, [
            'outcome' => $sent ? 'sent' : 'not_sent',
            'connects_spent' => $sent ? $proposal->connects_spent : null,
        ]);
        if ($sent) {
            $this->leads->sent($proposal, $user);
        }

        return $proposal;
    }

    private function recordSent(UpworkProposal $locked, ?int $connectsSpent): void
    {
        $locked->forceFill(['status' => UpworkProposalStatus::Sent, 'sent_at' => now(), 'connects_spent' => $connectsSpent])->save();
        $locked->job->forceFill(['status' => UpworkJobStatus::ProposalSent])->save();

        if ($connectsSpent) {
            $this->settings->adjustConnectsBalance($connectsSpent);
        }
    }

    /**
     * Connects used today (business timezone): on proposals sent, and on those being sent or with an unknown outcome,
     * because Upwork may have charged them.
     */
    public function connectsUsedToday(): int
    {
        $timezone = config('upwork.timezone');
        $start = now($timezone)->startOfDay()->utc();

        return (int) UpworkProposal::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $sent) => $sent->where('status', UpworkProposalStatus::Sent)->where('sent_at', '>=', $start))
                ->orWhere(fn (Builder $open) => $open->whereIn('status', [UpworkProposalStatus::Submitting, UpworkProposalStatus::SubmissionUnknown])->where('submission_started_at', '>=', $start)))
            ->sum('connects_spent');
    }

    /**
     * @param  array<string, mixed>  $bidding
     */
    public function connectsBlockedReason(array $bidding): ?string
    {
        $cap = (int) ($bidding['daily_connects_cap'] ?? 0);

        if ($cap > 0 && $this->connectsUsedToday() >= $cap) {
            return "The daily Connects cap ({$cap}) has been reached.";
        }

        $balance = $bidding['connects_balance'] ?? null;
        $floor = (int) ($bidding['connects_balance_floor'] ?? 0);

        if ($balance !== null && (int) $balance < $floor) {
            return "The Connects balance ({$balance}) is below the floor ({$floor}).";
        }

        return null;
    }

    /**
     * A random time between the configured delays after posting, never in the past.
     *
     * @param  array<string, mixed>  $bidding
     */
    public function targetSendAt(CarbonInterface $postedAt, array $bidding): CarbonInterface
    {
        $min = (int) $bidding['send_delay_min_minutes'];
        $max = max($min, (int) $bidding['send_delay_max_minutes']);
        $target = $postedAt->copy()->addMinutes(random_int($min, $max));

        return $target->lt(now()) ? now() : $target;
    }

    /**
     * Removes em and en dashes, which the brief does not allow.
     */
    public function clean(string $text): string
    {
        $text = preg_replace('/\s*[\x{2014}\x{2013}]\s*/u', ', ', trim($text)) ?? $text;

        return preg_replace('/, ,/', ',', $text) ?? $text;
    }

    /**
     * Checks a person should look at before sending.
     *
     * @return list<string>
     */
    public function qualityFlags(string $coverLetter): array
    {
        $flags = [];
        $words = str_word_count(strip_tags($coverLetter));

        if ($words < self::MIN_WORDS || $words > self::MAX_WORDS) {
            $flags[] = "Cover letter is {$words} words (target ".self::MIN_WORDS.' to '.self::MAX_WORDS.').';
        }

        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $coverLetter)
            || preg_match('/(https?:\/\/|www\.)\S+/i', $coverLetter)
            || preg_match('/(\+?\d[\d\s().-]{7,}\d)/', $coverLetter)) {
            $flags[] = 'Cover letter may contain contact details or links.';
        }

        if (preg_match('/\b(guarantee[ds]?|#1|number one|first page|page one|top (?:of|3|three|10|ten)\b)/i', $coverLetter)) {
            $flags[] = 'Cover letter may promise rankings or guaranteed results.';
        }

        if (Str::contains($coverLetter, ["\u{2014}", "\u{2013}"])) {
            $flags[] = 'Cover letter contains a dash that should be removed.';
        }

        return $flags;
    }

    /**
     * @param  array{cover_letter: string, screening_answers: list<array{question: string, answer: string}>, flags: list<string>}  $draft
     * @return array{cover_letter: string, screening_answers: list<array{question: string, answer: string}>, flags: list<string>}
     */
    private function sanitizeDraft(array $draft): array
    {
        $letter = $this->sanitizer->sanitize($draft['cover_letter']);
        $removed = [];
        $answers = array_map(function (array $item) use (&$removed): array {
            $clean = $this->sanitizer->sanitize((string) $item['answer']);
            array_push($removed, ...$clean['removed']);

            return ['question' => $item['question'], 'answer' => $clean['text']];
        }, $draft['screening_answers']);

        return [
            'cover_letter' => $letter['text'],
            'screening_answers' => $answers,
            'flags' => array_values(array_filter([
                ...$draft['flags'],
                ContactDetailsSanitizer::flag('cover letter', $letter['removed']),
                ContactDetailsSanitizer::flag('screening answers', array_values(array_unique($removed))),
            ])),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @param  list<string>  $questions
     * @return list<array{question: string, answer: string}>|null
     */
    private function answers(?array $data, array $questions): ?array
    {
        $answers = $data['answers'] ?? null;

        if (! is_array($answers) || count($answers) !== count($questions)) {
            return null;
        }

        $result = [];
        foreach ($questions as $index => $question) {
            $answer = $answers[$index]['answer'] ?? null;

            if (! is_string($answer) || trim($answer) === '') {
                return null;
            }

            $result[] = ['question' => $question, 'answer' => $this->clean($answer)];
        }

        return $result;
    }

    /**
     * @param  list<UpworkProposalStatus>  $allowed
     */
    private function ensureStatus(UpworkProposal $proposal, array $allowed, string $message): void
    {
        if (! in_array($proposal->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    private function decide(UpworkJob $job, UpworkDecisionStage $stage, UpworkDecisionOutcome $outcome, string $reason, UpworkJobStatus $status): void
    {
        $job->decisions()->create(['stage' => $stage, 'outcome' => $outcome, 'reason' => $reason, 'decided_at' => now()]);
        $job->forceFill(['status' => $status])->save();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function log(ActivityEvent $event, UpworkProposal $proposal, User $user, array $details = []): void
    {
        $this->activity->log($event, null, $user, $proposal, [
            'bid_amount' => $proposal->bid_amount,
            ...$details,
        ]);
    }
}
