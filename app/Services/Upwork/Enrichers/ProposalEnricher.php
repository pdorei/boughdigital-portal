<?php

namespace App\Services\Upwork\Enrichers;

use App\Models\UpworkJob;

/**
 * Hook for adding to a freshly drafted proposal before it is saved, e.g. a
 * relevant portfolio sentence or a client-specific answer. None are
 * registered yet.
 *
 * Register one in AppServiceProvider::register():
 *
 *     $this->app->tag([MyEnricher::class], ProposalEnricher::TAG);
 *
 * Enrichers run in order after Claude's draft and before the contact-details
 * sanitizer, so nothing an enricher adds can bring contact details back. They
 * must not call Upwork (that would bypass the API budget) and must keep the
 * draft's shape.
 */
interface ProposalEnricher
{
    public const TAG = 'upwork.proposal_enrichers';

    /**
     * @param  array{cover_letter: string, screening_answers: list<array{question: string, answer: string}>, flags: list<string>}  $draft
     * @return array{cover_letter: string, screening_answers: list<array{question: string, answer: string}>, flags: list<string>}
     */
    public function enrich(UpworkJob $job, array $draft): array;
}
