<?php

namespace Tests\Feature\Portal2027;

use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Models\UserNotification;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\OutboundMail;
use App\Services\Sales\LeadService;
use App\Services\Sales\OutreachService;
use App\Services\Sales\ProposalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Test mode looks like sending, but never counts as sending. Real email only goes to a mailer in memory here. */
class SimulatedSendsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        $this->withoutReview($this->other);
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 09:00', 'Australia/Sydney'));
    }

    private function mode(bool $live): void
    {
        config(['portal.outbound_mail' => $live ? 'mail' : 'dry_run', 'mail.default' => 'array', 'portal.sender.address' => '1 Test Street, Sydney']);
        Cache::forget('portal.sender');
    }

    /** @return list<string> the subjects that really left */
    private function left(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage()->getSubject())->all();
    }

    private function prospect(string $name, array $attributes = []): Lead
    {
        return $this->lead(['company' => $name, 'website' => "https://$name.example", 'email' => "hi@$name.example", 'status' => 'proposal_ready', ...$attributes]);
    }

    private function schedule(Lead $lead, string $subject = 'Hello')
    {
        return $this->as('sales')->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => $subject, 'body' => 'Text']);
    }

    /** What the minute job does, for this many minutes. */
    private function work(int $minutes = 60): void
    {
        $outreach = app(OutreachService::class);
        for ($i = 0; $i < $minutes; $i += 5) {
            $outreach->queueFollowUps($this->space->refresh());
            $outreach->plan($this->space);
            $outreach->sendDue($this->space);
            $this->travel(5)->minutes();
        }
    }

    private function automatic(): void
    {
        $this->as('sales')->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => true, 'automatic' => true])->assertOk();
    }

    private function overview(): array
    {
        return $this->as('sales')->getJson($this->url('sales/overview'))->assertOk()->json('data');
    }

    private function total(array $rows, string $label): int
    {
        return collect($rows)->firstWhere('label', $label)['count'];
    }

    public function test_a_simulated_send_changes_nothing_but_the_simulated_record(): void
    {
        $planned = $this->prospect('planned');
        $written = $this->prospect('written');
        $this->schedule($planned)->assertOk();
        $this->work();
        $detail = $this->as('sales')->postJson($this->url("sales/leads/$written->id/reply"), ['body' => 'Hi'])->assertSuccessful()->json('data');
        $this->assertSame(['simulated', 'simulated'], [$detail['messages'][0]['delivery'], $detail['sends'][0]['status']]);

        foreach ([$planned, $written] as $lead) {
            $send = $lead->sends()->sole();
            $this->assertSame(['simulated', 'simulated', false], [$send->status, $send->delivery, $send->live]);
            $this->assertNull($send->sent_at);
            $this->assertNotNull($send->simulated_at);
            $this->assertSame('proposal_ready', $lead->refresh()->status->value);
            $this->assertNull($lead->last_contact_at);
        }
        $this->assertSame(0, ActivityLog::query()->where('action', 'lead.updated')->count());

        $overview = $this->overview();
        $this->assertSame([0, 2], [$overview['sent_today'], $overview['simulated_today']]);
        $this->assertSame([0, 0], [$this->total($overview['month'], 'Leads emailed'), $this->total($overview['funnel'], 'Sent')]);
        $schedule = $this->getJson($this->url('sales/schedule'))->assertOk()->json('data');
        $this->assertSame([0, 2, false], [$schedule['sent'], $schedule['simulated'], $schedule['live']]);
        $this->assertSame(0, last($this->getJson($this->url('sales/results?days=30'))->json('data'))['contacted']);
        $this->assertSame(0, $this->getJson($this->url('sales/leads?status=sent'))->json('meta.total'));
        $this->assertSame([true, true], array_column($this->getJson($this->url('sales/pipeline'))->assertOk()->json('data'), 'simulated'));
        $this->getJson($this->url('sales/options'))->assertJsonPath('data.live', false);
        $this->assertSame([], $this->left());
        // Nobody was contacted, so the lead may still be deleted.
        $this->as('admin')->deleteJson($this->url("sales/leads/$written->id"))->assertOk();
    }

    public function test_a_real_send_counts_everywhere(): void
    {
        $this->mode(true);
        $planned = $this->prospect('planned');
        $written = $this->prospect('written');
        $this->schedule($planned)->assertOk();
        $this->work();
        $this->as('sales')->postJson($this->url("sales/leads/$written->id/reply"), ['body' => 'Hi'])->assertSuccessful();
        foreach ([$planned, $written] as $lead) {
            $send = $lead->sends()->sole();
            $this->assertSame(['sent', 'mail', true, null], [$send->status, $send->delivery, $send->live, $send->simulated_at]);
            $this->assertSame('sent', $lead->refresh()->status->value);
            $this->assertNotNull($lead->last_contact_at);
        }
        $overview = $this->overview();
        $this->assertSame([2, 0, 2, 2], [$overview['sent_today'], $overview['simulated_today'], $this->total($overview['month'], 'Leads emailed'), $this->total($overview['funnel'], 'Sent')]);
        $this->assertSame(2, last($this->getJson($this->url('sales/results?days=30'))->json('data'))['contacted']);
        $this->assertCount(2, $this->left());
        $this->as('admin')->deleteJson($this->url("sales/leads/$written->id"))->assertUnprocessable();
    }

    public function test_a_failed_send_is_neither_sent_nor_simulated(): void
    {
        $this->mode(true);
        $this->app->instance(OutboundMail::class, new class extends OutboundMail
        {
            public function send(...$arguments): string
            {
                throw new RuntimeException('No connection');
            }
        });
        $lead = $this->prospect('planned');
        $this->schedule($lead)->assertOk();
        $this->work();
        $this->assertSame(['failed', null, null, null], array_values($lead->sends()->sole()->only(['status', 'delivery', 'sent_at', 'simulated_at'])));
        $this->assertSame(['proposal_ready', null, 0], [$lead->refresh()->status->value, $lead->last_contact_at, $lead->messages()->count()]);

        $other = $this->prospect('written');
        $this->as('sales')->postJson($this->url("sales/leads/$other->id/reply"), ['body' => 'Hi'])->assertServerError();
        $this->assertSame(['proposal_ready', 0, 0], [$other->refresh()->status->value, $other->messages()->count(), $other->sends()->count()]);
        $this->assertSame([0, 0], [$this->overview()['sent_today'], $this->overview()['simulated_today']]);
    }

    public function test_sent_elsewhere_is_a_real_contact_in_test_mode_too(): void
    {
        $lead = $this->prospect('form', ['email' => null]);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'By form', 'sent_elsewhere' => true])->assertSuccessful()
            ->assertJsonPath('data.status', 'sent')->assertJsonPath('data.messages.0.delivery', 'external');
        $this->assertNotNull($lead->refresh()->last_contact_at);
        $overview = $this->overview();
        $this->assertSame([1, 0, 0], [$this->total($overview['funnel'], 'Sent'), $overview['sent_today'], $overview['simulated_today']]);
        $this->assertSame(1, last($this->getJson($this->url('sales/results?days=30'))->json('data'))['contacted']);
    }

    public function test_simulated_follow_ups_run_and_never_become_real_ones(): void
    {
        $this->automatic();
        $lead = $this->prospect('tested');
        $this->schedule($lead)->assertOk();
        $this->work();
        $this->travel(3)->days();
        $this->work(120);
        $this->assertSame(['simulated', 'simulated'], $lead->sends()->orderBy('step')->pluck('status')->all());
        $this->assertSame('proposal_ready', $lead->refresh()->status->value);

        // One more is planned when the portal goes live.
        $this->travel(4)->days();
        $this->assertSame(1, app(OutreachService::class)->queueFollowUps($this->space->refresh()));
        $this->mode(true);
        $this->work(120);
        $this->assertSame(['simulated', 'simulated', 'cancelled'], $lead->sends()->orderBy('step')->pluck('status')->all());
        $this->travel(30)->days();
        $this->work(120);
        $this->assertSame([3, []], [$lead->sends()->count(), $this->left()]);

        // The real first email is not blocked, and its follow-ups start with the first one.
        $this->schedule($lead, 'Really the first')->assertOk();
        $this->work(120);
        $this->assertSame(['Really the first'], $this->left());
        $this->assertSame('sent', $lead->refresh()->status->value);
        $this->travel(3)->days();
        $this->work(120);
        $steps = app(OutreachService::class)->settings($this->space)['steps'];
        $this->assertSame(['Really the first', str_replace('{{company}}', 'tested', $steps[1]['subject'])], $this->left());
        $this->assertStringContainsString('walk you through it', $lead->sends()->where('status', 'sent')->latest('step')->first()->body);
    }

    public function test_going_live_holds_what_test_mode_planned_until_a_person_checks_it(): void
    {
        $planned = $this->prospect('planned');
        $this->schedule($planned, 'Old text')->assertOk();
        $this->as('sales')->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => true, 'warmup' => ['enabled' => true, 'start' => 1, 'days' => 90]])->assertOk();
        $queued = $this->prospect('queued');
        $this->schedule($queued, 'Old text')->assertOk();
        $this->assertSame(['scheduled', 'queued'], [$planned->sends()->sole()->status, $queued->sends()->sole()->status]);

        $this->mode(true);
        $this->travel(2)->hours();
        // Even when nothing was put on hold yet.
        $this->assertNull(app(OutreachService::class)->sendDue($this->space->refresh()));
        $this->work(120);
        $this->assertSame([], $this->left());
        foreach ([$planned, $queued] as $lead) {
            $send = $lead->sends()->sole();
            $this->assertSame(['draft', 'Planned in test mode. Check it and schedule it again.'], [$send->status, $send->failure]);
        }
        $this->schedule($planned, 'Checked text')->assertOk();
        $this->work(120);
        $this->assertSame(['Checked text'], $this->left());
        $this->assertSame('draft', $queued->sends()->sole()->status);
    }

    public function test_real_mail_that_waited_during_a_pause_in_test_mode_needs_a_new_check(): void
    {
        $this->mode(true);
        $this->travelTo(CarbonImmutable::parse('2026-03-10 22:00', 'Australia/Sydney'));
        $lead = $this->prospect('late');
        $this->schedule($lead)->assertOk();
        $this->assertTrue($lead->sends()->sole()->live);
        $this->mode(false);
        $this->work(10);
        $this->mode(true);
        $this->travelTo(CarbonImmutable::parse('2026-03-11 09:00', 'Australia/Sydney'));
        $this->work(120);
        $this->assertSame(['draft', []], [$lead->sends()->sole()->status, $this->left()]);
    }

    public function test_simulated_sends_do_not_use_up_the_real_limit_or_the_warm_up(): void
    {
        $settings = ['daily_limit' => 45, 'weekends' => true, 'warmup' => ['enabled' => true, 'start' => 2, 'days' => 90]];
        $this->as('sales')->patchJson($this->url('sales/schedule'), $settings)->assertOk();
        foreach (['one', 'two'] as $name) {
            $this->postJson($this->url("sales/leads/{$this->prospect($name)->id}/reply"), ['body' => 'Hi'])->assertSuccessful();
        }
        // Test mode keeps to the same number, counted apart.
        $this->postJson($this->url("sales/leads/{$this->prospect('three')->id}/reply"), ['body' => 'Hi'])->assertUnprocessable();
        $this->mode(true);
        foreach (['four', 'five'] as $name) {
            $this->postJson($this->url("sales/leads/{$this->prospect($name)->id}/reply"), ['body' => 'Hi'])->assertSuccessful();
        }
        $this->postJson($this->url("sales/leads/{$this->prospect('six')->id}/reply"), ['body' => 'Hi'])->assertUnprocessable();
        $this->assertCount(2, $this->left());

        // A warm-up that ran in test mode only starts with the first real email.
        $this->mode(false);
        $this->travel(1)->days();
        foreach ([false, true] as $on) {
            $this->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => true, 'warmup' => ['enabled' => $on, 'start' => 5, 'days' => 20]])->assertOk();
        }
        $this->travel(20)->days();
        $outreach = app(OutreachService::class);
        $day = CarbonImmutable::now('Australia/Sydney');
        $this->assertSame(45, $outreach->limit($this->space->refresh(), $day));
        $this->mode(true);
        $this->assertSame(5, $outreach->limit($this->space, $day));
        $this->postJson($this->url("sales/leads/{$this->prospect('seven')->id}/reply"), ['body' => 'Hi'])->assertSuccessful();
        $this->assertSame([5, 25], [$outreach->limit($this->space, $day), $outreach->limit($this->space, $day->addDays(10))]);
    }

    public function test_an_opened_page_after_a_simulated_send_is_not_news(): void
    {
        $lead = $this->prospect('viewer', ['owner_id' => $this->people['sales']->id]);
        $page = $lead->proposal()->create(['workspace_id' => $this->space->id, 'slug' => 'viewer-1', 'stage' => 'ready', 'content' => ['headline' => 'Hi'], 'is_public' => true]);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi'])->assertSuccessful();
        $visit = Request::create('/p/viewer-1', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0']);
        app(ProposalService::class)->recordView($page->refresh(), $visit);
        $this->assertSame([1, null, 'proposal_ready'], [$page->refresh()->views, $page->first_viewed_at, $lead->refresh()->status->value]);
        $this->assertSame([0, 0], [UserNotification::query()->where('event', 'proposal.opened')->count(), $lead->sends()->where('status', 'draft')->count()]);

        // The real email makes it news.
        $this->mode(true);
        $this->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Hi'])->assertSuccessful();
        app(ProposalService::class)->recordView($page->fresh(), $visit);
        $this->assertSame([2, 'opened'], [$page->refresh()->views, $lead->refresh()->status->value]);
        $this->assertSame(1, UserNotification::query()->where('event', 'proposal.opened')->count());
    }

    public function test_a_simulated_answer_leaves_the_question_open(): void
    {
        $lead = $this->prospect('asker', ['status' => 'sent']);
        $message = app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Jo', 'from_address' => 'hi@asker.example', 'body' => 'What does it cost?']);
        $contact = $lead->refresh()->last_contact_at;
        $this->travel(1)->hours();
        $this->as('sales')->postJson($this->url("inbox/$message->id/reply"), ['body' => 'It depends.'])->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.live', false);
        $this->assertEquals($contact, $lead->refresh()->last_contact_at);
        $this->assertSame(0, ActivityLog::query()->where('action', 'inbox.replied')->count());
        $this->mode(true);
        $this->postJson($this->url("inbox/$message->id/reply"), ['body' => 'It depends.'])->assertOk()->assertJsonPath('data.status', 'replied');
        $this->assertCount(1, $this->left());
    }

    public function test_a_simulated_client_email_does_not_move_its_lead(): void
    {
        $lead = $this->prospect('former', ['client_id' => $this->account->id]);
        LeadService::recordClientEmail($this->account, 'Hello', 'simulated', null);
        $this->assertSame(['proposal_ready', null, 1], [$lead->refresh()->status->value, $lead->last_contact_at, $lead->messages()->count()]);
        LeadService::recordClientEmail($this->account, 'Hello', 'mail', null);
        $this->assertSame('sent', $lead->refresh()->status->value);
    }

    public function test_old_rows_marked_sent_by_simulation_are_not_counted_and_not_changed(): void
    {
        $lead = $this->prospect('old', ['status' => 'sent']);
        $old = $lead->sends()->create(['workspace_id' => $this->space->id, 'step' => 1, 'subject' => 'x', 'body' => 'x', 'status' => 'sent', 'delivery' => 'simulated', 'send_date' => '2026-03-10', 'sent_at' => now()]);
        $lead->messages()->create(['workspace_id' => $this->space->id, 'direction' => 'out', 'channel' => 'email', 'body' => 'x', 'delivery' => 'simulated']);
        $overview = $this->overview();
        $this->assertSame([0, 1, 0], [$overview['sent_today'], $overview['simulated_today'], $this->total($overview['month'], 'Leads emailed')]);
        $this->getJson($this->url("sales/leads/$lead->id"))->assertJsonPath('data.sends.0.status', 'simulated');
        $this->mode(true);
        $this->automatic();
        $this->travel(10)->days();
        $this->work(30);
        $this->assertSame([1, 'sent', []], [$lead->sends()->count(), $old->refresh()->status, $this->left()]);
    }

    public function test_only_sales_sees_simulated_sends_and_only_of_its_own_workspace(): void
    {
        $lead = $this->prospect('mine');
        $this->schedule($lead)->assertOk();
        $foreign = Lead::query()->create(['workspace_id' => $this->other->id, 'company' => 'Foreign', 'identity' => 'foreign.example', 'email' => 'a@foreign.example', 'status' => 'queued']);
        $row = ['workspace_id' => $this->other->id, 'subject' => 'x', 'body' => 'x', 'send_date' => '2026-03-10', 'scheduled_at' => now()];
        $foreign->sends()->create([...$row, 'step' => 1, 'status' => 'simulated', 'delivery' => 'simulated', 'simulated_at' => now()]);
        $waiting = $foreign->sends()->create([...$row, 'step' => 2, 'status' => 'scheduled']);

        $this->assertSame(0, $this->overview()['simulated_today']);
        $this->assertSame([0, 1], [$this->getJson($this->url('sales/schedule'))->json('data.simulated'), count($this->getJson($this->url('sales/schedule'))->json('data.sends'))]);
        foreach (['team_leader', 'writer', 'va', 'client'] as $role) {
            foreach (['sales/overview', 'sales/schedule', "sales/leads/$lead->id", 'sales/options'] as $path) {
                $this->as($role)->getJson($this->url($path))->assertForbidden();
            }
            $this->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'x', 'body' => 'x'])->assertForbidden();
        }
        // Holding the emails of one workspace leaves the other alone.
        $this->mode(true);
        app(OutreachService::class)->plan($this->space->refresh());
        $this->assertSame(['draft', 'scheduled'], [$lead->sends()->sole()->status, OutreachSend::query()->findOrFail($waiting->id)->status]);
    }
}
