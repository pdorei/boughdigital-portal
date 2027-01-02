<?php

namespace Tests\Feature\Portal2027;

use App\Enums\MessageChannel;
use App\Jobs\Sales\SendDueOutreach;
use App\Models\ActivityLog;
use App\Models\ClientDocument;
use App\Models\InboxMessage;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\OutboxMessage;
use App\Models\OutreachSend;
use App\Services\Messaging\InboxService;
use App\Services\Sales\CommercialEmail;
use App\Services\Sales\OutreachService;
use App\Services\Sales\ProposalService;
use App\Services\Web\PublicPage;
use App\Services\Web\WebsiteReader;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as Visit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Leads, proposal pages, follow-ups and the way from a list to planned emails. */
class SalesCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    private const WRITTEN = ['headline' => 'Hello', 'findings' => ['No prices'], 'gaps' => [], 'quick_wins' => [], 'plan' => ['Write']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 09:00', 'Australia/Sydney'));
        $this->app->instance(PublicPage::class, new PublicPage(fn () => ['93.184.216.34']));
        Http::preventStrayRequests();
    }

    /** @param array<string, string> $pages */
    private function outside(array $pages, array $answers = []): void
    {
        if ($answers) {
            $this->connectClaude();
        }
        Http::fake(function (Request $request) use ($pages, $answers) {
            if (str_contains($request->url(), 'anthropic')) {
                foreach ($answers as $part => $answer) {
                    if (str_contains($request->body(), $part)) {
                        return $this->claudeResponse(json_encode($answer));
                    }
                }

                return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']], 400);
            }

            return isset($pages[$request->url()]) ? Http::response($pages[$request->url()]) : Http::response('', 404);
        });
    }

    private function schedule(array $data = []): array
    {
        return ['daily_limit' => 40, 'weekends' => true, ...$data];
    }

    private function automatic(bool $on = true): void
    {
        $this->as('sales')->patchJson($this->url('sales/schedule'), $this->schedule(['automatic' => $on]))->assertOk()->assertJsonPath('data.settings.automatic', $on);
        $this->space->refresh();
    }

    private function page(Lead $lead, array $attributes = []): LeadProposal
    {
        return $lead->proposal()->create(['workspace_id' => $this->space->id, 'slug' => 'page-'.$lead->id, 'stage' => 'ready', 'content' => self::WRITTEN, 'is_public' => true, ...$attributes]);
    }

    /** Runs the minute job until nothing is due any more. */
    private function work(int $minutes = 60): void
    {
        for ($i = 0; $i < $minutes; $i += 15) {
            SendDueOutreach::dispatchSync($this->space->id);
            $this->travel(15)->minutes();
        }
    }

    public function test_the_table_and_the_board_show_what_the_sales_team_needs(): void
    {
        $lead = $this->lead(['status' => 'opened', 'country' => 'Australia', 'industry' => 'Trades', 'organic_keywords' => 5, 'monthly_value' => 900]);
        $this->page($lead, ['views' => 3]);
        $lead->messages()->create(['workspace_id' => $this->space->id, 'direction' => 'out', 'channel' => 'email', 'body' => 'x', 'delivery' => 'simulated']);
        $this->lead(['company' => 'Form Only', 'website' => 'https://form.example', 'email' => null]);
        $this->lead(['company' => 'Lost Co', 'website' => 'https://lost.example', 'status' => 'lost']);
        $form = Lead::query()->where('company', 'Form Only')->sole();
        $this->as('sales')->patchJson($this->url("sales/leads/$form->id"), ['contact_form_url' => 'form.example/contact'])->assertOk()->assertJsonPath('data.contact_form_url', 'https://form.example/contact');
        $this->patchJson($this->url("sales/leads/$form->id"), ['contact_form_url' => 'javascript:alert(1)'])->assertOk()->assertJsonPath('data.contact_form_url', null);
        $this->patchJson($this->url("sales/leads/$form->id"), ['contact_form_url' => 'form.example/contact']);

        $row = collect($this->getJson($this->url('sales/leads'))->assertOk()->json('data'))->firstWhere('id', $lead->id);
        $this->assertSame([1, 3, 5, 'hello@harbour.example', route('proposal.show', "page-$lead->id")], array_map(fn ($key) => $row[$key], ['messages_count', 'views', 'organic_keywords', 'email', 'proposal_url']));
        foreach (['email' => ['Harbour Plumbing', 'Lost Co'], 'form' => ['Form Only'], 'none' => []] as $contact => $names) {
            $this->assertEqualsCanonicalizing($names, array_column($this->getJson($this->url("sales/leads?contact=$contact"))->json('data'), 'company'));
        }
        $board = $this->getJson($this->url('sales/board'))->assertOk()->json('data');
        $this->assertSame(['proposal_ready', 'sent', 'replied', 'meeting', 'won'], array_column($board, 'status'));
        $this->assertSame([1, 'opened', 'Australia'], [$board[1]['total'], $board[1]['leads'][0]['status'], $board[1]['leads'][0]['country']]);
    }

    public function test_the_queue_lists_every_waiting_lead_with_its_step(): void
    {
        $plain = $this->lead(['company' => 'No Page', 'website' => 'https://a.example']);
        $ready = $this->lead(['company' => 'Planned', 'website' => 'https://b.example', 'status' => 'proposal_ready']);
        $this->page($ready);
        $this->lead(['company' => 'Done', 'website' => 'https://c.example', 'status' => 'sent']);
        $this->as('sales')->postJson($this->url("sales/leads/$ready->id/sends"), ['subject' => 'Hi', 'body' => 'x'])->assertOk();
        $rows = $this->getJson($this->url('sales/pipeline'))->assertOk()->json('data');
        $this->assertSame([['Planned', 'scheduled', 100, 'https://b.example'], ['No Page', 'none', 0, 'https://a.example']], array_map(fn ($row) => [$row['company'], $row['stage'], $row['progress'], $row['website']], $rows));
        $this->as('writer')->getJson($this->url('sales/pipeline'))->assertForbidden();
        $this->assertNull($plain->proposal);
    }

    public function test_a_website_is_read_beyond_the_home_page_and_only_its_contact_page_is_kept(): void
    {
        $this->outside([
            'https://a.example' => '<body><a href="/services">S</a><a href="/about-us?x=1">A</a><a href="https://elsewhere.example/services">E</a><a href="/contact">Contact</a><img src="logo@2x.png"> icon@2x.png <form><input name="q"></form></body>',
            'https://a.example/services' => '<title>Services</title><body>We fix roofs</body>', 'https://a.example/about-us' => '<body>Since 1990</body>',
            'https://a.example/contact' => '<body>Write to Office@A.example or call</body>',
            'https://b.example' => '<body><a href="/contact">Contact</a></body>', 'https://b.example/contact' => '<form><textarea></textarea></form>',
        ]);
        $reader = app(WebsiteReader::class);
        $site = $reader->read('https://a.example');
        $this->assertSame(['https://a.example/services', 'https://a.example/about-us'], array_column($reader->more($site), 'url'));
        $this->assertSame([null, null], [$site['email'], $site['form_url']], 'an image name and a search box are not a contact');
        $this->assertSame(['email' => null, 'form_url' => 'https://a.example/contact'], $reader->contact($site), 'addresses are not collected');
        $this->assertSame(['email' => null, 'form_url' => 'https://b.example/contact'], $reader->contact($reader->read('https://b.example')));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'elsewhere'));
    }

    public function test_the_proposal_page_shows_the_figures_and_the_booking_link_of_the_workspace(): void
    {
        $this->as('sales')->patchJson($this->url('sales/schedule'), $this->schedule(['booking_url' => 'https://cal.example/bough']))->assertOk();
        $this->patchJson($this->url('sales/schedule'), $this->schedule(['booking_url' => 'javascript:alert(1)']))->assertUnprocessable();
        $this->page($lead = $this->lead(), ['semrush_snapshot' => ['traffic' => 2100, 'keywords' => 40, 'gap' => 260, 'value' => 5400, 'value_keywords' => 100, 'source' => 'semrush', 'checked_at' => '2026-03-09', 'competitors' => ['rival.example']]]);
        auth()->logout();
        $page = $this->get("/p/page-$lead->id")->assertOk();
        foreach (['2,100', '260', 'US$5,400', '9 March 2026', 'not a forecast', 'rival.example', 'https://cal.example/bough'] as $text) {
            $page->assertSee($text);
        }
        // Without figures nothing is shown in their place.
        $this->page($other = $this->lead(['company' => 'B', 'website' => 'https://b.example']));
        $this->get("/p/page-$other->id")->assertOk()->assertDontSee('Organic visits')->assertDontSee('US$');
    }

    public function test_a_page_is_built_again_only_on_purpose_and_an_edit_meanwhile_wins(): void
    {
        $this->outside(['https://harbour.example' => '<body>Roofs</body>'], ['Prospect:' => [...self::WRITTEN, 'headline' => 'New text'], 'Title:' => ['strengths' => [], 'improvements' => []]]);
        $lead = $this->lead();
        $proposal = $this->page($lead);
        $url = $this->url("sales/leads/$lead->id/proposal");
        $this->as('sales')->postJson($url)->assertOk();
        $this->assertSame('Hello', $proposal->refresh()->content['headline']);
        $this->postJson($url, ['rebuild' => true])->assertUnprocessable()->assertJsonValidationErrors('proposal');
        $proposal->update(['is_public' => false]);
        $this->postJson($url, ['rebuild' => true])->assertOk()->assertJsonPath('data.proposal.stage', 'ready');
        $this->assertSame('New text', $proposal->refresh()->content['headline']);
        // A rebuild that cannot be done keeps the earlier text.
        Cache::flush();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 500)]);
        $this->postJson($url, ['rebuild' => true])->assertOk()->assertJsonPath('data.proposal.stage', 'ready');
        $this->assertSame('New text', $proposal->refresh()->content['headline']);
        $this->assertNotNull($proposal->stage_note);
    }

    public function test_an_import_joins_the_queue_and_sends_nothing_while_the_switch_is_off(): void
    {
        $this->outside(['https://new.example' => '<body>Roofs</body>'], ['Prospect:' => self::WRITTEN, 'Title:' => ['strengths' => [], 'improvements' => []]]);
        $file = fn () => UploadedFile::fake()->createWithContent('l.csv', "Company,Website,Email,Contact form,Est value\nNew Co,new.example,info@new.example,new.example/contact,\"\$1,500\"\n");
        $type = $this->as('sales')->getJson($this->url('sales/options'))->json('data.types.0.value');
        $this->post($this->url('sales/import'), ['file' => $file(), 'sales_type_id' => $type, 'email_source' => 'list', 'proposals' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.prepared', 1);
        $lead = Lead::query()->sole();
        $this->assertSame(['https://new.example/contact', '1500.00', 'proposal_ready'], [$lead->contact_form_url, $lead->monthly_value, $lead->status->value]);
        $this->assertFalse($lead->proposal->is_public);
        $this->work();
        $this->assertSame(0, OutreachSend::query()->count());
        $this->post($this->url('sales/import'), ['file' => UploadedFile::fake()->create('old.xls', 5), 'preview' => '1'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonFragment(['Choose a .csv or .xlsx file. Open an old .xls file in Excel and save it as .xlsx first.']);
    }

    public function test_with_the_switch_on_a_list_runs_to_planned_emails_and_a_form_waits_for_a_person(): void
    {
        $this->automatic();
        $this->outside(['https://mail.example' => '<body>Roofs hi@mail.example</body>', 'https://form.example' => '<body>Doors <form><textarea></textarea></form></body>'], [
            'Prospect:' => self::WRITTEN, 'Title:' => ['strengths' => [], 'improvements' => []],
            'Write the first email' => ['subject' => 'Your <b>roofs</b>', 'body' => 'We read your site. See https://evil.example/x for more.'],
        ]);
        $type = $this->as('sales')->getJson($this->url('sales/options'))->json('data.types.0.value');
        $csv = UploadedFile::fake()->createWithContent('l.csv', "Company,Website,Email\nMail Co,mail.example,hi@mail.example\nForm Co,form.example,\n");
        $this->post($this->url('sales/import'), ['file' => $csv, 'sales_type_id' => $type, 'email_source' => 'list', 'proposals' => '1'], ['Accept' => 'application/json'])->assertOk();

        $mail = Lead::query()->where('company', 'Mail Co')->sole();
        $send = OutreachSend::query()->sole();
        $this->assertSame([$mail->id, true, 'Your roofs', true], [$send->lead_id, $send->automatic, $send->subject, $mail->proposal->is_public]);
        $this->assertStringContainsString(route('proposal.show', $mail->proposal->slug), $send->body);
        $this->assertStringNotContainsString('evil.example', $send->body);
        $form = Lead::query()->where('company', 'Form Co')->sole();
        $this->assertSame([true, 'https://form.example'], [$form->proposal->is_public, $form->contact_form_url]);
        $this->assertStringContainsString('contact form', $form->proposal->stage_note);

        // The person sends the text through the form and records it.
        $this->postJson($this->url("sales/leads/$form->id/reply"), ['body' => 'Sent by form', 'sent_elsewhere' => true])->assertSuccessful()->assertJsonPath('data.status', 'sent');
        $this->work(120);
        $this->assertSame(['simulated', 'simulated'], [$send->refresh()->status, $send->delivery]);
        $this->assertSame('proposal_ready', $mail->refresh()->status->value, 'test mode reached nobody');
    }

    public function test_follow_ups_go_out_on_their_day_and_stop_for_every_reason(): void
    {
        $old = $this->lead(['company' => 'Old', 'website' => 'https://old.example', 'email' => 'a@old.example', 'status' => 'sent']);
        $old->sends()->create(['workspace_id' => $this->space->id, 'step' => 1, 'subject' => 'x', 'body' => 'x', 'status' => 'sent', 'sent_at' => now()->subDays(30)]);
        $this->travel(5)->minutes();
        $this->automatic();
        $leads = [];
        foreach (['goes', 'replied', 'unsubscribed', 'bounced', 'lost', 'meeting', 'paused'] as $name) {
            $leads[$name] = $lead = $this->lead(['company' => $name, 'website' => "https://$name.example", 'email' => "a@$name.example", 'contact_name' => 'Jo Smith', 'status' => 'sent']);
            $this->page($lead);
            $lead->sends()->create(['workspace_id' => $this->space->id, 'step' => 1, 'subject' => 'x', 'body' => 'x', 'status' => 'sent', 'sent_at' => now()]);
        }
        $outreach = app(OutreachService::class);
        $this->travel(2)->days();
        $this->assertSame(0, $outreach->queueFollowUps($this->space), 'not before the third day');
        app(InboxService::class)->receive($this->space, ['channel' => MessageChannel::Email->value, 'from_name' => 'Jo', 'from_address' => 'a@replied.example', 'body' => 'Tell me more']);
        CommercialEmail::suppress($this->space->id, 'a@unsubscribed.example', CommercialEmail::UNSUBSCRIBED);
        CommercialEmail::suppress($this->space->id, 'a@bounced.example', CommercialEmail::BOUNCED);
        $this->as('sales');
        foreach (['lost', 'meeting'] as $status) {
            $this->patchJson($this->url("sales/leads/{$leads[$status]->id}"), ['status' => $status])->assertOk();
        }
        $this->patchJson($this->url("sales/leads/{$leads['paused']->id}"), ['follow_ups' => false])->assertOk();
        $this->travel(1)->days();
        $this->assertSame([1, 0], [$outreach->queueFollowUps($this->space), $outreach->queueFollowUps($this->space)]);
        $second = $leads['goes']->sends()->where('step', 2)->sole();
        $this->assertTrue($second->automatic);
        $this->assertStringContainsString('Hi Jo,', $second->body);
        $this->assertStringContainsString("/p/page-{$leads['goes']->id}", $second->body);
        $this->work(120);
        $this->assertSame('simulated', $second->refresh()->status);

        // The later steps, and then no more.
        foreach ([4, 7] as $days) {
            $this->assertSame(0, $outreach->queueFollowUps($this->space->refresh()));
            $this->travel($days)->days();
            $this->work(120);
        }
        $this->travel(60)->days();
        $this->assertSame(0, $outreach->queueFollowUps($this->space));
        $this->assertSame(['sent', 'simulated', 'simulated', 'simulated'], $leads['goes']->sends()->orderBy('step')->pluck('status')->all());
        $this->assertSame(1, $old->sends()->count(), 'written to before the switch');
        foreach (['replied', 'unsubscribed', 'bounced', 'lost', 'meeting', 'paused'] as $name) {
            $this->assertSame(1, $leads[$name]->sends()->count(), $name);
        }
        $this->assertNotNull($leads['meeting']->refresh()->meeting_at);
    }

    public function test_a_planned_step_is_cancelled_by_a_reply_a_person_or_the_switch(): void
    {
        $this->automatic();
        $make = function (string $name) {
            $lead = $this->lead(['company' => $name, 'website' => "https://$name.example", 'email' => "a@$name.example", 'status' => 'sent']);
            $lead->sends()->create(['workspace_id' => $this->space->id, 'step' => 1, 'subject' => 'x', 'body' => 'x', 'status' => 'sent', 'sent_at' => now()]);

            return $lead->sends()->create(['workspace_id' => $this->space->id, 'step' => 2, 'subject' => 'x', 'body' => 'x', 'status' => 'scheduled', 'automatic' => true, 'scheduled_at' => now()->addHour(), 'send_date' => '2026-03-10']);
        };
        [$replied, $cancelled, $written, $switched] = array_map($make, ['a', 'b', 'c', 'd']);
        app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'A', 'from_address' => 'a@a.example', 'body' => 'Yes']);
        $this->as('writer')->deleteJson($this->url("sales/sends/$cancelled->id"))->assertNoAccess();
        $this->as('sales')->deleteJson($this->url("sales/sends/$cancelled->id"))->assertOk();
        $this->assertFalse($cancelled->lead->follow_ups);
        $this->postJson($this->url("sales/leads/$written->lead_id/reply"), ['body' => 'I write myself'])->assertSuccessful();
        $this->automatic(false);
        foreach ([$replied, $cancelled, $written, $switched] as $send) {
            $this->assertSame('cancelled', $send->refresh()->status);
        }
        $this->travel(10)->days();
        $this->assertSame(0, app(OutreachService::class)->queueFollowUps($this->space->refresh()));
    }

    public function test_opening_the_page_leaves_a_draft_or_brings_the_follow_up_forward(): void
    {
        $visit = Visit::create('/p/x', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 Safari']);
        $open = function (string $name) use ($visit) {
            $lead = $this->lead(['company' => $name, 'website' => "https://$name.example", 'email' => "a@$name.example", 'status' => 'sent']);
            $lead->sends()->create(['workspace_id' => $this->space->id, 'step' => 1, 'subject' => 'x', 'body' => 'x', 'status' => 'sent', 'sent_at' => now()]);
            app(ProposalService::class)->recordView($this->page($lead), $visit);

            return $lead->refresh();
        };
        $lead = $open('a');
        $draft = $lead->sends()->where('status', 'draft')->sole();
        $this->assertSame('opened', $lead->status->value);
        $this->work();
        $this->assertSame('draft', $draft->refresh()->status, 'a draft never leaves by itself');
        $this->as('sales')->getJson($this->url("sales/leads/$lead->id"))->assertJsonPath('data.sends.1.body', $draft->body);
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Edited', 'body' => 'Edited'])->assertOk();
        $this->assertSame(['Edited'], $lead->sends()->where('status', '!=', 'sent')->pluck('subject')->all());

        $this->automatic();
        $this->travel(1)->minutes();
        $lead = $open('b');
        $this->travel(25)->hours();
        $this->assertSame(1, app(OutreachService::class)->queueFollowUps($this->space));
        $this->assertSame('queued', $lead->sends()->where('step', 2)->sole()->status);
    }

    public function test_no_email_points_at_a_page_that_is_private(): void
    {
        $lead = $this->lead();
        $proposal = $this->page($lead, ['is_public' => false]);
        $body = 'See '.route('proposal.show', $proposal->slug);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => $body])->assertUnprocessable();
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'x', 'body' => $body])->assertUnprocessable();
        $proposal->update(['is_public' => true]);
        $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'x', 'body' => $body])->assertOk();
        // Made private after planning.
        $proposal->update(['is_public' => false]);
        $this->work();
        $this->assertSame(['cancelled', 0], [OutreachSend::query()->sole()->status, $lead->messages()->count()]);
    }

    public function test_claude_drafts_the_answer_and_the_template_helps_without_claude(): void
    {
        $lead = $this->lead(['contact_name' => 'Jo Smith']);
        $url = $this->url("sales/leads/$lead->id/draft");
        $first = $this->as('sales')->postJson($url)->assertOk()->assertJsonPath('data.source', 'template')->json('data');
        $this->assertSame('first', $first['kind']);
        $this->assertStringNotContainsString('{{', $first['subject'].$first['body']);
        $this->assertStringNotContainsString('/p/', $first['body']);
        $lead->messages()->create(['workspace_id' => $this->space->id, 'direction' => 'in', 'channel' => 'email', 'body' => 'What does it cost?', 'delivery' => 'received']);
        $this->postJson($url)->assertUnprocessable();
        $this->outside([], ['What does it cost?' => ['subject' => 'Re: cost', 'body' => 'Good question.']]);
        $this->postJson($url)->assertOk()->assertJsonPath('data.kind', 'reply')->assertJsonPath('data.body', 'Good question.');
        $this->assertSame([1, 0], [$lead->messages()->count(), $lead->sends()->count()]);
        foreach (['writer', 'va', 'team_leader', 'client'] as $role) {
            $this->as($role)->postJson($url)->assertNoAccess();
        }
    }

    public function test_every_reply_and_its_files_are_in_the_thread_and_go_along_to_the_client(): void
    {
        Storage::fake(config('filesystems.private_disk', 'local'));
        $lead = $this->lead(['city' => 'Perth', 'organic_traffic' => 70, 'monthly_value' => 800, 'notes' => 'Private note']);
        foreach (['one', 'two'] as $id) {
            app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Jo', 'from_address' => 'hello@harbour.example', 'body' => 'Yes', 'external_id' => $id], null, $id === 'two' ? [UploadedFile::fake()->createWithContent('scope.txt', 'Scope')] : []);
        }
        $messages = $this->as('sales')->getJson($this->url("sales/leads/$lead->id"))->assertOk()->json('data.messages');
        $this->assertSame([0, 1], array_map(fn ($message) => count($message['files']), $messages), 'the same words twice are two messages');
        InboxMessage::query()->update(['assigned_to' => $this->people['admin']->id]);
        $this->get($messages[1]['files'][0]['url'])->assertOk();
        $this->as('writer')->get($messages[1]['files'][0]['url'])->assertNoAccess();
        $this->assertSame(['queued', 'replied'], array_map(fn ($key) => ActivityLog::query()->where('action', 'lead.updated')->sole()->details[$key], ['from', 'to']));

        $this->as('sales')->patchJson($this->url("sales/leads/$lead->id"), ['status' => 'won'])->assertOk();
        $this->postJson($this->url("sales/leads/$lead->id/convert"))->assertOk();
        $client = $lead->refresh()->client;
        $this->assertEquals(['lead_id' => $lead->id, 'city' => 'Perth', 'organic_traffic' => 70], $client->metadata);
        $this->assertSame('scope', ClientDocument::query()->where('client_id', $client->id)->sole()->title);
    }

    public function test_the_follow_up_to_a_former_client_is_kept_in_the_lead_database(): void
    {
        $this->outside([]);
        $this->account->update(['status' => 'archived', 'website_url' => 'https://acorn-law.example']);
        $this->as('admin')->postJson($this->url("clients/{$this->account->id}/profile/proposal"))->assertOk();
        $lead = Lead::query()->sole();
        $lead->proposal->update(['content' => self::WRITTEN, 'stage' => 'ready', 'is_public' => true]);
        $email = $this->postJson($this->url("clients/{$this->account->id}/profile/follow-up"))->assertOk()->json('data.id') ?? OutboxMessage::query()->sole()->id;
        $this->assertStringContainsString("/p/{$lead->proposal->slug}", OutboxMessage::query()->sole()->body);
        $this->assertSame([1, 0], [Lead::query()->count(), $lead->messages()->count()]);
        $this->as('team_leader')->postJson($this->url("outbox/$email/approve"))->assertOk();
        $this->postJson($this->url("outbox/$email/send"))->assertOk();
        $this->assertSame(['Archived client', 'queued', 'simulated'], [$lead->refresh()->salesType->name, $lead->status->value, $lead->messages()->sole()->delivery], 'kept, but test mode reached nobody');
    }

    public function test_the_overview_names_who_waits_and_compares_with_last_week(): void
    {
        $lead = $this->lead(['status' => 'replied']);
        $lead->messages()->create(['workspace_id' => $this->space->id, 'direction' => 'in', 'channel' => 'email', 'body' => 'Call me', 'delivery' => 'received']);
        $before = $this->lead(['company' => 'B', 'website' => 'https://b.example', 'status' => 'meeting', 'meeting_at' => now()]);
        $before->messages()->forceCreate(['workspace_id' => $this->space->id, 'lead_id' => $before->id, 'direction' => 'in', 'channel' => 'email', 'body' => 'x', 'delivery' => 'received', 'created_at' => now()->subDays(9)]);
        $this->page($this->lead(['company' => 'C', 'website' => 'https://c.example', 'status' => 'proposal_ready']));
        $planned = $this->lead(['company' => 'D', 'website' => 'https://d.example', 'email' => 'd@d.example']);
        $this->as('sales')->postJson($this->url("sales/leads/$planned->id/sends"), ['subject' => 'x', 'body' => 'x'])->assertOk();
        $data = $this->getJson($this->url('sales/overview'))->assertOk()->json('data');
        $this->assertSame([1, 1, 1], [$data['replies'], $data['replies_before'], $data['meetings_month']]);
        $this->assertNotNull($data['next_send']);
        $this->assertSame([['Harbour Plumbing', 'Call me'], ['C', null]], array_map(fn ($row) => [$row['company'], $row['last']], $data['waiting_leads']));
        $this->assertSame(1, collect($data['month'])->firstWhere('label', 'Proposals written')['count']);
    }

    public function test_the_steps_of_the_workspace_are_checked_and_used(): void
    {
        $step = fn (int $days) => ['days' => $days, 'subject' => "Day $days {{company}}", 'body' => 'Hello {{name}}'];
        $this->as('sales')->patchJson($this->url('sales/schedule'), $this->schedule(['steps' => [$step(0), $step(5), $step(5)]]))->assertUnprocessable();
        $this->patchJson($this->url('sales/schedule'), $this->schedule(['steps' => [$step(2)]]))->assertUnprocessable();
        $this->patchJson($this->url('sales/schedule'), $this->schedule(['steps' => [$step(0), $step(5)]]))->assertOk()->assertJsonCount(2, 'data.settings.steps');
        $this->as('team_leader')->patchJson($this->url('sales/schedule'), $this->schedule(['automatic' => true]))->assertNoAccess();
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/draft"))->assertJsonPath('data.subject', 'Day 0 Harbour Plumbing')->assertJsonPath('data.body', 'Hello there');
        $this->assertFalse((bool) data_get($this->space->refresh()->settings, 'sales.automatic'));
    }
}
