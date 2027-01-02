<?php

namespace Tests\Feature\Portal2027;

use App\Models\Client;
use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\OutreachSend;
use App\Services\Sales\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class SalesTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        // Inside the sending hours, whenever the tests run.
        $this->travelTo(today('Australia/Sydney')->setTime(10, 0));
    }

    public function test_leads_are_created_once_and_converted_once_without_commercial_terms(): void
    {
        $id = $this->as('sales')->postJson($this->url('sales/leads'), ['company' => 'Harbour Plumbing', 'website' => 'www.harbour.example', 'email' => 'hello@harbour.example', 'email_source' => 'referral', 'contact_name' => 'Jo'])->assertCreated()->json('data.id');
        $this->postJson($this->url('sales/leads'), ['company' => 'Harbour', 'website' => 'https://harbour.example/contact'])->assertUnprocessable();
        $this->postJson($this->url("sales/leads/$id/convert"))->assertUnprocessable();
        $this->patchJson($this->url("sales/leads/$id"), ['status' => 'won'])->assertOk();
        $first = $this->postJson($this->url("sales/leads/$id/convert"))->assertOk()->json('data.client');
        $this->assertSame($first, $this->postJson($this->url("sales/leads/$id/convert"))->assertOk()->json('data.client'));
        $this->assertNull($first['slug'], 'Sales cannot open the client');
        $client = Client::query()->findOrFail($first['id']);
        $this->assertSame([$this->space->id, null], [$client->workspace_id, $client->commercial]);
        $this->assertSame('hello@harbour.example', $client->contacts()->sole()->email);
        $this->postJson($this->url("sales/leads/$id/reply"), ['body' => 'Hi'])->assertUnprocessable();
        $this->deleteJson($this->url("sales/leads/$id"))->assertForbidden();
    }

    public function test_leads_of_another_workspace_do_not_exist_here(): void
    {
        $foreign = Lead::query()->create(['workspace_id' => $this->other->id, 'company' => 'Foreign', 'identity' => 'foreign.example', 'status' => 'queued']);
        foreach (['sales', 'admin', 'owner'] as $role) {
            $this->as($role)->getJson($this->url("sales/leads/$foreign->id"))->assertNotFound();
            $this->patchJson($this->url("sales/leads/$foreign->id"), ['company' => 'Mine'])->assertNotFound();
            $this->assertStringNotContainsString('Foreign', $this->getJson($this->url('sales/leads'))->assertOk()->getContent().$this->getJson($this->url('sales/board'))->assertOk()->getContent());
        }
        foreach (['team_leader', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->getJson($this->url('sales/leads'))->assertForbidden();
        }
    }

    public function test_an_import_is_previewed_then_skips_duplicates_and_bad_rows(): void
    {
        $this->lead();
        $csv = "Business Name,Site,E-mail,Traffic,Rating\nHarbour,harbour.example,,10,5\nNew Co,new.example,info@new.example,\"1,200\",4\nNew Co again,www.new.example,,,\n,empty.example,,,\nBad Email,bad.example,not-an-email,,\n";
        $file = fn () => UploadedFile::fake()->createWithContent('leads.csv', $csv);
        $this->as('sales')->post($this->url('sales/import'), ['file' => $file(), 'preview' => '1'], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.new', 1)->assertJsonPath('data.duplicates', 2)->assertJsonPath('data.invalid_total', 2)->assertJsonPath('data.sample.0.organic_traffic', 1200);
        $this->assertSame(1, Lead::query()->count());
        $type = $this->getJson($this->url('sales/options'))->json('data.types.0.value');
        $import = fn () => $this->post($this->url('sales/import'), ['file' => $file(), 'sales_type_id' => $type, 'email_source' => 'list'], ['Accept' => 'application/json'])->assertOk()->json('data.created');
        $this->assertSame([1, 0], [$import(), $import()]);
        $this->assertSame(['Rating' => '4'], Lead::query()->where('company', 'New Co')->sole()->extra);
        $this->post($this->url('sales/import'), ['file' => UploadedFile::fake()->create('x.exe', 5), 'preview' => '1'], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_the_schedule_respects_limit_hours_gaps_weekends_and_never_repeats(): void
    {
        Mail::fake();
        $outreach = app(OutreachService::class);
        $this->as('sales')->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => false, 'warmup' => ['enabled' => true, 'start' => 3, 'days' => 90]])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-03-07 09:00', 'Australia/Sydney'));
        foreach (range(1, 5) as $n) {
            $lead = $this->lead(['company' => "Lead $n", 'website' => "https://lead$n.example", 'email' => "a@lead$n.example"]);
            $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Text'])->assertOk();
        }
        $this->assertSame(0, OutreachSend::query()->where('status', 'scheduled')->count(), 'Saturday is off');
        $this->travelTo(CarbonImmutable::parse('2026-03-09 06:00', 'Australia/Sydney'));
        $this->assertNull($outreach->sendDue($this->space));
        $this->assertSame([3, 0], [$outreach->plan($this->space->refresh()), $outreach->plan($this->space)]);
        $times = OutreachSend::query()->where('status', 'scheduled')->orderBy('scheduled_at')->get()->map(fn ($send) => $send->scheduled_at->copy()->setTimezone('Australia/Sydney'));
        $this->assertGreaterThanOrEqual('07:30', $times->first()->format('H:i'));
        foreach ([1, 2] as $i) {
            $gap = $times[$i - 1]->diffInMinutes($times[$i]);
            $this->assertTrue($gap >= 3 && $gap <= 30, "gap $gap");
        }
        $this->travelTo(CarbonImmutable::parse('2026-03-09 12:00', 'Australia/Sydney'));
        $this->assertSame('simulated', $outreach->sendDue($this->space->refresh())->status);
        $this->assertNull($outreach->sendDue($this->space), 'no burst after a delay');
        $this->assertSame([1, 0], [OutreachSend::query()->where('delivery', 'simulated')->count(), OutreachSend::query()->where('status', 'sent')->count()]);
        Mail::assertNothingOutgoing();
    }

    public function test_unsubscribing_stops_every_email_to_that_address(): void
    {
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Text'])->assertOk();
        $url = app(OutreachService::class)->unsubscribeUrl($lead);
        auth()->logout();
        $this->get($url)->assertOk()->assertHeader('X-Robots-Tag');
        $this->assertSame(0, EmailSuppression::query()->count(), 'opening the page changes nothing');
        $this->post($url)->assertOk()->assertSee('You are unsubscribed');
        $this->assertSame('cancelled', OutreachSend::query()->sole()->status);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Text'])->assertUnprocessable();
        $this->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi'])->assertUnprocessable();
        $this->post('/unsubscribe', ['token' => 'forged'])->assertOk()->assertSee('does not work');
        $this->assertSame(1, EmailSuppression::query()->count());
    }

    public function test_a_lead_that_shares_a_client_address_cannot_bypass_the_outbox(): void
    {
        $lead = $this->lead(['email' => 'KIM@acorn.example']);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi'])->assertUnprocessable();
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Text'])->assertUnprocessable();
    }

    public function test_proposal_pages_are_private_until_shared_and_show_plain_text(): void
    {
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/proposal"))->assertOk()->assertJsonPath('data.proposal.stage', 'blocked');
        $slug = LeadProposal::query()->sole()->slug;
        $this->patchJson($this->url("sales/leads/$lead->id/proposal"), ['public' => true])->assertUnprocessable();
        $this->putJson($this->url("sales/leads/$lead->id/proposal"), ['headline' => 'Grow <script>alert(1)</script>', 'findings' => ['<b>One</b>'], 'booking_url' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->putJson($this->url("sales/leads/$lead->id/proposal"), ['headline' => 'Grow <script>alert(1)</script>', 'findings' => ['<b>One</b>']])->assertOk();
        $this->get("/p/$slug")->assertNotFound();
        $this->patchJson($this->url("sales/leads/$lead->id/proposal"), ['public' => true])->assertOk();
        $lead->update(['status' => 'sent']);
        auth()->logout();
        $browser = ['User-Agent' => 'Mozilla/5.0 (Macintosh) Safari/605'];
        $page = $this->get("/p/$slug", $browser)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertDontSee('<script>', false)->assertDontSee('<b>', false);
        $this->assertStringNotContainsString('hello@harbour.example', $page->getContent());
        $this->get("/p/$slug", ['User-Agent' => 'Slackbot-LinkExpanding 1.0']);
        $this->assertSame([1, 'opened'], [LeadProposal::query()->sole()->views, $lead->refresh()->status->value]);
    }

    public function test_the_lead_finder_has_a_dry_run_only(): void
    {
        $this->as('sales')->postJson($this->url('sales/finder'), ['query' => 'plumbers in Perth', 'count' => 5, 'dry_run' => true])->assertOk()->assertJsonPath('data.saved', 0);
        $this->postJson($this->url('sales/finder'), ['query' => 'plumbers', 'count' => 5, 'dry_run' => false])->assertUnprocessable();
        $this->assertSame(0, Lead::query()->count());
    }

    public function test_the_columns_of_the_agency_list_are_recognised(): void
    {
        $csv = "priority_score,Company Name,Location,Number of Employees,Services Provided,Website,Phone Number,Hourly Rate\n80,Harbour Studio,\"Hawthorn, Australia\",10 - 49,20% Web Design,http://www.harbour-studio.example/,03 5550 1234,$300+ / hr\n75,Hill Co,\"Level 2, Hill Street\",2 - 9,SEO,https://hill.example,,\n";
        $this->as('sales');
        $type = $this->getJson($this->url('sales/options'))->json('data.types.0.value');
        $this->post($this->url('sales/import'), ['file' => UploadedFile::fake()->createWithContent('agencies.csv', $csv), 'sales_type_id' => $type, 'email_source' => 'list'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.created', 2);
        $lead = Lead::query()->where('company', 'Harbour Studio')->sole();
        $this->assertSame(['Hawthorn', 'Australia', '03 5550 1234'], [$lead->city, $lead->country, $lead->phone]);
        // The score and the main service have their own columns; every other column stays with the lead.
        $this->assertSame([80, 'Web Design', 'http://www.harbour-studio.example/'], [$lead->priority_score, $lead->industry, $lead->website]);
        $this->assertEquals(['Number of Employees' => '10 - 49', 'Services Provided' => '20% Web Design', 'Hourly Rate' => '$300+ / hr'], $lead->extra);
        $other = Lead::query()->where('company', 'Hill Co')->sole();
        $this->assertSame(['Level 2, Hill Street', null], [$other->city, $other->country]);
        $this->assertSame([75, 'SEO'], [$other->priority_score, $other->industry]);
    }
}
