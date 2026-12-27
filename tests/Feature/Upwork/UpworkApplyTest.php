<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Jobs\Upwork\ExpireUpworkItems;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Services\Upwork\UpworkApplyService;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkProposalSubmitter;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Apply (createJobProposal): off by default, a single-use confirmation token,
 * one send at a time, freelancer only, never boosted, and only an explicit
 * SUCCESS marks a proposal sent. Every Upwork call is faked.
 */
class UpworkApplyTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private const GRAPHQL_URL = 'api.upwork.com/graphql';

    private UpworkProposal $proposal;

    /** @var list<array<string, mixed>> */
    private array $organizations = [
        ['organizationId' => 'org-free', 'organizationType' => 'SoleProprietor', 'organizationLegacyType' => 'Vendor', 'title' => 'Robert Reeve'],
        ['organizationId' => 'org-agency', 'organizationType' => 'Business', 'organizationLegacyType' => 'Vendor', 'title' => 'Some Agency'],
        ['organizationId' => 'org-client', 'organizationType' => 'Business', 'organizationLegacyType' => 'Client', 'title' => 'Client company'],
    ];

    /** @var array<string, mixed> */
    private array $mutationResult = ['newProposalId' => 'prop-777', 'status' => 'SUCCESS', 'error' => null];

    private bool $mutationFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['upwork.driver' => 'graphql']);
        Http::preventStrayRequests();
        $this->connectUpwork();
        $this->proposal = $this->approvedProposal();
        $this->fakeUpworkApi();
    }

    private function approvedProposal(string $id = '1001'): UpworkProposal
    {
        $job = UpworkJob::query()->create([
            'upwork_job_id' => '~01'.$id, 'title' => 'SEO writer '.$id, 'url' => 'https://www.upwork.com/jobs/~01'.$id, 'track' => 'content',
            'job_type' => 'hourly', 'contract_type' => 'hourly', 'hourly_max' => 50, 'first_seen_at' => now(), 'posted_at' => now(), 'status' => UpworkJobStatus::Accepted,
            'details_fetched_at' => now(), 'raw' => ['id' => $id, 'ciphertext' => '~01'.$id],
        ]);

        $proposal = UpworkProposal::query()->create([
            'upwork_job_id' => $job->id, 'bid_type' => 'hourly', 'proposal_type' => 'hourly', 'bid_amount' => 45,
            'cover_letter' => 'I write long-form SEO articles. Email me at rob@example.com.',
            'screening_answers' => [['question' => 'Rate?', 'answer' => 'Call +61 412 345 678']],
            'status' => UpworkProposalStatus::Approved, 'approved_at' => now(), 'expires_at' => now()->addHours(2),
        ]);

        // Approval binds the exact content that may be sent.
        $proposal->forceFill(['approved_content_hash' => $proposal->contentHash()])->save();

        return $proposal;
    }

    private function enableApply(bool $enabled = true): void
    {
        app(UpworkSettingsService::class)->update(['apply' => ['enabled' => $enabled]], $this->superAdmin());
    }

    private function fakeUpworkApi(): void
    {
        Http::fake([self::GRAPHQL_URL => function (Request $request) {
            if (str_contains($request['query'], 'applyIdentity')) {
                return Http::response(['data' => ['user' => ['id' => 'user-1', 'rid' => 'rid-1'], 'companySelector' => ['items' => $this->organizations]]]);
            }

            if (str_contains($request['query'], 'createJobProposal')) {
                if ($this->mutationFails) {
                    return Http::failedConnection('cURL error 28: Operation timed out')($request);
                }

                return Http::response(['data' => ['createJobProposal' => $this->mutationResult]]);
            }

            return Http::response(['errors' => [['message' => 'unexpected query']]], 400);
        }]);
    }

    private function token(?UpworkProposal $proposal = null): string
    {
        $proposal ??= $this->proposal;

        return $this->actingAs($this->superAdmin())
            ->postJson("/admin/api/upwork/proposals/{$proposal->id}/apply-token")
            ->assertOk()
            ->json('data.token');
    }

    private function send(string $token, ?UpworkProposal $proposal = null, int $connects = 0): TestResponse
    {
        $proposal ??= $this->proposal;

        return $this->actingAs($this->superAdmin())
            ->postJson("/admin/api/upwork/proposals/{$proposal->id}/apply", ['token' => $token, 'confirm' => true, 'connects' => $connects]);
    }

    private function mutationRequests(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request['query'], 'createJobProposal'))->values()->all();
    }

    public function test_apply_is_off_by_default(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->getJson("/admin/api/upwork/proposals/{$this->proposal->id}")->assertOk()->assertJsonPath('data.can.apply', false);
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonPath('errors.apply.0', fn (string $message) => str_contains($message, 'Search settings'));

        Http::assertNothingSent();
    }

    public function test_a_confirmed_send_is_marked_sent_with_the_upwork_proposal_id(): void
    {
        $this->enableApply();
        $admin = $this->superAdmin();

        $this->actingAs($admin)->getJson("/admin/api/upwork/proposals/{$this->proposal->id}")->assertJsonPath('data.can.apply', true);

        $issued = $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")->assertOk();
        $issued->assertJsonPath('data.summary.client_url', 'https://www.upwork.com/jobs/~011001')
            ->assertJsonPath('data.summary.proposal_type', 'hourly')
            ->assertJsonPath('data.summary.sends_as', 'Robert Reeve');
        $this->assertNotSame($issued->json('data.token'), $this->proposal->refresh()->submit_token_hash, 'Only a hash is stored.');

        $this->send($issued->json('data.token'))->assertOk()->assertJsonPath('data.status', 'sent');

        $proposal = $this->proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Sent, $proposal->status);
        $this->assertSame('prop-777', $proposal->upwork_proposal_id);
        $this->assertSame(UpworkJobStatus::ProposalSent, $proposal->job->status);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.proposal_submitted']);
        $this->assertCount(1, $this->mutationRequests());
    }

    public function test_the_request_is_sent_as_the_freelancer_without_boost_or_contact_details(): void
    {
        $this->enableApply();
        $this->send($this->token())->assertOk();

        [$request] = $this->mutationRequests()[0];
        $input = $request['variables']['input'];

        $this->assertSame(UpworkProposalSubmitter::INPUT_KEYS, array_keys($input));
        $this->assertArrayNotHasKey('agencyOrgId', $input);
        $this->assertArrayNotHasKey('boostBidAmount', $input);
        $this->assertStringNotContainsString('agencyOrgId', $request->body());
        $this->assertStringNotContainsString('boostBidAmount', $request->body());
        $this->assertSame('org-free', $input['teamOrgId']);
        $this->assertSame(['org-free'], $request->header('X-Upwork-API-TenantId'));
        $this->assertSame(['id' => 'user-1', 'oDeskUserID' => 'rid-1'], $input['selectedContractor']);
        $this->assertSame('1001', $input['jobReference']);
        $this->assertEquals(45, $input['chargedAmount']);
        $this->assertStringNotContainsString('rob@example.com', $input['coverLetter']);
        $this->assertStringNotContainsString('412 345 678', $input['questions'][0]['answer']);
    }

    public function test_a_token_works_once_and_expires(): void
    {
        $this->enableApply();
        $token = $this->token();

        $this->send(str_repeat('x', 48))->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        $this->send($token)->assertOk();
        $this->send($token)->assertUnprocessable()->assertJsonValidationErrors(['apply']);

        $other = $this->approvedProposal('2002');
        $expired = $this->token($other);
        $this->travel(UpworkApplyService::TOKEN_TTL_MINUTES + 1)->minutes();
        $this->send($expired, $other)->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        $this->assertSame(UpworkProposalStatus::Approved, $other->refresh()->status);

        $this->assertCount(1, $this->mutationRequests());
    }

    public function test_the_confirm_flag_is_required(): void
    {
        $this->enableApply();
        $token = $this->token();

        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply", ['token' => $token])
            ->assertUnprocessable()->assertJsonValidationErrors(['confirm']);
        $this->assertCount(0, $this->mutationRequests());
    }

    public function test_an_explicit_upwork_refusal_returns_the_proposal_to_approved(): void
    {
        $this->enableApply();
        $this->mutationResult = ['newProposalId' => null, 'status' => 'FAILURE', 'error' => 'JOB_IS_NOT_ACTIVE'];

        $this->send($this->token())->assertUnprocessable()->assertJsonPath('data.status', 'approved');

        $proposal = $this->proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Approved, $proposal->status);
        $this->assertNull($proposal->upwork_proposal_id);
        $this->assertStringContainsString('JOB_IS_NOT_ACTIVE', $proposal->submission_error);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.proposal_submit_failed']);
        $this->assertSame(UpworkJobStatus::Accepted, $proposal->job->refresh()->status);

        // Upwork said no, so sending again is allowed.
        $this->mutationResult = ['newProposalId' => 'prop-777', 'status' => 'SUCCESS', 'error' => null];
        $this->send($this->token())->assertOk()->assertJsonPath('data.status', 'sent');
    }

    public function test_pending_or_an_unconfirmed_success_is_never_marked_sent_and_never_resent(): void
    {
        $this->enableApply();

        foreach ([
            [['newProposalId' => 'p-1', 'status' => 'PENDING', 'error' => null], 'p-1'],
            [['newProposalId' => null, 'status' => 'SUCCESS', 'error' => null], null],
            [['newProposalId' => null, 'status' => null, 'error' => null], null],
        ] as $index => [$result, $keptId]) {
            $proposal = $index === 0 ? $this->proposal : $this->approvedProposal('40'.$index);
            $this->mutationResult = $result;

            $this->send($this->token($proposal), $proposal)->assertUnprocessable()->assertJsonPath('data.status', 'submission_unknown');

            $proposal->refresh();
            $this->assertSame(UpworkProposalStatus::SubmissionUnknown, $proposal->status, json_encode($result));
            $this->assertSame($keptId, $proposal->upwork_proposal_id);
            $this->assertStringContainsString('couldn\'t confirm', $proposal->submission_error);
            $this->assertSame(UpworkJobStatus::Accepted, $proposal->job->refresh()->status);

            // A resend is refused until someone checks Upwork.
            $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$proposal->id}/apply-token")
                ->assertUnprocessable()->assertJsonPath('errors.apply.0', fn (string $message) => str_contains($message, 'Upwork may already have this proposal'));
            $this->actingAs($this->superAdmin())->getJson("/admin/api/upwork/proposals/{$proposal->id}")
                ->assertJsonPath('data.can.apply', false)->assertJsonPath('data.can.resolve', true);
        }

        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.proposal_submission_unknown']);
        $this->assertCount(3, $this->mutationRequests());
    }

    public function test_a_timeout_is_an_unknown_outcome_not_a_refusal(): void
    {
        $this->enableApply();
        $token = $this->token();
        $this->mutationFails = true;

        $response = $this->send($token)->assertUnprocessable()->assertJsonPath('data.status', 'submission_unknown');

        $this->assertStringContainsString('We couldn\'t confirm whether Upwork received it', $response->json('message'));
        $this->assertStringNotContainsString('did not accept', $response->json('message'));
        $this->assertSame(UpworkProposalStatus::SubmissionUnknown, $this->proposal->refresh()->status);

        $this->mutationFails = false;
        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        $this->assertCount(1, $this->mutationRequests());
    }

    public function test_an_unknown_outcome_is_resolved_by_a_person(): void
    {
        $this->enableApply();
        $this->mutationResult = ['newProposalId' => 'p-9', 'status' => 'PENDING', 'error' => null];
        $this->send($this->token())->assertUnprocessable();
        $admin = $this->superAdmin();

        // "It was sent", with the Connects Upwork charged.
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/resolve-submission", ['sent' => true, 'connects_spent' => 12])
            ->assertOk()->assertJsonPath('data.status', 'sent');
        $proposal = $this->proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Sent, $proposal->status);
        $this->assertSame('p-9', $proposal->upwork_proposal_id);
        $this->assertSame(12, $proposal->connects_spent);
        $this->assertSame($admin->id, $proposal->submission_checked_by);
        $this->assertNotNull($proposal->submission_checked_at);
        $this->assertSame(UpworkJobStatus::ProposalSent, $proposal->job->refresh()->status);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.proposal_submission_resolved']);

        // A resolved proposal cannot be resolved again.
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/resolve-submission", ['sent' => false])
            ->assertUnprocessable();

        // "It wasn't sent": back to Approved, and it can be sent.
        $other = $this->approvedProposal('5005');
        $this->send($this->token($other), $other)->assertUnprocessable();
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$other->id}/resolve-submission", ['sent' => false])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(UpworkProposalStatus::Approved, $other->refresh()->status);
        $this->mutationResult = ['newProposalId' => 'prop-5', 'status' => 'SUCCESS', 'error' => null];
        $this->send($this->token($other), $other)->assertOk()->assertJsonPath('data.status', 'sent');
    }

    public function test_only_an_unknown_outcome_can_be_resolved(): void
    {
        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/resolve-submission", ['sent' => true])
            ->assertUnprocessable();
        $this->assertSame(UpworkProposalStatus::Approved, $this->proposal->refresh()->status);
    }

    public function test_expiry_never_touches_an_unknown_outcome(): void
    {
        $this->proposal->forceFill(['status' => UpworkProposalStatus::SubmissionUnknown, 'expires_at' => now()->subHour()])->save();
        $this->proposal->job->forceFill(['first_seen_at' => now()->subDays(30), 'posted_at' => now()->subDays(30)])->save();

        app()->call([new ExpireUpworkItems, 'handle']);

        $this->assertSame(UpworkProposalStatus::SubmissionUnknown, $this->proposal->refresh()->status);
    }

    public function test_only_one_proposal_is_sent_at_a_time(): void
    {
        $this->enableApply();
        $stuck = $this->approvedProposal('3003');
        $stuck->forceFill(['status' => UpworkProposalStatus::Submitting, 'submission_started_at' => now()])->save();

        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonValidationErrors(['apply']);

        // A send left "submitting" by a crash may have reached Upwork: after
        // 15 minutes it becomes an unknown outcome, never Approved again.
        $this->travel(UpworkApplyService::STALE_MINUTES + 1)->minutes();
        $this->send($this->token())->assertOk();

        $stuck->refresh();
        $this->assertSame(UpworkProposalStatus::SubmissionUnknown, $stuck->status);
        $this->assertStringContainsString('couldn\'t confirm', $stuck->submission_error);
        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$stuck->id}/apply-token")
            ->assertUnprocessable()->assertJsonValidationErrors(['apply']);
    }

    public function test_the_confirm_summary_shows_the_full_letter_and_answers(): void
    {
        $this->enableApply();

        $summary = $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertOk()->json('data.summary');

        $this->assertSame($this->proposal->cover_letter, $summary['cover_letter']);
        $this->assertSame([['question' => 'Rate?', 'answer' => 'Call +61 412 345 678']], $summary['answers']);
    }

    public function test_editing_an_approved_proposal_needs_a_new_approval(): void
    {
        $this->enableApply();
        $admin = $this->superAdmin();
        $token = $this->token();

        $this->actingAs($admin)->patchJson("/admin/api/upwork/proposals/{$this->proposal->id}", ['bid_amount' => 55])
            ->assertOk()->assertJsonPath('data.status', 'pending');

        $proposal = $this->proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Pending, $proposal->status);
        $this->assertNull($proposal->approved_at);
        $this->assertNull($proposal->approved_content_hash);
        $this->assertNull($proposal->submit_token_hash);

        // The token issued before the edit is dead, even after a new approval.
        $this->send($token)->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$proposal->id}/approve")->assertOk();
        $this->send($token)->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        $this->send($this->token())->assertOk();
        $this->assertCount(1, $this->mutationRequests());
    }

    public function test_an_approval_without_a_recorded_text_must_be_repeated(): void
    {
        $this->enableApply();
        $this->proposal->forceFill(['approved_content_hash' => null])->save();
        $admin = $this->superAdmin();

        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonPath('errors.apply.0', fn (string $message) => str_contains($message, 'Approve it again'));

        $this->actingAs($admin)->getJson("/admin/api/upwork/proposals/{$this->proposal->id}")->assertJsonPath('data.can.approve', true);
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/approve")->assertOk();
        $this->actingAs($admin)->getJson("/admin/api/upwork/proposals/{$this->proposal->id}")->assertJsonPath('data.can.approve', false);
        $this->send($this->token())->assertOk();
    }

    public function test_saving_unchanged_content_keeps_the_approval(): void
    {
        $this->actingAs($this->superAdmin())->patchJson("/admin/api/upwork/proposals/{$this->proposal->id}", ['bid_amount' => 45])
            ->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_a_token_is_bound_to_the_approved_content(): void
    {
        $this->enableApply();
        $token = $this->token();

        // Changed behind the app's back: the stored approval no longer matches.
        $this->proposal->forceFill(['cover_letter' => 'Something else entirely.'])->save();

        $this->send($token)->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonPath('errors.apply.0', fn (string $message) => str_contains($message, 'changed after it was approved'));
        $this->assertCount(0, $this->mutationRequests());
    }

    public function test_an_agency_only_or_ambiguous_account_cannot_send(): void
    {
        $this->enableApply();

        foreach ([[$this->organizations[1]], [$this->organizations[0], [...$this->organizations[0], 'organizationId' => 'org-free-2']]] as $organizations) {
            $this->organizations = $organizations;
            $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
                ->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        }

        $this->assertCount(0, $this->mutationRequests());
    }

    public function test_a_locked_apply_schema_blocks_sending(): void
    {
        $this->enableApply();
        $integration = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $check = $this->passedSchemaCheck();
        $check['groups']['apply'] = ['ok' => false, 'missing' => ['CreateJobProposalInput.teamOrgId']];
        $integration->settings = [...$integration->settings, 'schema_check' => $check];
        $integration->save();

        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonPath('errors.apply.0', fn (string $message) => str_contains($message, 'teamOrgId'));

        Http::assertNothingSent();
    }

    public function test_a_proposal_without_a_confirmed_job_type_cannot_be_sent(): void
    {
        $this->enableApply();
        $this->proposal->forceFill(['proposal_type' => null])->save();

        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonPath('errors.apply.0', fn (string $message) => str_contains($message, 'Job type not confirmed by Upwork'));
        $this->actingAs($this->superAdmin())->getJson("/admin/api/upwork/proposals/{$this->proposal->id}")
            ->assertJsonPath('data.apply_blocked_reason', fn (string $message) => str_contains($message, 'Job type not confirmed by Upwork'))
            ->assertJsonPath('data.can.send', true);

        $this->proposal->forceFill(['proposal_type' => 'fixed'])->save();
        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonValidationErrors(['apply']);

        Http::assertNothingSent();
    }

    public function test_fixture_mode_never_sends(): void
    {
        config(['upwork.driver' => 'fake']);
        $this->enableApply();

        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")
            ->assertUnprocessable()->assertJsonValidationErrors(['apply']);
        Http::assertNothingSent();
    }

    // --- Connects ------------------------------------------------------------

    /** @param array<string, mixed> $bidding */
    private function connectsSettings(array $bidding): void
    {
        app(UpworkSettingsService::class)->update(['bidding' => $bidding], $this->superAdmin());
    }

    public function test_the_connects_cost_must_be_entered_before_sending(): void
    {
        $this->enableApply();

        $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply", ['token' => $this->token(), 'confirm' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['connects']);
        $this->assertCount(0, $this->mutationRequests());
    }

    public function test_balance_and_daily_limit_are_shown_and_a_cost_above_them_is_refused(): void
    {
        $this->enableApply();
        $this->connectsSettings(['connects_balance' => 60, 'connects_balance_floor' => 10, 'daily_connects_cap' => 20]);
        $admin = $this->superAdmin();

        $issued = $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")->assertOk()
            ->assertJsonPath('data.summary.connects', ['balance' => 60, 'source' => 'typed', 'used_today' => 0, 'daily_limit' => 20]);
        $token = $issued->json('data.token');

        $this->send($token, connects: 61)->assertUnprocessable()->assertJsonPath('errors.connects.0', fn (string $message) => str_contains($message, 'the balance is 60'));
        $this->send($token, connects: 21)->assertUnprocessable()->assertJsonPath('errors.connects.0', fn (string $message) => str_contains($message, 'limit of 20'));
        $this->assertCount(0, $this->mutationRequests());
        $this->assertSame(UpworkProposalStatus::Approved, $this->proposal->refresh()->status);

        // The refusal did not use up the confirmation. A send counts once: in the limit and off the balance.
        $this->send($token, connects: 12)->assertOk()->assertJsonPath('data.connects_spent', 12);
        $this->assertSame(48, app(UpworkSettingsService::class)->get('bidding.connects_balance'));

        $other = $this->approvedProposal('2002');
        $second = $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$other->id}/apply-token")->assertJsonPath('data.summary.connects.used_today', 12);
        $this->send($second->json('data.token'), $other, 9)->assertUnprocessable()->assertJsonValidationErrors(['connects']);
        $this->assertCount(1, $this->mutationRequests());
    }

    public function test_the_balance_comes_from_upwork_when_the_key_may_read_it(): void
    {
        $this->enableApply();
        $this->connectsSettings(['connects_balance' => 60]);
        $integration = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $check = $this->passedSchemaCheck();
        $check['groups']['connects'] = ['ok' => true, 'missing' => []];
        $integration->forceFill(['settings' => [...$integration->settings, 'schema_check' => $check]])->save();
        Http::swap(new Factory);
        Http::fake([self::GRAPHQL_URL => fn (Request $request) => str_contains($request['query'], 'connectsSummary')
            ? Http::response(['data' => ['connectsSummary' => ['connectsBalance' => 7]]])
            : Http::response(['data' => ['user' => ['id' => 'user-1', 'rid' => 'rid-1'], 'companySelector' => ['items' => $this->organizations]]])]);

        $token = $this->actingAs($this->superAdmin())->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/apply-token")->assertOk()
            ->assertJsonPath('data.summary.connects.balance', 7)->assertJsonPath('data.summary.connects.source', 'upwork')->json('data.token');

        $this->send($token, connects: 8)->assertUnprocessable()->assertJsonValidationErrors(['connects']);
        $this->assertCount(0, $this->mutationRequests());
    }

    public function test_an_unknown_outcome_counts_towards_the_limit_and_a_refusal_does_not(): void
    {
        $this->enableApply();
        $this->connectsSettings(['connects_balance' => 100, 'daily_connects_cap' => 50]);
        $admin = $this->superAdmin();
        $used = fn (): int => app(UpworkProposalService::class)->connectsUsedToday();
        $balance = fn () => app(UpworkSettingsService::class)->get('bidding.connects_balance');

        $this->mutationResult = ['newProposalId' => null, 'status' => 'FAILURE', 'error' => 'NOT_ENOUGH_CONNECTS_BALANCE'];
        $this->send($this->token(), connects: 10)->assertUnprocessable()->assertJsonPath('data.status', 'approved');
        $this->assertSame([0, 100, null], [$used(), $balance(), $this->proposal->refresh()->connects_spent]);

        $this->mutationResult = ['newProposalId' => null, 'status' => 'PENDING', 'error' => null];
        $this->send($this->token(), connects: 10)->assertUnprocessable()->assertJsonPath('data.status', 'submission_unknown');
        $this->assertSame([10, 100], [$used(), $balance()]);

        // "It was sent" without another figure keeps the cost and takes it off the balance once.
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/resolve-submission", ['sent' => true])->assertOk();
        $this->assertSame([10, 90], [$used(), $balance()]);
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$this->proposal->id}/resolve-submission", ['sent' => true])->assertUnprocessable();
        $this->assertSame([10, 90], [$used(), $balance()]);

        // "It was not sent" gives the Connects back to the limit.
        $other = $this->approvedProposal('2002');
        $this->send($this->token($other), $other, 5)->assertUnprocessable();
        $this->assertSame(15, $used());
        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$other->id}/resolve-submission", ['sent' => false])->assertOk();
        $this->assertSame([10, 90], [$used(), $balance()]);
        $this->assertCount(3, $this->mutationRequests());
    }

    public function test_the_token_hash_is_never_returned(): void
    {
        $this->enableApply();
        $this->token();

        $response = $this->actingAs($this->superAdmin())->getJson("/admin/api/upwork/proposals/{$this->proposal->id}");

        $this->assertStringNotContainsString('submit_token', $response->getContent());
        $this->assertStringNotContainsString((string) $this->proposal->refresh()->submit_token_hash, $response->getContent());
    }
}
