<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Models\UpworkProposal;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\GraphqlUpworkClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/**
 * The only place the application writes to Upwork: createJobProposal, sent as
 * the freelancer (never an agency), without a boost. Called only by
 * UpworkApplyService after a person confirmed that exact proposal with a
 * single-use token, and only while the schema-check lock is open.
 *
 * Citations ("docs:") are line numbers in upwork-docs/upwork-graphql-docs.html.
 *
 * - mutation createJobProposal(input: CreateJobProposalInput!) :22709-22771,
 *   required permission "Submit Proposal" :22721.
 * - Response CreateJobProposalResponse :42150-42162: newProposalId, status
 *   (SUCCESS | FAILURE | PENDING :65088-65102), error (CreateJobProposalError,
 *   OK or a pre-apply validation reason :64639-64896).
 * - Input fields sent (CreateJobProposalInput :64939-65031): selectedContractor
 *   :64939 {id :65454, oDeskUserID :65460}, jobReference :64945, chargedAmount
 *   :64951, coverLetter :64963, questions :64969 {question :65403, answer
 *   :65409}, teamOrgId :65017.
 * - Never sent: boostBidAmount :64999 (no boost), agencyOrgId :65011 (not an
 *   agency), and the optional sri, uma*, attachments, gitHubRepoLink,
 *   occupationId, estimatedDuration, milestones.
 * - Organization context: X-Upwork-API-TenantId :1560-1561, value from
 *   companySelector :1564, :13101-13117 (items :50460; organizationId :50511,
 *   organizationType :50521 Business | SoleProprietor :62851-62859,
 *   organizationLegacyType :50526 Client | Vendor :62803-62809, title :50501).
 * - user :16405 (CurrentUser id :51068 "Unique user identifier", rid :51084
 *   "Record ID").
 *
 * UNVERIFIED (the docs name the fields but not where their values come from;
 * confirm on the first live Apply and correct here):
 * - selectedContractor.id ("Contractor UID") = user.id
 * - selectedContractor.oDeskUserID ("oDesk user ID") = user.rid
 * - jobReference ("Job reference ID") = the job posting's id, the same id
 *   marketplaceJobPosting takes (:4138)
 * - teamOrgId ("Team organization UID") = the freelancer's own organization
 *   (legacy type Vendor, type SoleProprietor), also sent as the tenant header
 * - chargedAmount = the bid (hourly rate for hourly jobs, total for fixed)
 */
class UpworkProposalSubmitter
{
    /**
     * Fields the schema-check lock must find before Apply opens, by type.
     * "Query" and "Mutation" are the root operation types.
     *
     * @var array<string, list<string>>
     */
    public const SCHEMA = [
        'Mutation' => ['createJobProposal'],
        'Query' => ['user', 'companySelector'],
        'CreateJobProposalInput' => ['selectedContractor', 'jobReference', 'chargedAmount', 'coverLetter', 'questions', 'teamOrgId'],
        'CreateProposalSelectedContractor' => ['id', 'oDeskUserID'],
        'CreateProposalQuestion' => ['question', 'answer'],
        'CreateJobProposalResponse' => ['newProposalId', 'status', 'error'],
        'CurrentUser' => ['id', 'rid'],
        'CompanySelector' => ['items'],
        'CompanySelectorItem' => ['organizationId', 'organizationType', 'organizationLegacyType', 'title'],
    ];

    /** The only input keys ever sent. */
    public const INPUT_KEYS = ['selectedContractor', 'jobReference', 'chargedAmount', 'coverLetter', 'questions', 'teamOrgId'];

    private const MUTATION = <<<'GRAPHQL'
mutation createJobProposal($input: CreateJobProposalInput!) {
  createJobProposal(input: $input) {
    newProposalId
    status
    error
  }
}
GRAPHQL;

    private const IDENTITY_QUERY = <<<'GRAPHQL'
query applyIdentity {
  user { id rid }
  companySelector {
    items { organizationId organizationType organizationLegacyType title }
  }
}
GRAPHQL;

    public function __construct(
        private GraphqlUpworkClient $client,
        private PlatformIntegrationService $integrations,
        private ContactDetailsSanitizer $sanitizer,
    ) {}

    /**
     * The freelancer identity Apply sends as: reused for the schema-check TTL,
     * otherwise looked up with one counted call ("identity").
     *
     * @return array{user_id: string, user_rid: string, organization_id: string, organization_title: string, checked_at: string}
     *
     * @throws UpworkApplyBlocked when there is not exactly one freelancer organization
     */
    public function identity(bool $refresh = false): array
    {
        $stored = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting('apply_identity');

        if (! $refresh && is_array($stored) && isset($stored['checked_at'])
            && CarbonImmutable::parse($stored['checked_at'])->gt(now()->subHours((int) config('upwork.schema_check_ttl_hours', 24)))) {
            return $stored;
        }

        $data = $this->client->post(self::IDENTITY_QUERY, [], 'identity');
        $userId = data_get($data, 'user.id');
        $userRid = data_get($data, 'user.rid');

        $freelancerOrgs = collect(data_get($data, 'companySelector.items') ?? [])
            ->filter(fn ($item) => is_array($item)
                && Str::lower((string) ($item['organizationLegacyType'] ?? '')) === 'vendor'
                && Str::lower((string) ($item['organizationType'] ?? '')) === 'soleproprietor'
                && filled($item['organizationId'] ?? null))
            ->values();

        if (blank($userId) || blank($userRid)) {
            throw new UpworkApplyBlocked('Upwork did not return the freelancer\'s user id, so Apply stays locked.');
        }

        if ($freelancerOrgs->count() !== 1) {
            throw new UpworkApplyBlocked('Apply only sends as the freelancer, never as an agency, and needs exactly one freelancer organization on the account (found '.$freelancerOrgs->count().'). Apply stays locked.');
        }

        $identity = [
            'user_id' => (string) $userId,
            'user_rid' => (string) $userRid,
            'organization_id' => (string) $freelancerOrgs[0]['organizationId'],
            'organization_title' => Str::limit((string) ($freelancerOrgs[0]['title'] ?? ''), 120),
            'checked_at' => now()->toISOString(),
        ];

        $this->integrations->putUpworkSetting('apply_identity', $identity);

        return $identity;
    }

    /**
     * The mutation input for a proposal. Text is sanitized again here, so
     * nothing reaches Upwork with contact details even if a stored draft
     * somehow had them.
     *
     * @param  array{user_id: string, user_rid: string, organization_id: string}  $identity
     * @return array<string, mixed>
     */
    public function input(UpworkProposal $proposal, array $identity): array
    {
        $jobReference = data_get($proposal->job->raw, 'id');

        if (blank($jobReference)) {
            throw new UpworkApplyBlocked('This job has no Upwork posting id, so it cannot be sent through the API.');
        }

        $input = [
            'selectedContractor' => ['id' => $identity['user_id'], 'oDeskUserID' => $identity['user_rid']],
            'jobReference' => (string) $jobReference,
            'chargedAmount' => round((float) $proposal->bid_amount, 2),
            'coverLetter' => $this->sanitizer->sanitize((string) $proposal->cover_letter)['text'],
            'questions' => array_values(array_map(fn (array $item) => [
                'question' => (string) ($item['question'] ?? ''),
                'answer' => $this->sanitizer->sanitize((string) ($item['answer'] ?? ''))['text'],
            ], $proposal->screening_answers ?? [])),
            'teamOrgId' => $identity['organization_id'],
        ];

        if (array_diff(array_keys($input), self::INPUT_KEYS) !== []) {
            throw new LogicException('Apply tried to send an input field that is not allowed.');
        }

        return $input;
    }

    /**
     * Sends the proposal (one counted call, "submit").
     *
     * @param  array{user_id: string, user_rid: string, organization_id: string}  $identity
     * @return array{status: ?string, error: ?string, proposal_id: ?string}
     */
    public function submit(UpworkProposal $proposal, array $identity): array
    {
        $data = $this->client->post(
            self::MUTATION,
            ['input' => $this->input($proposal, $identity)],
            'submit',
            ['X-Upwork-API-TenantId' => $identity['organization_id']],
        );

        $result = data_get($data, 'createJobProposal');

        return [
            'status' => is_array($result) && isset($result['status']) ? strtoupper((string) $result['status']) : null,
            'error' => is_array($result) && isset($result['error']) ? strtoupper((string) $result['error']) : null,
            'proposal_id' => is_array($result) && filled($result['newProposalId'] ?? null) ? (string) $result['newProposalId'] : null,
        ];
    }
}
