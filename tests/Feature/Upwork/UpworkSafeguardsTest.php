<?php

namespace Tests\Feature\Upwork;

use App\Enums\IntegrationStatus;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\ActivityLog;
use App\Models\PlatformIntegration;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\UpworkClient;
use App\Services\Upwork\ContactDetailsSanitizer;
use App\Services\Upwork\Enrichers\ProposalEnricher;
use App\Services\Upwork\UpworkDriver;
use App\Services\Upwork\UpworkProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Step 5 safeguards that are not about the API itself: the contact-details
 * sanitizer, the enricher hook, credentials on Connections, the explicit
 * production driver and the scheduler-run queue.
 */
class UpworkSafeguardsTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private function sanitize(string $text): array
    {
        return app(ContactDetailsSanitizer::class)->sanitize($text);
    }

    private function acceptedJob(): UpworkJob
    {
        return UpworkJob::query()->create([
            'upwork_job_id' => '~01san', 'title' => 'SEO writer', 'description' => 'Long-form articles.', 'url' => 'https://www.upwork.com/jobs/~01san',
            'track' => 'content', 'job_type' => 'hourly', 'contract_type' => 'hourly', 'hourly_min' => 30, 'hourly_max' => 50, 'proposals_count' => 5,
            'client_payment_verified' => true, 'details_fetched_at' => now(), 'posted_at' => now()->subMinutes(10), 'first_seen_at' => now(),
            'status' => UpworkJobStatus::Accepted,
        ]);
    }

    // --- Contact-details sanitizer ---------------------------------------------

    public function test_the_sanitizer_strips_contact_details(): void
    {
        $result = $this->sanitize('Email rob@example.com, call +61 412 345 678, see https://example.com/work or example.com.au, Skype: rob.reeve, or ping @robreeve.');

        foreach (['rob@example.com', '412 345 678', 'https://example.com', 'example.com.au', 'rob.reeve', '@robreeve'] as $detail) {
            $this->assertStringNotContainsString($detail, $result['text']);
        }
        $this->assertEqualsCanonicalizing(['email address', 'phone number', 'link', 'messaging handle'], array_values(array_unique($result['removed'])));
    }

    public function test_the_sanitizer_keeps_allowed_domains_years_and_prices(): void
    {
        $text = 'Since 2016 I have written 300+ articles at $45 per hour, 2019-2024. My portfolio is on https://www.upwork.com/freelancers/~01abc.';
        $result = $this->sanitize($text);

        $this->assertSame($text, $result['text']);
        $this->assertSame([], $result['removed']);
    }

    public function test_the_sanitizer_always_removes_our_own_domains(): void
    {
        config(['upwork.contact_sanitizer.allowed_domains' => ['upwork.com', 'boughdigital.com']]);

        $result = $this->sanitize('See boughdigital.com and https://boughdigital.com.au/about for samples.');

        $this->assertStringNotContainsString('boughdigital', $result['text']);
        $this->assertNotSame([], $result['removed']);
    }

    public function test_generated_drafts_are_sanitized_and_flagged(): void
    {
        $this->connectClaude();
        $this->fakeClaude($this->coverLetter(180).' Email me at rob@example.com or call 0412 345 678.');

        $proposal = app(UpworkProposalService::class)->generate($this->acceptedJob())['proposal'];

        $this->assertNotNull($proposal);
        $this->assertStringNotContainsString('rob@example.com', $proposal->cover_letter);
        $this->assertStringNotContainsString('0412 345 678', $proposal->cover_letter);
        $this->assertTrue(collect($proposal->quality_flags)->contains(fn (string $flag) => str_contains(strtolower($flag), 'removed')));
        $this->assertSame('hourly', $proposal->proposal_type);
    }

    public function test_edits_are_sanitized_too(): void
    {
        $job = $this->acceptedJob();
        $proposal = UpworkProposal::query()->create([
            'upwork_job_id' => $job->id, 'bid_type' => 'hourly', 'bid_amount' => 40, 'cover_letter' => 'Draft',
            'screening_answers' => [['question' => 'How to reach you?', 'answer' => '']],
            'status' => UpworkProposalStatus::Pending, 'expires_at' => now()->addHour(),
        ]);

        $this->actingAs($this->superAdmin())->patchJson("/admin/api/upwork/proposals/{$proposal->id}", [
            'cover_letter' => $this->coverLetter(160).' Reach me on WhatsApp +61 412 345 678.',
            'screening_answers' => [['question' => 'How to reach you?', 'answer' => 'rob@example.com']],
        ])->assertOk();

        $proposal->refresh();
        $this->assertStringNotContainsString('412 345 678', $proposal->cover_letter);
        $this->assertStringNotContainsString('rob@example.com', $proposal->screening_answers[0]['answer']);
    }

    // --- Enricher hook -----------------------------------------------------------

    public function test_tagged_enrichers_run_before_the_sanitizer(): void
    {
        $this->app->instance('test.enricher', new class implements ProposalEnricher
        {
            public function enrich(UpworkJob $job, array $draft): array
            {
                $draft['cover_letter'] .= ' Case study: example.org/case.';
                $draft['flags'][] = 'Enriched for '.$job->title;

                return $draft;
            }
        });
        $this->app->tag('test.enricher', ProposalEnricher::TAG);

        $this->connectClaude();
        $this->fakeClaude($this->coverLetter(180));

        $proposal = app(UpworkProposalService::class)->generate($this->acceptedJob())['proposal'];

        $this->assertContains('Enriched for SEO writer', $proposal->quality_flags);
        $this->assertStringNotContainsString('example.org', $proposal->cover_letter, 'Enricher output is sanitized as well.');
    }

    // --- Credentials on Connections ----------------------------------------------

    public function test_the_api_key_is_saved_on_connections_and_never_returned(): void
    {
        $this->assertArrayNotHasKey('client_id', config('upwork'));
        $this->assertArrayNotHasKey('client_secret', config('upwork'));

        $admin = $this->superAdmin();

        $this->actingAs($admin)->patchJson('/admin/api/connections/upwork/app', ['client_id' => 'abcd1234'])
            ->assertUnprocessable()->assertJsonValidationErrors(['client_secret']);

        $response = $this->actingAs($admin)->patchJson('/admin/api/connections/upwork/app', ['client_id' => 'abcd1234', 'client_secret' => 'very-SECRET-value'])
            ->assertOk()
            ->assertJsonPath('data.upwork.app_configured', true);
        $this->assertStringNotContainsString('very-SECRET-value', $response->getContent());
        $this->assertStringNotContainsString('abcd1234', $response->getContent());

        $integrations = app(PlatformIntegrationService::class);
        $this->assertSame(['client_id' => 'abcd1234', 'client_secret' => 'very-SECRET-value'], $integrations->upworkApp());

        // A blank secret keeps the saved one.
        $this->actingAs($admin)->patchJson('/admin/api/connections/upwork/app', ['client_id' => 'abcd1234'])->assertOk();
        $this->assertSame('very-SECRET-value', $integrations->upworkApp()['client_secret']);

        $this->assertStringNotContainsString('very-SECRET-value', ActivityLog::query()->get()->toJson());
    }

    public function test_disconnecting_keeps_the_key_and_a_new_client_id_needs_a_new_connection(): void
    {
        $this->connectUpwork();
        $admin = $this->superAdmin();
        $integrations = app(PlatformIntegrationService::class);

        $this->actingAs($admin)->patchJson('/admin/api/connections/upwork/app', ['client_id' => 'other-client-id'])->assertOk();
        $upwork = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $this->assertSame(IntegrationStatus::Disconnected, $upwork->status);
        $this->assertArrayNotHasKey('access_token', $upwork->credentials);
        $this->assertSame(self::UPWORK_CLIENT_SECRET, $integrations->upworkApp()['client_secret']);

        $this->connectUpworkAgain();
        $this->actingAs($admin)->postJson('/admin/api/connections/upwork/disconnect')->assertOk();
        $this->assertSame(['client_id' => 'other-client-id', 'client_secret' => self::UPWORK_CLIENT_SECRET], $integrations->upworkApp());
    }

    private function connectUpworkAgain(): void
    {
        $upwork = PlatformIntegration::query()->where('provider', 'upwork')->firstOrFail();
        $upwork->forceFill([
            'status' => IntegrationStatus::Connected,
            'credentials' => [...$upwork->credentials, 'access_token' => self::UPWORK_TOKEN, 'refresh_token' => self::UPWORK_REFRESH, 'expires_at' => now()->addHour()->getTimestamp()],
        ])->save();
    }

    // --- Driver -----------------------------------------------------------------

    public function test_production_without_an_explicit_driver_fails_loudly(): void
    {
        config(['upwork.driver' => null]);
        $this->assertSame(UpworkDriver::FAKE, UpworkDriver::current(), 'Outside production an unset driver means fixtures.');

        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->assertNotNull(UpworkDriver::problem());
            $this->expectException(RuntimeException::class);
            $this->app->make(UpworkClient::class);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_an_unknown_driver_is_refused(): void
    {
        config(['upwork.driver' => 'scraper']);

        $this->assertNotNull(UpworkDriver::problem());
        $this->expectException(RuntimeException::class);
        UpworkDriver::current();
    }

    public function test_tests_never_use_the_real_api_by_default(): void
    {
        Http::preventStrayRequests();

        $this->assertSame('fake', config('upwork.driver'));
    }

    // --- Queue via the scheduler -----------------------------------------------

    public function test_the_scheduler_drains_the_database_queue(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('queue:work --queue=default,outreach,ai,reports,connectors,upwork --stop-when-empty --max-time=50 --tries=1')
            ->assertSuccessful();
    }
}
