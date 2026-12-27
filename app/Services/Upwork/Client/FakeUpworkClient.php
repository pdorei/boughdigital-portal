<?php

namespace App\Services\Upwork\Client;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Reads jobs from a JSON fixture (the same node shape the GraphQL API returns)
 * so the pipeline can run before the Upwork API key is approved. Fixtures use
 * "posted_minutes_ago" instead of a fixed publishedDateTime so they stay
 * fresh, and keep job-details data under "details" so search results look
 * like the real ones (no screening questions). No network calls are made.
 */
class FakeUpworkClient implements UpworkClient
{
    /** Total calls of both kinds, the way a run counts them. */
    public int $calls = 0;

    public int $searchCalls = 0;

    /** @var list<string> */
    public array $detailRequests = [];

    /** @var list<UpworkSearchQuery> */
    public array $queries = [];

    /** Jobs on one page; null puts everything on one page. */
    public ?int $pageSize = null;

    private ?string $cursor = null;

    /**
     * Fixtures never return partial data; tests may queue warnings here to
     * see how a run records them.
     *
     * @var list<array{type: string, message: string, fields: list<string>}>
     */
    public array $pendingWarnings = [];

    /**
     * @param  list<array<string, mixed>>|null  $nodes  null loads the fixture file
     * @param  int|null  $rateLimitAfter  throw a rate limit on this call number, counting both kinds (testing)
     */
    public function __construct(private ?array $nodes = null, private ?int $rateLimitAfter = null) {}

    public function searchJobs(UpworkSearchQuery $query): array
    {
        $this->searchCalls++;
        $this->queries[] = $query;
        $this->countCall();

        // Mimics Upwork: any keyword matches (one keyword unless combined),
        // and the server-side filters are applied.
        $jobs = collect($this->nodes())
            ->filter(fn (array $node) => Str::contains(
                Str::lower(($node['title'] ?? '').' '.($node['description'] ?? '')),
                array_map(Str::lower(...), $query->keywords),
            ))
            ->filter(fn (array $node) => $this->passesServerFilters($node, $query->serverFilters))
            ->map(fn (array $node) => UpworkJobData::fromNode(Arr::except($this->withPostedTime($node), ['details'])))
            ->filter()
            ->sortByDesc(fn (UpworkJobData $job) => $job->postedAt?->getTimestamp())
            ->values();

        $start = (int) $query->after;
        $end = $start + ($this->pageSize ?? $jobs->count());
        $this->cursor = $end < $jobs->count() ? (string) $end : null;

        return $jobs->slice($start, $end - $start)->values()->all();
    }

    public function nextCursor(): ?string
    {
        return $this->cursor;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $filters
     */
    private function passesServerFilters(array $node, array $filters): bool
    {
        if (isset($filters['jobType_eq'])) {
            $hourly = (float) ($node['hourlyBudgetMax']['rawValue'] ?? 0) > 0 || (float) ($node['hourlyBudgetMin']['rawValue'] ?? 0) > 0;
            if (($filters['jobType_eq'] === 'HOURLY') !== $hourly) {
                return false;
            }
        }

        if (isset($filters['experienceLevel_eq']) && isset($node['experienceLevel'])
            && strtoupper((string) $node['experienceLevel']) !== $filters['experienceLevel_eq']) {
            return false;
        }

        if (isset($filters['locations_any'])) {
            $country = Str::lower((string) ($node['client']['location']['country'] ?? ''));

            return in_array($country, array_map(Str::lower(...), $filters['locations_any']), true);
        }

        return true;
    }

    public function jobDetails(string $postingId): ?UpworkJobDetails
    {
        $this->detailRequests[] = $postingId;
        $this->countCall();

        $node = collect($this->nodes())->first(fn (array $node) => in_array($postingId, [$node['id'] ?? null, $node['ciphertext'] ?? null], true));

        if (! $node) {
            return null;
        }

        $details = $node['details'] ?? [];

        return new UpworkJobDetails(
            screeningQuestions: array_values(array_filter((array) ($details['screeningQuestions'] ?? []))) ?: null,
            clientPaymentVerified: array_key_exists('paymentVerified', $details) ? UpworkJobData::paymentVerified($details['paymentVerified']) : null,
            clientCountry: $details['country'] ?? null,
            jobType: UpworkJobData::contractType($details['contractType'] ?? null),
            raw: $details,
        );
    }

    public function pullWarnings(): array
    {
        [$warnings, $this->pendingWarnings] = [$this->pendingWarnings, []];

        return $warnings;
    }

    private function countCall(): void
    {
        $this->calls++;

        if ($this->rateLimitAfter !== null && $this->calls >= $this->rateLimitAfter) {
            throw new UpworkRateLimitedException('Rate limit reached (fixture).');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function nodes(): array
    {
        if ($this->nodes !== null) {
            return $this->nodes;
        }

        $path = config('upwork.fixtures_path');

        return is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function withPostedTime(array $node): array
    {
        if (isset($node['posted_minutes_ago'])) {
            $node['publishedDateTime'] = now()->subMinutes((int) $node['posted_minutes_ago'])->toIso8601String();
        }

        return $node;
    }
}
