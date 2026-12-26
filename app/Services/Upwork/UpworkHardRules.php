<?php

namespace App\Services\Upwork;

use App\Enums\UpworkJobType;
use App\Models\UpworkJob;

/**
 * Rules applied in code before Claude. Only a value that is known and fails a
 * rule skips a job; a missing value never does. An unknown or unverified
 * payment status caps the job at review: it is still scored, but never
 * accepted automatically and never skipped for that reason.
 *
 * - Client rating: skip when the rating is under min_client_rating AND the
 *   client has min_client_reviews reviews or more (fewer reviews, or no
 *   rating, never skips).
 * - Focus countries: a fixed-price job under the minimum budget from a focus
 *   country (Search settings, "accept any budget") is not skipped; it goes
 *   to review with UpworkSearchFilters::FOCUS_FLAG. The hourly floor has no
 *   exception.
 * - Hourly floor: the search minimum (min_hourly_rate in the job's search
 *   filters), the same value the search filter and the bid rules use.
 */
class UpworkHardRules
{
    /**
     * @param  array<string, mixed>  $fit  the "fit" settings section
     * @param  array<string, mixed>  $filters  the job's search filters (UpworkSearchFilters::effective)
     */
    public function evaluate(UpworkJob $job, array $fit, array $filters = []): HardRuleResult
    {
        $review = [];

        $postedAt = $job->posted_at ?? $job->first_seen_at;

        if ($postedAt !== null && $postedAt->lt(now()->subMinutes((int) $fit['max_job_age_minutes']))) {
            return new HardRuleResult("Posted more than {$fit['max_job_age_minutes']} minutes ago.");
        }

        if ($job->proposals_count !== null && $job->proposals_count > (int) $fit['max_proposals']) {
            return new HardRuleResult("{$job->proposals_count} proposals already (limit {$fit['max_proposals']}).");
        }

        $floor = $filters['min_hourly_rate'] ?? null;

        if ($job->job_type === UpworkJobType::Hourly && filled($floor)) {
            $top = $job->topHourlyRate();

            if ($top !== null && $top > 0 && $top < (float) $floor) {
                return new HardRuleResult("Top hourly rate \${$top} is below the \${$floor} minimum.");
            }
        }

        if ($job->job_type === UpworkJobType::Fixed && $job->fixed_budget !== null && (float) $job->fixed_budget > 0
            && (float) $job->fixed_budget < (float) $fit['min_fixed_budget']) {
            if (! UpworkSearchFilters::focusBelowMinimum($job, $filters, (float) $fit['min_fixed_budget'])) {
                return new HardRuleResult('Budget $'.number_format((float) $job->fixed_budget)." is below the \${$fit['min_fixed_budget']} minimum.");
            }

            $review[] = UpworkSearchFilters::FOCUS_FLAG.' (budget $'.number_format((float) $job->fixed_budget).').';
        }

        if (($fit['client_rating_rule'] ?? false) && $job->client_rating !== null && $job->client_reviews_count !== null
            && (int) $job->client_reviews_count >= (int) ($fit['min_client_reviews'] ?? 5)
            && (float) $job->client_rating < (float) ($fit['min_client_rating'] ?? 4.0)) {
            return new HardRuleResult(sprintf(
                'Client rating %s from %d reviews is under %s.',
                rtrim(rtrim(number_format((float) $job->client_rating, 2), '0'), '.'),
                $job->client_reviews_count,
                rtrim(rtrim(number_format((float) $fit['min_client_rating'], 2), '0'), '.'),
            ));
        }

        if ($job->client_payment_verified === null) {
            $review[] = 'Client payment status is unknown.';
        } elseif ($job->client_payment_verified === false) {
            $review[] = 'Client payment is not verified.';
        }

        return new HardRuleResult(null, $review);
    }
}
