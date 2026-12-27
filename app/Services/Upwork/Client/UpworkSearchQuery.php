<?php

namespace App\Services\Upwork\Client;

use App\Models\UpworkCategory;

/**
 * One page of one Upwork search (one API call), newest first.
 *
 * - Per keyword: $keywords has one entry, sent as searchExpression_eq
 *   (upwork-graphql-docs.html:73453).
 * - Combined: all of a category's keywords in one call, sent as
 *   searchTerm_eq.orTerms_any (73471, SearchTerm.orTerms_any 80176: "Results
 *   must contain at least one of the search terms"). The docs say it checks
 *   "the job detailed description"; whether a multi-word keyword is matched as
 *   a phrase is not documented (UNVERIFIED), hence the compare option.
 *
 * $serverFilters come from UpworkSearchFilters::serverFilters(); everything
 * else is filtered in code.
 */
final readonly class UpworkSearchQuery
{
    /**
     * @param  list<string>  $keywords
     * @param  array<string, mixed>  $serverFilters
     */
    public function __construct(
        public array $keywords,
        public UpworkCategory $category,
        public bool $combined = false,
        public array $serverFilters = [],
        public ?string $after = null,
        public int $page = 1,
    ) {}

    /** The same search, one page further. */
    public function next(string $cursor): self
    {
        return new self($this->keywords, $this->category, $this->combined, $this->serverFilters, $cursor, $this->page + 1);
    }

    /** A short label for run errors and the job's "keyword" column. */
    public function label(): string
    {
        return $this->combined ? implode(' | ', $this->keywords) : ($this->keywords[0] ?? '');
    }

    /**
     * The marketPlaceJobFilter variable.
     *
     * @return array<string, mixed>
     */
    public function filter(): array
    {
        $keywords = $this->combined
            ? ['searchTerm_eq' => ['orTerms_any' => array_values($this->keywords)]]
            : ['searchExpression_eq' => $this->keywords[0] ?? ''];

        return [...$keywords, ...$this->serverFilters];
    }
}
