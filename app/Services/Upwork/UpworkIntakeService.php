<?php

namespace App\Services\Upwork;

use App\Enums\UpworkJobStatus;
use App\Enums\UpworkJobType;
use App\Enums\UpworkRunStatus;
use App\Enums\UpworkSearch;
use App\Enums\UpworkTrack;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What the Claude discovery task does through /mcp/upwork: read the plan,
 * save the jobs it found, close the run. Incoming data is validated and
 * normalised here; a status or score sent with a job is never read. New jobs
 * go through the same pipeline as before (hard rules, fit check, proposal).
 */
class UpworkIntakeService
{
    /** Largest raw payload kept per job (bytes of JSON). */
    private const RAW_LIMIT = 50_000;

    public function __construct(private UpworkSettingsService $settings) {}

    /**
     * An open run (fired, not finished). Anything else is refused.
     */
    public function openRun(int $runId): UpworkRun
    {
        $run = UpworkRun::query()->find($runId);

        if (! $run) {
            throw ValidationException::withMessages(['run_id' => "Run {$runId} does not exist."]);
        }

        if ($run->status !== UpworkRunStatus::Fired) {
            throw ValidationException::withMessages(['run_id' => "Run {$runId} is not open (status: {$run->status->value}). Stop: do not search or save anything for it."]);
        }

        return $run;
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(UpworkRun $run): array
    {
        $settings = $this->settings->settings();
        $seenSince = now()->subDays((int) config('upwork.discovery.seen_days', 7));

        return [
            'run_id' => $run->id,
            'keywords' => collect(UpworkTrack::cases())->mapWithKeys(fn (UpworkTrack $track) => [
                $track->value => array_values(array_filter(array_map('trim', $settings['tracks'][$track->value]['keywords'] ?? []))),
            ])->all(),
            'searches' => $this->enabledSearches($settings),
            'max_job_age_minutes' => (int) $settings['fit']['max_job_age_minutes'],
            'max_jobs_per_save' => (int) config('upwork.discovery.max_jobs_per_call', 100),
            'seen_job_ids' => UpworkJob::query()
                ->where('first_seen_at', '>=', $seenSince)
                ->orderByDesc('first_seen_at')
                ->limit(2000)
                ->pluck('upwork_job_id')
                ->all(),
            'notes' => 'Run ONE search per keyword, newest first. A search may match none of A/B/C; the portal applies them again. Skip jobs older than max_job_age_minutes or listed in seen_job_ids.',
        ];
    }

    /**
     * Validation rules for one job. Unknown keys (including any status or
     * score) are dropped, never stored.
     *
     * @return array<string, mixed>
     */
    public static function jobRules(): array
    {
        return [
            'upwork_job_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9~_.:-]+$/'],
            'title' => ['required', 'string', 'max:500'],
            'url' => ['required', 'string', 'max:2048', 'url:https', 'regex:#^https://(www\.)?upwork\.com/#i'],
            'posted_at' => ['required', 'date'],
            'keyword' => ['nullable', 'string', 'max:255'],
            'track' => ['nullable', 'string', 'in:'.implode(',', array_column(UpworkTrack::cases(), 'value'))],
            'description' => ['nullable', 'string', 'max:50000'],
            'job_type' => ['nullable', 'string', 'in:hourly,fixed'],
            'hourly_min' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'hourly_max' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'fixed_budget' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'experience_level' => ['nullable', 'string', 'max:50'],
            'duration' => ['nullable', 'string', 'max:100'],
            'skills' => ['nullable', 'array', 'max:100'],
            'skills.*' => ['string', 'max:100'],
            'proposals_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'connects_required' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'client_country' => ['nullable', 'string', 'max:100'],
            'client_payment_verified' => ['nullable', 'boolean'],
            'client_total_spent' => ['nullable', 'numeric', 'min:0'],
            'client_hire_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'client_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'client_reviews_count' => ['nullable', 'integer', 'min:0'],
            'screening_questions' => ['nullable', 'array', 'max:20'],
            'screening_questions.*' => ['string', 'max:2000'],
            'raw' => ['nullable', 'array'],
        ];
    }

    /**
     * Saves one batch. Every job is either new, a duplicate (already stored,
     * or repeated in the batch) or rejected with reasons.
     *
     * @param  list<mixed>  $jobs
     * @return array{received: int, new: int, duplicates: int, rejected: int, rejections: list<array{index: int, upwork_job_id: ?string, reasons: list<string>}>}
     */
    public function saveJobs(UpworkRun $run, array $jobs): array
    {
        $settings = $this->settings->settings();
        $searches = $this->enabledSearches($settings);
        $maxAge = (int) $settings['fit']['max_job_age_minutes'];
        $counts = ['received' => count($jobs), 'new' => 0, 'duplicates' => 0, 'rejected' => 0, 'rejections' => []];
        $seenInBatch = [];
        $newIds = [];
        $matchCounts = $run->search_matches['counts'] ?? array_fill_keys(array_column(UpworkSearch::cases(), 'value'), 0);

        foreach (array_values($jobs) as $index => $input) {
            $reject = function (array $reasons) use (&$counts, $index, $input): void {
                $counts['rejected']++;
                $counts['rejections'][] = [
                    'index' => $index,
                    'upwork_job_id' => is_array($input) && is_scalar($input['upwork_job_id'] ?? null) ? Str::limit((string) $input['upwork_job_id'], 255) : null,
                    'reasons' => array_values(array_slice($reasons, 0, 5)),
                ];
            };

            if (! is_array($input)) {
                $reject(['Each job must be an object.']);

                continue;
            }

            $validator = Validator::make($input, self::jobRules());

            if ($validator->fails()) {
                $reject($validator->errors()->all());

                continue;
            }

            $data = $validator->validated();
            $attributes = $this->attributes($data, $settings);

            if (is_string($attributes)) {
                $reject([$attributes]);

                continue;
            }

            if (isset($seenInBatch[$attributes['upwork_job_id']])) {
                $counts['duplicates']++;

                continue;
            }

            $seenInBatch[$attributes['upwork_job_id']] = true;

            if ($attributes['posted_at']->lt(now()->subMinutes($maxAge))) {
                $reject(["Posted more than {$maxAge} minutes ago."]);

                continue;
            }

            $keys = array_keys(array_filter($searches, fn (array $filters) => $this->matches($attributes, $filters)));

            if ($keys === []) {
                $reject(['Matches none of the enabled searches (A, B, C).']);

                continue;
            }

            $model = UpworkJob::query()->createOrFirst(
                ['upwork_job_id' => $attributes['upwork_job_id']],
                [
                    ...$attributes,
                    'upwork_run_id' => $run->id,
                    'search_key' => $keys[0],
                    'first_seen_at' => now(),
                    'status' => UpworkJobStatus::New,
                ],
            );

            if (! $model->wasRecentlyCreated) {
                $counts['duplicates']++;

                continue;
            }

            $counts['new']++;
            $newIds[] = $model->id;

            foreach ($keys as $key) {
                $matchCounts[$key] = ($matchCounts[$key] ?? 0) + 1;
            }
        }

        DB::transaction(function () use ($run, $counts, $matchCounts): void {
            $locked = UpworkRun::query()->lockForUpdate()->findOrFail($run->id);
            $locked->forceFill([
                'jobs_found' => $locked->jobs_found + $counts['received'] - $counts['rejected'],
                'jobs_new' => $locked->jobs_new + $counts['new'],
                'search_matches' => ['counts' => $matchCounts],
            ])->save();
        });

        // Hard rules, then the fit check, then proposal writing (queued).
        foreach ($newIds as $id) {
            ScoreUpworkJob::dispatch($id);
        }

        return $counts;
    }

    /**
     * @param  list<array{type?: string, message?: string}>  $errors
     */
    public function finish(UpworkRun $run, string $status, string $summary, array $errors): UpworkRun
    {
        foreach (array_slice($errors, 0, 20) as $error) {
            $run->addError(Str::limit((string) ($error['type'] ?? 'task_error'), 50, ''), (string) ($error['message'] ?? ''));
        }

        $run->forceFill([
            'status' => UpworkRunStatus::from($status),
            'summary' => Str::limit($summary, 500),
            'finished_at' => now(),
        ])->save();

        return $run;
    }

    /**
     * Normalised attributes, or the reason the job cannot be stored.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>|string
     */
    private function attributes(array $data, array $settings): array|string
    {
        $track = $this->track($data, $settings);

        if ($track === null) {
            return 'Unknown track: send the keyword from the plan (or a track).';
        }

        try {
            $postedAt = CarbonImmutable::parse($data['posted_at'])->utc();
        } catch (Throwable) {
            return 'posted_at is not a valid date.';
        }

        if ($postedAt->gt(now()->addMinutes(10))) {
            return 'posted_at is in the future.';
        }

        $hourlyMin = isset($data['hourly_min']) ? (float) $data['hourly_min'] : null;
        $hourlyMax = isset($data['hourly_max']) ? (float) $data['hourly_max'] : null;
        $jobType = UpworkJobType::tryFrom((string) ($data['job_type'] ?? ''))
            ?? (($hourlyMin || $hourlyMax) ? UpworkJobType::Hourly : UpworkJobType::Fixed);
        $raw = $data['raw'] ?? [];

        if (strlen((string) json_encode($raw)) > self::RAW_LIMIT) {
            $raw = ['note' => 'Raw data was larger than '.self::RAW_LIMIT.' bytes and was not kept.'];
        }

        if (isset($data['connects_required'])) {
            $raw['connects_required'] = (int) $data['connects_required'];
        }

        $questions = array_key_exists('screening_questions', $data)
            ? array_values(array_filter(array_map(fn ($question) => trim((string) $question), $data['screening_questions'] ?? [])))
            : null;

        return [
            'upwork_job_id' => $data['upwork_job_id'],
            'title' => mb_substr(trim($data['title']), 0, 255),
            'description' => $data['description'] ?? null,
            'url' => $data['url'],
            'track' => $track,
            'keyword' => isset($data['keyword']) ? mb_substr(trim($data['keyword']), 0, 255) : null,
            'job_type' => $jobType,
            'hourly_min' => $hourlyMin,
            'hourly_max' => $hourlyMax,
            // A budget means nothing on an hourly job.
            'fixed_budget' => $jobType === UpworkJobType::Fixed && ($data['fixed_budget'] ?? 0) > 0 ? (float) $data['fixed_budget'] : null,
            'experience_level' => isset($data['experience_level']) ? Str::of($data['experience_level'])->lower()->replace([' ', '-'], '_')->toString() : null,
            'duration' => isset($data['duration']) ? mb_strtolower($data['duration']) : null,
            'skills' => array_values($data['skills'] ?? []),
            'proposals_count' => $data['proposals_count'] ?? null,
            'client_country' => $data['client_country'] ?? null,
            // Unknown stays null: the hard rules send null to review, never skip.
            'client_payment_verified' => isset($data['client_payment_verified']) ? filter_var($data['client_payment_verified'], FILTER_VALIDATE_BOOLEAN) : null,
            'client_total_spent' => $data['client_total_spent'] ?? null,
            'client_hire_rate' => $data['client_hire_rate'] ?? null,
            'client_rating' => $data['client_rating'] ?? null,
            'client_reviews_count' => $data['client_reviews_count'] ?? null,
            'screening_questions' => $questions,
            'details_fetched_at' => $questions !== null ? now() : null,
            'raw' => $raw ?: null,
            'posted_at' => $postedAt,
        ];
    }

    /**
     * The keyword decides the track when it is one of the plan's keywords;
     * otherwise a valid track sent with the job is used.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $settings
     */
    private function track(array $data, array $settings): ?UpworkTrack
    {
        $keyword = Str::lower(trim((string) ($data['keyword'] ?? '')));

        foreach (UpworkTrack::cases() as $track) {
            $keywords = array_map(fn ($value) => Str::lower(trim((string) $value)), $settings['tracks'][$track->value]['keywords'] ?? []);

            if ($keyword !== '' && in_array($keyword, $keywords, true)) {
                return $track;
            }
        }

        return UpworkTrack::tryFrom((string) ($data['track'] ?? ''));
    }

    /**
     * One search's filters. A value the job does not state (no rate, no
     * level) does not exclude it; the hard rules and fit check decide.
     *
     * @param  array<string, mixed>  $job  normalised attributes
     * @param  array<string, mixed>  $filters
     */
    public function matches(array $job, array $filters): bool
    {
        $jobType = UpworkJobType::tryFrom((string) ($filters['job_type'] ?? ''));

        if ($jobType && $job['job_type'] !== $jobType) {
            return false;
        }

        $levels = array_map('strtolower', $filters['experience_levels'] ?? []);
        if ($levels !== [] && $job['experience_level'] && ! in_array($job['experience_level'], ['none', ...$levels], true)) {
            return false;
        }

        if (isset($filters['fixed_budget_min']) && $job['job_type'] === UpworkJobType::Fixed) {
            if ($job['fixed_budget'] === null || $job['fixed_budget'] < (float) $filters['fixed_budget_min']) {
                return false;
            }
        }

        if (filled($filters['fixed_budget_max'] ?? null) && $job['fixed_budget'] !== null && $job['fixed_budget'] > (float) $filters['fixed_budget_max']) {
            return false;
        }

        $topRate = $job['hourly_max'] ?? $job['hourly_min'];
        if (isset($filters['hourly_rate_min']) && $job['job_type'] === UpworkJobType::Hourly && $topRate !== null && $topRate < (float) $filters['hourly_rate_min']) {
            return false;
        }

        $countries = array_map(fn ($country) => Str::lower(trim((string) $country)), $filters['client_countries'] ?? []);
        if ($countries !== [] && ! in_array(Str::lower((string) $job['client_country']), $countries, true)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, array<string, mixed>>
     */
    private function enabledSearches(array $settings): array
    {
        $searches = [];

        foreach (UpworkSearch::cases() as $search) {
            $filters = $settings['searches'][$search->value] ?? [];

            if ($filters['enabled'] ?? false) {
                $searches[$search->value] = $filters;
            }
        }

        return $searches;
    }
}
