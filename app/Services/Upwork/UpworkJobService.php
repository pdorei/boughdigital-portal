<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\UpworkDecisionOutcome;
use App\Enums\UpworkDecisionStage;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Jobs\Upwork\GenerateUpworkProposal;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Human decisions on jobs (Review queue, "Send to review") and expiry.
 * Jobs are never deleted; every change is a status plus a decision record.
 */
class UpworkJobService
{
    public function __construct(
        private UpworkSettingsService $settings,
        private ActivityLogger $activity,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  status, category (slug, or "none"), job_type, country, fit_min, fit_max, date_from, date_to, search, page, per_page
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $timezone = config('upwork.timezone');

        $query = UpworkJob::query()
            ->with(['latestDecision', 'category:id,name,slug', 'proposal:id,upwork_job_id,status'])
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['category'] ?? null, fn (Builder $q, string $slug) => $slug === 'none'
                ? $q->whereNull('upwork_category_id')
                : $q->whereHas('category', fn (Builder $c) => $c->where('slug', $slug)))
            ->when(filled($filters['country'] ?? null), fn (Builder $q) => $q->whereRaw('lower(client_country) = ?', [mb_strtolower(trim((string) $filters['country']))]))
            // Fit score from the job's fit-check decision.
            ->when(isset($filters['fit_min']) || isset($filters['fit_max']), fn (Builder $q) => $q->whereHas('decisions', function (Builder $d) use ($filters): void {
                $d->whereNotNull('fit_score')
                    ->when(isset($filters['fit_min']), fn (Builder $x) => $x->where('fit_score', '>=', (int) $filters['fit_min']))
                    ->when(isset($filters['fit_max']), fn (Builder $x) => $x->where('fit_score', '<=', (int) $filters['fit_max']));
            }))
            ->when($filters['job_type'] ?? null, fn (Builder $q, string $type) => $q->where('job_type', $type))
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $date) => $q->where('first_seen_at', '>=', Carbon::parse($date, $timezone)->startOfDay()->utc()))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $date) => $q->where('first_seen_at', '<=', Carbon::parse($date, $timezone)->endOfDay()->utc()))
            ->when(filled($filters['search'] ?? null), fn (Builder $q) => $q->where(function (Builder $q) use ($filters): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $filters['search'])).'%';
                $q->where('title', 'ilike', $term)->orWhere('keyword', 'ilike', $term)->orWhere('upwork_job_id', 'ilike', $term);
            }));

        // The review queue shows the oldest first, since those expire first.
        ($filters['status'] ?? null) === UpworkJobStatus::Review->value
            ? $query->orderByRaw('coalesce(posted_at, first_seen_at) asc')
            : $query->orderByDesc('first_seen_at')->orderByDesc('id');

        return Pagination::paginate($query, $filters);
    }

    /**
     * Client countries seen on jobs, for the Jobs page filter.
     *
     * @return list<string>
     */
    public function countries(): array
    {
        return UpworkJob::query()->whereNotNull('client_country')->where('client_country', '!=', '')
            ->distinct()->orderBy('client_country')->limit(200)->pluck('client_country')->all();
    }

    public function find(int $id): UpworkJob
    {
        return UpworkJob::query()->with(['decisions.decider:id,name', 'latestDecision', 'category:id,name,slug', 'proposal'])->findOrFail($id);
    }

    /**
     * Yes accepts the job and queues a proposal draft; No rejects it.
     */
    public function review(UpworkJob $job, bool $approve, User $user, ?string $reason = null): UpworkJob
    {
        $outcome = $approve ? UpworkDecisionOutcome::Accept : UpworkDecisionOutcome::Reject;

        // Locked so two clicks (or Yes and No at once) record one decision.
        DB::transaction(function () use ($job, $outcome, $approve, $reason, $user): void {
            $locked = UpworkJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($locked->status !== UpworkJobStatus::Review) {
                throw ValidationException::withMessages(['status' => 'This job is no longer awaiting review.']);
            }

            $locked->decisions()->create([
                'stage' => UpworkDecisionStage::Human,
                'outcome' => $outcome,
                'reason' => $reason ?: ($approve ? 'Approved in the review queue.' : 'Declined in the review queue.'),
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);
            $locked->forceFill(['status' => $outcome->jobStatus()])->save();
        });

        $job->refresh();

        $this->activity->log(ActivityEvent::UpworkJobReviewed, null, $user, $job, [
            'job_title' => $job->title,
            'upwork_job_id' => $job->upwork_job_id,
            'decision' => $approve ? 'yes' : 'no',
        ]);

        if ($approve) {
            GenerateUpworkProposal::dispatch($job->id, humanApproved: true);
        }

        return $job;
    }

    /**
     * Puts a skipped, rejected or expired job (or a new one) back in the review queue.
     */
    public function sendToReview(UpworkJob $job, User $user): UpworkJob
    {
        $allowed = [UpworkJobStatus::New, UpworkJobStatus::Skipped, UpworkJobStatus::Rejected, UpworkJobStatus::Expired, UpworkJobStatus::Accepted];

        $active = [UpworkProposalStatus::Pending, UpworkProposalStatus::Approved, UpworkProposalStatus::Submitting, UpworkProposalStatus::SubmissionUnknown, UpworkProposalStatus::Sent];

        if (! in_array($job->status, $allowed, true) || $job->proposal()->whereIn('status', $active)->exists()) {
            throw ValidationException::withMessages(['status' => 'This job cannot be sent to review.']);
        }

        $job->decisions()->create([
            'stage' => UpworkDecisionStage::Human,
            'outcome' => UpworkDecisionOutcome::Review,
            'reason' => 'Sent to review manually.',
            'decided_by' => $user->id,
            'decided_at' => now(),
        ]);
        $job->forceFill(['status' => UpworkJobStatus::Review])->save();

        $this->activity->log(ActivityEvent::UpworkJobReviewed, null, $user, $job, [
            'job_title' => $job->title,
            'upwork_job_id' => $job->upwork_job_id,
            'decision' => 'sent_to_review',
        ]);

        return $job;
    }

    /**
     * Queues a new draft for an accepted job whose draft failed (e.g. Claude
     * was unavailable or the Connects cap was reached at the time).
     */
    public function redraft(UpworkJob $job): void
    {
        if ($job->status !== UpworkJobStatus::Accepted || $job->proposal()->exists()) {
            throw ValidationException::withMessages(['status' => 'Only an accepted job without a proposal can be drafted.']);
        }

        GenerateUpworkProposal::dispatch($job->id, humanApproved: true);
    }

    /**
     * Review jobs older than the maximum job age, accepted jobs that never got
     * a proposal, and open proposals past their expiry all become expired.
     *
     * @return array{jobs: int, proposals: int}
     */
    public function expireStale(): array
    {
        $settings = $this->settings->settings();
        $reviewCutoff = now()->subMinutes((int) $settings['fit']['max_job_age_minutes']);
        $proposalCutoff = now()->subMinutes((int) $settings['bidding']['proposal_expiry_minutes']);
        $jobs = 0;

        $stale = UpworkJob::query()
            ->where(function ($query) use ($reviewCutoff, $proposalCutoff): void {
                $query->where(fn ($q) => $q->where('status', UpworkJobStatus::Review)->whereRaw('coalesce(posted_at, first_seen_at) < ?', [$reviewCutoff]))
                    ->orWhere(fn ($q) => $q->whereIn('status', [UpworkJobStatus::Accepted, UpworkJobStatus::New])
                        ->whereDoesntHave('proposal')
                        ->whereRaw('coalesce(posted_at, first_seen_at) < ?', [$proposalCutoff]));
            })
            ->get();

        foreach ($stale as $job) {
            $this->expireJob($job, $job->status === UpworkJobStatus::Review ? 'Not reviewed in time.' : 'No proposal was sent in time.');
            $jobs++;
        }

        // Only Pending and Approved expire. Submitting and submission_unknown
        // never do: Upwork may have them, and a person must check first.
        $proposals = UpworkProposal::query()
            ->with('job')
            ->whereIn('status', [UpworkProposalStatus::Pending, UpworkProposalStatus::Approved])
            ->where('expires_at', '<', now())
            ->get();

        foreach ($proposals as $proposal) {
            $proposal->forceFill(['status' => UpworkProposalStatus::Expired])->save();
            $this->expireJob($proposal->job, 'The proposal was not sent before it expired.');
        }

        return ['jobs' => $jobs, 'proposals' => $proposals->count()];
    }

    private function expireJob(UpworkJob $job, string $reason): void
    {
        $job->decisions()->create([
            'stage' => UpworkDecisionStage::System,
            'outcome' => UpworkDecisionOutcome::Skip,
            'reason' => $reason,
            'decided_at' => now(),
        ]);
        $job->forceFill(['status' => UpworkJobStatus::Expired])->save();
    }
}
