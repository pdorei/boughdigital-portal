<?php

namespace Tests\Feature\Portal2027;

use App\Enums\LeadStatus;
use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Models\LeadImportProfile;
use App\Services\Sales\CommercialEmail;
use App\Services\Sales\EmailText;
use App\Services\Sales\LeadImportService;
use App\Services\Sales\LeadService;
use App\Services\Sales\OutreachService;
use App\Services\Sales\PastClientService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Texts with variables, blocked addresses, warm-up, results, priority, saved columns and clients we may name. */
class OutreachFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        Http::preventStrayRequests();
    }

    private function file(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('list.csv', $csv);
    }

    private function sent(Lead $lead, ?CarbonImmutable $at = null): void
    {
        $at ??= CarbonImmutable::now();
        $lead->sends()->create(['workspace_id' => $lead->workspace_id, 'step' => (int) $lead->sends()->max('step') + 1, 'subject' => 'Hi', 'body' => 'Hi', 'status' => 'sent', 'sent_at' => $at, 'send_date' => $at->toDateString()]);
    }

    public function test_variables_use_their_value_or_fallback_and_an_open_one_is_never_sent(): void
    {
        $lead = $this->lead(['contact_name' => 'Sam de Vries', 'industry' => 'Plumbing', 'extra' => ['Ticket Price' => '$5,000+']]);
        $text = EmailText::fill($lead, 'For {{company}}', "Hi {{first_name}} {{last_name}},\n\nFrom {{city|your city}}, {{ticket price}}.\n\nSee {{link}}\n\nWe worked for {{matched_client}}.\n\n{{country}}", null);
        $this->assertSame('For Harbour Plumbing', $text['subject']);
        $this->assertSame("Hi Sam Vries,\n\nFrom your city, \$5,000+.\n\n{{country}}", $text['body']);
        $this->assertSame(['country'], EmailText::open($text['body']));
        $this->assertSame('Hi there', EmailText::fill($this->lead(['company' => 'B', 'website' => 'https://b.example']), 'x', 'Hi {{name}}', null)['body']);

        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hello', 'body' => 'From {{country}}'])->assertUnprocessable()->assertJsonPath('message', 'This email still has a part that is not filled in: country.');
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hello {{city}}', 'body' => 'Hi'])->assertUnprocessable();
        $this->assertSame(0, $lead->sends()->count());
    }

    public function test_texts_are_kept_previewed_and_used_for_a_lead(): void
    {
        $lead = $this->lead(['contact_name' => 'Sam']);
        $text = ['name' => 'Agencies', 'subject' => 'Hello {{company}}', 'body' => 'Hi {{first_name}}, how is {{city}}?'];
        $id = $this->as('sales')->postJson($this->url('sales/templates'), $text)->assertOk()->json('data.templates.0.id');
        $this->postJson($this->url('sales/templates'), $text)->assertJsonValidationErrors('name');
        $this->patchJson($this->url("sales/templates/$id"), [...$text, 'name' => 'Agencies first'])->assertOk()->assertJsonPath('data.templates.0.name', 'Agencies first');
        $this->postJson($this->url('sales/templates/preview'), $text)->assertOk()->assertJsonPath('data.body', 'Hi Alex, how is Melbourne?')->assertJsonPath('data.open', []);
        $this->postJson($this->url('sales/templates/preview'), [...$text, 'lead_id' => $lead->id])->assertOk()->assertJsonPath('data.open', ['city']);
        $this->postJson($this->url("sales/leads/$lead->id/draft"), ['template_id' => $id])->assertOk()->assertJsonPath('data.subject', 'Hello Harbour Plumbing');
        $this->assertSame(0, $lead->messages()->count());

        foreach (['writer', 'va', 'client', 'team_leader'] as $role) {
            $this->as($role)->getJson($this->url('sales/templates'))->assertForbidden();
            $this->postJson($this->url('sales/templates'), $text)->assertForbidden();
            $this->postJson($this->url('sales/templates/test'), $text)->assertForbidden();
            $this->deleteJson($this->url("sales/templates/$id"))->assertForbidden();
        }
        // Another workspace has its own.
        $this->as('owner')->deleteJson("/elsewhere/api/sales/templates/$id")->assertNotFound();
        $this->as('sales')->deleteJson($this->url("sales/templates/$id"))->assertOk()->assertJsonPath('data.templates', []);
    }

    public function test_a_test_email_only_goes_to_yourself_and_is_simulated(): void
    {
        Mail::fake();
        $data = ['subject' => 'Hi {{company}}', 'body' => 'Text', 'to' => 'someone@else.example', 'email' => 'someone@else.example'];
        $this->as('sales')->postJson($this->url('sales/templates/test'), $data)->assertOk()->assertJsonPath('data.delivery', 'simulated')->assertJsonPath('data.to', $this->people['sales']->email);
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('outreach_sends')->count());
    }

    public function test_the_check_names_problems_with_and_without_claude(): void
    {
        $lead = $this->lead();
        CommercialEmail::suppress($this->space->id, '@harbour.example', 'blocked', 'Asked by phone');
        $url = $this->url("sales/leads/$lead->id/check");
        $answer = $this->as('sales')->postJson($url, ['subject' => 'FREE CONTENT', 'body' => 'Hi {{city}} https://a.example https://b.example'])->assertOk()->json('data');
        $this->assertSame('rules', $answer['source']);
        $this->assertCount(2, $answer['blocking']);
        $this->assertCount(3, $answer['advice']);

        $this->connectClaude();
        $this->fakeClaude('{"problems":["The figure 40% is not in the facts."]}');
        $answer = $this->postJson($url, ['subject' => 'Hello', 'body' => 'You lose 40% of visitors.'])->assertOk()->json('data');
        $this->assertSame(['claude', ['The figure 40% is not in the facts.']], [$answer['source'], $answer['advice']]);
        $this->assertSame(0, $lead->sends()->count() + $lead->messages()->count());
        foreach (['writer', 'client', 'team_leader'] as $role) {
            $this->as($role)->postJson($url, ['body' => 'x'])->assertForbidden();
        }
    }

    public function test_addresses_and_domains_are_blocked_with_a_reason(): void
    {
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url('sales/blocked'), ['address' => 'Harbour.example', 'note' => 'Competitor'])->assertCreated();
        $this->postJson($this->url('sales/blocked'), ['address' => '@harbour.example', 'note' => 'x'])->assertJsonValidationErrors('address');
        $this->postJson($this->url('sales/blocked'), ['address' => 'not a domain', 'note' => 'x'])->assertJsonValidationErrors('address');
        $this->postJson($this->url('sales/blocked'), ['address' => 'a@b.example'])->assertJsonValidationErrors('note');
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Hi', 'body' => 'Hi'])->assertUnprocessable();

        CommercialEmail::suppress($this->space->id, 'gone@x.example', CommercialEmail::UNSUBSCRIBED);
        $rows = collect($this->as('admin')->getJson($this->url('sales/blocked'))->assertOk()->json('data'))->keyBy('address');
        $this->assertSame(['blocked', 'Competitor', true], [$rows['@harbour.example']['reason'], $rows['@harbour.example']['note'], $rows['@harbour.example']['removable']]);
        $this->assertFalse($rows['gone@x.example']['removable']);
        $this->deleteJson($this->url('sales/blocked/'.$rows['gone@x.example']['id']))->assertUnprocessable();
        // Sales can block, only an Admin can undo it.
        $this->as('sales')->deleteJson($this->url('sales/blocked/'.$rows['@harbour.example']['id']))->assertForbidden();
        $this->as('admin')->deleteJson($this->url('sales/blocked/'.$rows['@harbour.example']['id']))->assertOk();
        $this->assertNull(CommercialEmail::suppression($this->space->id, 'hello@harbour.example'));
        foreach (['writer', 'client', 'team_leader'] as $role) {
            $this->as($role)->getJson($this->url('sales/blocked'))->assertForbidden();
        }
    }

    public function test_email_that_comes_back_marks_the_lead(): void
    {
        $lead = $this->lead();
        $this->sent($lead, CarbonImmutable::now()->subDays(3));
        CommercialEmail::bounced($this->space->id, 'Hello@harbour.example', false);
        CommercialEmail::bounced($this->space->id, 'hello@harbour.example', false);
        $this->assertSame('soft', $lead->refresh()->email_problem, 'two notices about one email count once');
        $this->assertSame(0, EmailSuppression::query()->count());

        $this->travel(1)->days();
        $this->sent($lead);
        CommercialEmail::bounced($this->space->id, 'hello@harbour.example', false);
        $this->assertSame('hard', $lead->refresh()->email_problem);
        $this->assertSame('bounced', CommercialEmail::suppression($this->space->id, 'hello@harbour.example'));
        $this->as('sales')->getJson($this->url('sales/leads?contact=problem'))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.email_problem', 'hard');

        $this->patchJson($this->url("sales/leads/$lead->id"), ['email' => 'new@harbour.example', 'email_source' => 'website'])->assertOk()->assertJsonPath('data.email_problem', null);
        $this->assertNull(CommercialEmail::suppression($this->space->id, 'new@harbour.example'));
    }

    public function test_the_limit_grows_during_warm_up(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', 'Australia/Sydney'));
        $settings = ['daily_limit' => 45, 'weekends' => true, 'warmup' => ['enabled' => true, 'start' => 5, 'days' => 20]];
        $this->as('sales')->patchJson($this->url('sales/schedule'), $settings)->assertOk()->assertJsonPath('data.limit_today', 5);
        $outreach = app(OutreachService::class);
        $day = CarbonImmutable::now('Australia/Sydney');
        $this->assertSame([5, 25, 45, 45], array_map(fn ($days) => $outreach->limit($this->space->refresh(), $day->addDays($days)), [0, 10, 20, 60]));

        foreach (range(1, 7) as $number) {
            $outreach->enqueue($this->lead(['company' => "Lead $number", 'website' => "https://l$number.example", 'email' => "a@l$number.example"]), $this->people['sales'], 'Hi', 'Hi');
        }
        $this->assertSame(5, DB::table('outreach_sends')->where('status', 'scheduled')->count());
        // Other numbers keep the day it started; switching off brings back the normal limit.
        $this->travel(10)->days();
        $this->patchJson($this->url('sales/schedule'), [...$settings, 'daily_limit' => 40])->assertJsonPath('data.limit_today', 22);
        $this->patchJson($this->url('sales/schedule'), ['daily_limit' => 40, 'weekends' => true, 'warmup' => ['enabled' => false, 'start' => 5, 'days' => 20]])->assertJsonPath('data.limit_today', 40);
        $this->patchJson($this->url('sales/schedule'), [...$settings, 'warmup' => ['enabled' => true, 'start' => 0, 'days' => 500]])->assertUnprocessable();
    }

    public function test_results_and_files(): void
    {
        $type = app(LeadService::class)->types($this->space)->first();
        foreach (['queued', 'sent', 'opened', 'replied', 'meeting', 'won', 'lost'] as $status) {
            $this->lead(['company' => $status === 'won' ? '=cmd()' : $status, 'website' => "https://$status.example", 'status' => $status, 'sales_type_id' => $type->id, 'priority_score' => 40, 'last_contact_at' => $status === 'queued' ? null : now()]);
        }
        $this->lead(['company' => 'old', 'website' => 'https://old.example', 'status' => 'won', 'last_contact_at' => now()->subDays(60)]);
        $rows = $this->as('sales')->getJson($this->url('sales/results?days=30'))->assertOk()->json('data');
        $total = end($rows);
        $this->assertSame([6, 1, 3, 1, 1], [$total['contacted'], $total['opened'], $total['replied'], $total['meeting'], $total['won']]);
        $this->assertEquals(50, $total['rates']['replied']);
        $this->assertSame(7, last($this->getJson($this->url('sales/results?days=90'))->json('data'))['contacted']);

        $csv = $this->get($this->url('sales/results?days=30&format=csv'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('All types', $csv);
        $csv = $this->get($this->url('sales/leads/export?format=csv&status=won'))->assertOk()->getContent();
        $this->assertStringContainsString("'=cmd()", $csv);
        $this->assertStringNotContainsString('meeting.example', $csv);
        foreach (['writer', 'client', 'team_leader'] as $role) {
            $this->as($role)->getJson($this->url('sales/leads/export?format=csv'))->assertForbidden();
            $this->getJson($this->url('sales/results?format=csv'))->assertForbidden();
        }
    }

    public function test_the_agency_file_gives_a_category_and_a_priority_and_the_columns_are_remembered(): void
    {
        $this->assertSame('Content Marketing', LeadImportService::category('20% SEO, 60% Content Marketing, 20% Web Design'));
        $this->assertSame('Law firm', LeadImportService::category('Law firm'));
        $csv = "priority_score,Company Name,Location,Services Provided,Website\n80,Alpha,\"Melbourne, Australia\",\"20% SEO, 60% Content Marketing\",alpha.example\n30,Beta,\"Perth, Australia\",\"100% Web Design\",beta.example\n10,Gamma,Sydney,,gamma.example\n";
        $type = $this->as('sales')->getJson($this->url('sales/options'))->json('data.types.0.value');
        $preview = $this->post($this->url('sales/import'), ['file' => $this->file($csv), 'preview' => 1])->assertOk()->json('data');
        $this->assertSame([0, 3], [$preview['mapping']['priority_score'], $preview['mapping']['industry']]);
        $this->post($this->url('sales/import'), ['file' => $this->file($csv), 'preview' => 0, 'sales_type_id' => $type, 'email_source' => 'list', 'mapping' => $preview['mapping'], 'remember' => 'Clutch list'])->assertOk()->assertJsonPath('data.created', 3);
        $alpha = Lead::query()->where('company', 'Alpha')->firstOrFail();
        $this->assertSame(['Content Marketing', 80, 'Melbourne', '20% SEO, 60% Content Marketing'], [$alpha->industry, $alpha->priority_score, $alpha->city, $alpha->extra['Services Provided']]);

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], array_column($this->getJson($this->url('sales/leads?sort=priority'))->json('data'), 'company'));
        foreach ([1 => 'Alpha', 2 => 'Beta', 3 => 'Gamma'] as $tier => $company) {
            $this->getJson($this->url("sales/leads?tier=$tier"))->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.company', $company)->assertJsonPath('data.0.tier', $tier);
        }
        $this->getJson($this->url('sales/leads?category=Web Design'))->assertJsonPath('meta.total', 1);

        // The same headings in another order, with a choice nobody could guess.
        $profile = LeadImportProfile::query()->firstOrFail();
        $profile->update(['columns' => ['company' => 'Website', 'website' => 'Website']]);
        $preview = $this->post($this->url('sales/import'), ['file' => $this->file("Website,Company Name\ndelta.example,Delta\n"), 'preview' => 1])->assertOk()->json('data');
        $this->assertSame([$profile->id, 0], [$preview['profile_id'], $preview['mapping']['company']]);
        $this->as('team_leader')->deleteJson($this->url("sales/import-profiles/$profile->id"))->assertForbidden();
        $this->as('owner')->deleteJson("/elsewhere/api/sales/import-profiles/$profile->id")->assertNotFound();
        $this->as('sales')->deleteJson($this->url("sales/import-profiles/$profile->id"))->assertOk();
    }

    public function test_a_client_is_only_named_after_an_admin_allows_it(): void
    {
        $this->account->update(['industry' => 'Legal services']);
        $lead = $this->lead(['industry' => 'Legal']);
        $text = ['subject' => 'Hi', 'body' => "Hi\n\nWe work for {{matched_client}}.", 'lead_id' => $lead->id];
        $this->as('sales')->getJson($this->url("sales/leads/$lead->id"))->assertJsonPath('data.may_name', []);
        $this->postJson($this->url('sales/templates/preview'), $text)->assertJsonPath('data.body', 'Hi');
        foreach (['sales', 'team_leader', 'writer', 'client'] as $role) {
            $this->as($role)->patchJson($this->url("sales/named-clients/{$this->account->id}"), ['may_be_named' => true])->assertForbidden();
            $this->getJson($this->url('sales/named-clients'))->assertForbidden();
        }
        $this->as('admin')->patchJson($this->url("sales/named-clients/{$this->foreign->id}"), ['may_be_named' => true])->assertNotFound();
        $this->patchJson($this->url("sales/named-clients/{$this->account->id}"), ['may_be_named' => true])->assertOk();

        $this->as('sales')->getJson($this->url("sales/leads/$lead->id"))->assertJsonPath('data.may_name', [$this->account->name]);
        $this->postJson($this->url('sales/templates/preview'), $text)->assertJsonPath('data.body', "Hi\n\nWe work for {$this->account->name}.");
        // Another industry gets no name.
        $this->assertSame([], app(PastClientService::class)->matches($this->lead(['company' => 'C', 'website' => 'https://c.example', 'industry' => 'Food services'])));
        $this->assertSame(LeadStatus::Queued, $lead->refresh()->status);
    }
}
