<?php

namespace Tests\Feature\Portal2027;

use App\Enums\ArticleStage;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Notifications\SendNotificationCopies;
use App\Models\ClientCommercial;
use App\Models\CostEntry;
use App\Models\Invoice;
use App\Models\LeadProposal;
use App\Models\OutreachSend;
use App\Models\PlatformIntegration;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleApi;
use App\Services\Connectors\ServiceConnections;
use App\Services\Delivery\PiecePerformance;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Messaging\OutboundMail;
use App\Services\Notifications\NotificationCopies;
use App\Services\Notifications\PortalNotifier;
use App\Services\Reporting\PerformanceService;
use App\Services\Sales\CommercialEmail;
use App\Services\Sales\ProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Faults found in the last code review, each kept from coming back. */
class CorrectionsFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 03:00:00');
        $this->setUpPortal();
    }

    private function metric(string $date, string $source, int $value, string $metric = 'enquiries'): void
    {
        $this->account->metrics()->create(['workspace_id' => $this->space->id, 'date' => $date, 'source' => $source, 'metric' => $metric, 'value' => $value]);
    }

    private function google(): PlatformIntegration
    {
        return PlatformIntegration::query()->create(['provider' => Provider::Google, 'status' => 'connected', 'connected_at' => now(), 'credentials' => ['access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addHour()->getTimestamp()], 'settings' => ['workspace_id' => $this->space->id, 'scope' => 'https://www.googleapis.com/auth/webmasters.readonly']]);
    }

    public function test_an_enquiry_known_from_two_sources_counts_once(): void
    {
        ClientCommercial::query()->updateOrCreate(['client_id' => $this->account->id], ['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'enquiry_value' => 50]);
        Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => 'T-1', 'issue_date' => '2026-11-01', 'due_date' => '2026-11-15', 'currency' => 'AUD', 'subtotal' => 100, 'gst_amount' => 0, 'total' => 100, 'status' => 'issued']);
        $this->metric('2026-11-05', 'import', 3);
        $this->metric('2026-11-05', 'google', 2);
        $this->metric('2026-12-05', 'google', 2);
        $result = $this->as('admin')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->json('data.content_return');
        $this->assertEquals([4, 200, 2, 1], [$result['enquiries'], $result['returned'], $result['ratio'], $result['payback_month']]);
    }

    public function test_no_ratio_is_given_against_part_of_the_cost_and_unfinished_pieces_count(): void
    {
        ClientCommercial::query()->updateOrCreate(['client_id' => $this->account->id], ['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'enquiry_value' => 50]);
        $done = $this->piece(['stage' => 'published', 'status' => 'published', 'published_url' => 'https://acorn.example/guide', 'published_at' => '2026-11-01', 'writer_rate' => null, 'writer_rate_type' => null]);
        $open = $this->piece(['title' => 'Still written', 'stage' => ArticleStage::Writing]);
        DB::table('page_metrics')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => '2026-11-05', 'page' => '/guide/', 'conversions' => 4]);
        foreach ([$done, $open] as $piece) {
            CostEntry::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'article_id' => $piece->id, 'month' => '2026-11-01', 'category' => 'other', 'description' => 'Photo', 'amount_aud' => 5, 'created_by' => $this->people['admin']->id]);
        }
        $pieces = $this->as('admin')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->json('data.content_return.pieces');
        $this->assertEquals([200, null, null], [$pieces['rows'][0]['returned'], $pieces['rows'][0]['ratio'], $pieces['rows'][0]['payback_month']]);
        $this->assertEquals([5, 10, null], [$pieces['totals']['unfinished_cost'], $pieces['totals']['cost'], $pieces['totals']['ratio']]);
    }

    public function test_the_newest_position_counts_and_the_last_28_days_are_added_up(): void
    {
        $piece = $this->piece(['stage' => 'published', 'published_url' => 'https://acorn.example/guide', 'published_at' => '2026-10-01', 'primary_keyword' => 'Lawyer']);
        $keyword = $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => 'lawyer', 'is_tracked' => true]);
        foreach (['2026-12-10' => 4, '2026-12-01' => 30] as $date => $position) {
            $keyword->positions()->create(['workspace_id' => $this->space->id, 'date' => $date, 'position' => $position, 'source' => 'import']);
        }
        foreach (['2026-09-30' => 100, '2026-11-02' => 7, '2026-11-03' => 5, '2026-11-30' => 1] as $date => $clicks) {
            DB::table('page_metrics')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => $date, 'page' => '/guide', 'clicks' => $clicks]);
        }
        $found = app(PiecePerformance::class)->forPieces(collect([$piece]))[$piece->id];
        $this->assertSame([4, 1, 13, 6, '2026-11-30', ['2026-11']], [$found['best_position'], $found['top_10'], $found['clicks'], $found['last_28_days']['clicks'], $found['updated_at'], array_column($found['months'], 'month')]);
        $this->assertNull($found['sessions']);
    }

    public function test_someone_who_unsubscribes_stays_unsubscribed_whatever_was_noted_before(): void
    {
        CommercialEmail::suppress($this->space->id, 'jo@harbour.example', CommercialEmail::BOUNCED);
        CommercialEmail::suppress($this->space->id, 'jo@harbour.example', CommercialEmail::UNSUBSCRIBED);
        CommercialEmail::suppress($this->space->id, 'jo@harbour.example', CommercialEmail::BOUNCED);
        $row = DB::table('email_suppressions')->sole();
        $this->assertSame('unsubscribed', $row->reason);
        $this->as('admin')->deleteJson($this->url("sales/blocked/$row->id"))->assertUnprocessable();
        $this->assertSame(1, DB::table('email_suppressions')->count());
    }

    public function test_only_the_same_work_or_a_test_clears_a_problem(): void
    {
        $google = $this->google();
        $connections = app(ServiceConnections::class);
        $connections->note(Provider::Google, 'Search Console refused access.', 'Figures');
        $connections->note(Provider::Google, null, 'ReadMailbox');
        $this->assertSame('Search Console refused access.', $google->refresh()->last_error);
        $connections->note(Provider::Google, null, 'Figures');
        $this->assertNull($google->refresh()->last_error);

        $connections->note(Provider::Google, 'Something', 'Figures');
        app(PlatformIntegrationService::class)->answered(Provider::Google, null, $this->people['owner']);
        $this->assertNull($google->refresh()->last_error);
    }

    public function test_a_test_of_google_asks_once_and_does_not_wait_long(): void
    {
        $this->google();
        $asked = [];
        Http::fake(function ($request, array $options) use (&$asked) {
            $asked[] = $options['timeout'];
            throw new ConnectionException('silence');
        });
        try {
            app(GoogleApi::class)->call($this->space->id, 'webmasters.readonly', 'GET', 'https://www.googleapis.com/webmasters/v3/sites', waits: false);
            $this->fail('Silence is a problem.');
        } catch (ConnectorException) {
            $this->assertSame([10], $asked);
        }
    }

    public function test_waiting_emails_stop_naming_a_client_who_may_no_longer_be_named(): void
    {
        $this->withoutReview();
        $this->as('admin')->patchJson($this->url("sales/named-clients/{$this->account->id}"), ['may_be_named' => true])->assertOk();
        $send = fn (int $step, string $body, string $status) => OutreachSend::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $this->lead(['website' => "https://l$step.example"])->id, 'step' => $step, 'subject' => 'Hi', 'body' => $body, 'status' => $status]);
        $name = $this->account->name;
        $rows = [$send(1, "We work for $name.", 'scheduled'), $send(2, "We work for {$name}stone.", 'scheduled'), $send(3, "We work for $name", 'sent')];
        $this->patchJson($this->url("sales/named-clients/{$this->account->id}"), ['may_be_named' => false])->assertOk();
        $this->assertSame(['cancelled', 'scheduled', 'sent'], array_map(fn (OutreachSend $row) => $row->refresh()->status, $rows));
    }

    public function test_one_refused_address_does_not_keep_a_copy_from_the_others(): void
    {
        foreach (['admin', 'team_leader'] as $role) {
            $this->people[$role]->forceFill(['notification_copies' => ['email' => true]])->save();
        }
        $sent = [];
        $this->mock(OutboundMail::class)->shouldReceive('send')->twice()->andReturnUsing(function (string $to) use (&$sent) {
            $sent[] = $to;
            throw_if(count($sent) === 1, new TransportException('refused'));

            return 'mail';
        });
        app(NotificationCopies::class)->send($this->space->id, [$this->people['admin']->id, $this->people['team_leader']->id], 'Hello', null);
        $this->assertCount(2, array_unique($sent));
    }

    public function test_live_mail_is_never_written_to_the_log_as_if_it_was_sent(): void
    {
        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'log']);
        $this->expectException(TransportExceptionInterface::class);
        app(OutboundMail::class)->send('jo@harbour.example', 'Hi', 'Hello');
    }

    public function test_quality_notices_about_a_writer_stay_out_of_the_shared_channel(): void
    {
        Queue::fake();
        $this->people['admin']->forceFill(['notification_copies' => ['slack' => true]])->save();
        $notifier = app(PortalNotifier::class);
        $notifier->send($this->space->id, [$this->people['admin']], 'writer.score_drop', 'x', null, 'a');
        $notifier->send($this->space->id, [$this->people['admin']], 'client.message', 'x', null, 'b');
        $this->assertSame([false, true], Queue::pushed(SendNotificationCopies::class)->map->slack->all());
    }

    public function test_an_example_chosen_during_a_rebuild_is_kept(): void
    {
        $lead = $this->lead();
        $old = LeadProposal::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $lead->id, 'slug' => 'harbour-x', 'stage' => 'writing', 'content' => ['headline' => 'Old'], 'created_by' => $this->people['sales']->id]);
        DB::table('lead_proposals')->where('id', $old->id)->update(['content' => json_encode(['headline' => 'Old', 'examples' => [['title' => 'Chosen']]])]);
        (new \ReflectionMethod(ProposalService::class, 'ready'))->invoke(app(ProposalService::class), $old, ['headline' => 'New']);
        $this->assertSame(['New', 'Chosen'], [$old->refresh()->content['headline'], $old->content['examples'][0]['title']]);
    }

    public function test_figures_go_back_as_far_as_they_are_asked_for(): void
    {
        $this->metric('2025-08-01', 'import', 9, 'visits');
        $this->assertSame(9.0, app(PerformanceService::class)->daily($this->account, '2025-07-01')['visits'][0]['value']);
    }
}
