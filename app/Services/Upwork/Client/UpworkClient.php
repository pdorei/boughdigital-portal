<?php

namespace App\Services\Upwork\Client;

/**
 * The only way the application reads from Upwork. Implementations must use
 * Upwork's official API (GraphqlUpworkClient) or local fixtures
 * (FakeUpworkClient): no scraping, browser automation or session cookies.
 * Nothing here writes: the only write (createJobProposal) is in
 * UpworkProposalSubmitter, behind a person's confirmation.
 *
 * Every method call is exactly one API request, counted against the daily
 * budget (UpworkApiBudget) by the real client.
 */
interface UpworkClient
{
    /**
     * One page of the newest jobs for one search (one request). Call nextCursor() right after it.
     *
     * @return list<UpworkJobData>
     *
     * @throws UpworkRateLimitedException when Upwork reports a rate limit; callers stop the run
     * @throws UpworkAuthenticationException when the connection is missing or rejected
     * @throws UpworkApiException for any other API failure
     */
    public function searchJobs(UpworkSearchQuery $query): array;

    /**
     * Where the next page of the last search starts, or null when there is no more. Not an API request.
     */
    public function nextCursor(): ?string;

    /**
     * Details for one job posting (one request): screening questions and the
     * client information the search result does not carry. Null when the job
     * is no longer available.
     *
     * @throws UpworkRateLimitedException|UpworkAuthenticationException|UpworkApiException
     */
    public function jobDetails(string $postingId): ?UpworkJobDetails;

    /**
     * Errors that came back alongside usable data since the last call (the
     * data was kept). Callers record them so a partial result is visible.
     * Not an API request.
     *
     * @return list<array{type: string, message: string, fields: list<string>}>
     */
    public function pullWarnings(): array;
}
