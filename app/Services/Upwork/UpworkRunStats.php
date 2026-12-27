<?php

namespace App\Services\Upwork;

use App\Services\Upwork\Client\UpworkSearchQuery;

/**
 * Counts for one check, stored on upwork_runs.search_matches:
 *
 * - found: distinct Upwork jobs the searches returned
 * - new: stored for the first time, per category
 * - skipped: too_old, applied (already applied to on Upwork), filtered (search
 *   filters), already_known (found by an earlier check)
 * - compare: for "Compare search modes", the job ids each mode returned
 */
final class UpworkRunStats
{
    /** @var array<string, true> */
    private array $seen = [];

    /** @var array<string, int> */
    private array $skipped = ['too_old' => 0, 'applied' => 0, 'filtered' => 0, 'already_known' => 0];

    /** @var array<string, int> */
    private array $newByCategory = [];

    /** @var array{combined: array<string, true>, per_keyword: array<string, true>} */
    private array $byMode = ['combined' => [], 'per_keyword' => []];

    private bool $compared = false;

    /** @var list<string> searches with more new jobs than the pages that are read */
    private array $cutOff = [];

    public function returned(UpworkSearchQuery $query, string $upworkJobId): void
    {
        $this->byMode[$query->combined ? 'combined' : 'per_keyword'][$upworkJobId] = true;
    }

    /**
     * True the first time a job id is seen in this check.
     */
    public function firstSighting(string $upworkJobId): bool
    {
        if (isset($this->seen[$upworkJobId])) {
            return false;
        }

        return $this->seen[$upworkJobId] = true;
    }

    public function skip(string $reason): void
    {
        $this->skipped[$reason]++;
    }

    public function added(string $categorySlug): void
    {
        $this->newByCategory[$categorySlug] = ($this->newByCategory[$categorySlug] ?? 0) + 1;
    }

    public function cutOff(string $label): void
    {
        $this->cutOff[] = $label;
    }

    public function compared(): void
    {
        $this->compared = true;
    }

    public function found(): int
    {
        return count($this->seen);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $summary = [
            'found' => $this->found(),
            'new_by_category' => $this->newByCategory,
            'skipped' => $this->skipped,
            'skipped_total' => array_sum($this->skipped),
            // Kept for the overview and older readers.
            'applied_skipped' => $this->skipped['applied'],
            'cut_off' => $this->cutOff,
        ];

        if ($this->compared) {
            $combined = array_keys($this->byMode['combined']);
            $perKeyword = array_keys($this->byMode['per_keyword']);
            $summary['compare'] = [
                'combined' => count($combined),
                'per_keyword' => count($perKeyword),
                'overlap' => count(array_intersect($combined, $perKeyword)),
                'only_combined' => count(array_diff($combined, $perKeyword)),
                'only_per_keyword' => count(array_diff($perKeyword, $combined)),
            ];
        }

        return $summary;
    }
}
