<?php

namespace Tests\Feature\Portal2027;

use App\Enums\ProposalStage;
use App\Jobs\Sales\SendDueOutreach;
use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\OutreachApproval;
use App\Models\OutreachSend;
use App\Services\Messaging\InboxService;
use App\Services\Sales\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** No first email or follow-up leaves before a person approved its exact text together with its page. */
class OutreachReviewTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 09:00', 'Australia/Sydney'));
    }

    /** Email that leaves for real, but into memory. */
    private function live(bool $on = true): void
    {
        config(['portal.outbound_mail' => $on ? 'mail' : 'dry_run', 'mail.default' => 'array', 'portal.sender.address' => '1 Test Street, Sydney']);
        Cache::forget('portal.sender');
    }

    private function left(): int
    {
        return app('mailer')->getSymfonyTransport()->messages()->count();
    }

    private function page(Lead $lead, bool $public = false): LeadProposal
    {
        return LeadProposal::query()->create(['workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'slug' => "page-$lead->id", 'stage' => ProposalStage::Ready, 'is_public' => $public, 'content' => ['headline' => 'A plan für Harbour', 'findings' => ['Few pages'], 'gaps' => [], 'quick_wins' => [], 'plan' => ['Write'], 'booking_url' => null]]);
    }

    private function schedule(Lead $lead, string $body = 'Hello there'): OutreachSend
    {
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/sends"), ['subject' => 'Ideas', 'body' => $body])->assertOk();

        return $lead->sends()->latest('id')->first();
    }

    private function review(OutreachSend $send): array
    {
        return $this->getJson($this->url("sales/sends/$send->id/review"))->assertOk()->json('data');
    }

    private function approve(OutreachSend $send, ?string $hash = null): TestResponse
    {
        return $this->postJson($this->url("sales/sends/$send->id/approve"), ['approved' => $hash ?? $this->review($send)['hash']]);
    }

    private function work(int $minutes = 60): void
    {
        for ($i = 0; $i < $minutes; $i += 3) {
            SendDueOutreach::dispatchSync($this->space->id);
            $this->travel(3)->minutes();
        }
    }

    public function test_an_email_waits_until_a_person_approves_it_with_its_page(): void
    {
        $lead = $this->lead();
        $page = $this->page($lead);
        $body = 'Our plan: '.route('proposal.show', $page->slug);
        $send = $this->schedule($lead, $body);
        $this->work();
        $this->assertSame(['draft', 0, false], [$send->refresh()->status, $lead->messages()->count(), $page->refresh()->is_public]);
        auth()->logout();
        $this->get("/p/$page->slug")->assertNotFound();

        $shown = $this->as('sales')->getJson($this->url('sales/schedule'))->assertJsonPath('data.settings.review', true)->assertJsonPath('data.review_total', 1)->assertJsonPath('data.review.0.id', $send->id)->assertOk() ? $this->review($send) : [];
        $this->assertSame(['hello@harbour.example', 'Ideas', $body, 'A plan für Harbour', null], [$shown['to'], $shown['subject'], $shown['body'], $shown['page']['content']['headline'], $shown['problem']]);
        $this->approve($send)->assertOk()->assertJsonPath('data.review_total', 0)->assertJsonPath('data.sends.0.approved_by', 'QA Sales');

        $approval = OutreachApproval::query()->sole();
        $this->assertSame([$send->id, $this->people['sales']->id, 'QA Sales', 'Ideas', $body, false], [$approval->outreach_send_id, $approval->approved_by, $approval->approver_name, $approval->subject, $approval->body, $approval->live]);
        $this->assertEquals($page->content, $approval->page);
        $this->assertEquals(now()->toDateTimeString(), $approval->approved_at->toDateTimeString());
        $this->assertTrue($page->refresh()->is_public, 'the reader can open it');
        $this->assertSame(1, ActivityLog::query()->where('action', 'sales.email_approved')->count());
        $this->work();
        $this->assertSame('simulated', $send->refresh()->status);
        $this->approve($send, str_repeat('x', 64))->assertUnprocessable();
        $this->getJson($this->url("sales/leads/$lead->id"))->assertJsonPath('data.sends.0.approved_by', 'QA Sales');
    }

    public function test_a_changed_email_needs_a_new_approval(): void
    {
        $send = $this->schedule($this->lead());
        $old = $this->review($send)['hash'];
        $this->approve($send)->assertOk();
        $this->patchJson($this->url("sales/sends/$send->id"), ['subject' => 'Ideas', 'body' => 'Another text'])->assertOk()->assertJsonPath('data.status', 'draft');
        $this->work();
        $this->assertSame('draft', $send->refresh()->status);
        // The mark of the earlier text does not approve this one.
        $this->approve($send, $old)->assertUnprocessable()->assertJsonValidationErrorFor('approved');
        $this->approve($send)->assertOk();
        $this->work();
        $this->assertSame(['simulated', 2], [$send->refresh()->status, OutreachApproval::query()->count()]);
        $this->assertSame(['Hello there', 'Another text'], OutreachApproval::query()->orderBy('id')->pluck('body')->all());
        $this->patchJson($this->url("sales/sends/$send->id"), ['subject' => 'Ideas', 'body' => 'Too late'])->assertUnprocessable();
    }

    public function test_a_changed_page_needs_a_new_approval(): void
    {
        $lead = $this->lead();
        $page = $this->page($lead);
        $send = $this->schedule($lead, 'See '.route('proposal.show', $page->slug));
        $seen = $this->review($send)['hash'];
        $edit = fn (string $headline) => $this->putJson($this->url("sales/leads/$lead->id/proposal"), ['headline' => $headline, 'plan' => ['Write']])->assertOk();
        $edit('Changed while somebody was reading');
        $this->approve($send, $seen)->assertUnprocessable();
        $this->assertSame(0, OutreachApproval::query()->count());
        $this->approve($send)->assertOk();
        $edit('Changed after the approval');
        $this->assertSame('draft', $send->refresh()->status);
        $this->assertStringContainsString('changed after it was approved', $send->failure);
        $this->work();
        $this->assertSame(0, $lead->messages()->count());
        // Also when something else changes the page.
        $this->approve($send)->assertOk();
        $page->refresh()->update(['content' => [...$page->content, 'plan' => ['Something else']]]);
        $this->work();
        $this->assertSame('draft', $send->refresh()->status);
        // A page the email does not link to is no part of it.
        $other = $this->lead(['company' => 'B', 'website' => 'https://b.example', 'email' => 'a@b.example']);
        $this->page($other);
        $plain = $this->schedule($other);
        $this->assertNull($this->review($plain)['page']);
        $this->approve($plain)->assertOk();
        $this->assertFalse($other->proposal()->sole()->is_public);
    }

    public function test_a_first_email_by_hand_needs_the_approval_in_the_same_step(): void
    {
        $lead = $this->lead();
        $page = $this->page($lead);
        $body = 'Hello, see '.route('proposal.show', $page->slug);
        $url = $this->url("sales/leads/$lead->id");
        $this->as('sales')->getJson($url)->assertJsonPath('data.needs_review', true);
        $this->postJson("$url/reply", ['body' => $body])->assertUnprocessable()->assertJsonValidationErrorFor('approved');
        $hash = $this->postJson("$url/review", ['body' => $body])->assertOk()->assertJsonPath('data.subject', 'Re: Harbour Plumbing')->assertJsonPath('data.page.content.headline', 'A plan für Harbour')->json('data.hash');
        $this->postJson("$url/reply", ['body' => "$body!", 'approved' => $hash])->assertUnprocessable()->assertJsonValidationErrorFor('approved');
        $this->assertSame([0, 0, 0, false], [$lead->messages()->count(), $lead->sends()->count(), OutreachApproval::query()->count(), $page->refresh()->is_public]);
        $this->postJson("$url/reply", ['body' => $body, 'approved' => $hash])->assertOk();
        $this->assertSame(['simulated', true, $body], [$lead->sends()->sole()->status, $page->refresh()->is_public, OutreachApproval::query()->sole()->body]);
    }

    public function test_a_browser_sends_other_line_ends_with_a_form_and_it_is_still_the_same_text(): void
    {
        $lead = $this->lead();
        $url = $this->url("sales/leads/$lead->id");
        $hash = $this->as('sales')->postJson("$url/review", ['body' => "Hi Jo,\n\nHello"])->assertOk()->json('data.hash');
        $this->post("$url/reply", ['body' => "Hi Jo,\r\n\r\nHello", 'approved' => $hash], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame("Hi Jo,\n\nHello", OutreachApproval::query()->sole()->body);
    }

    public function test_an_answer_and_a_note_of_something_sent_elsewhere_need_no_review(): void
    {
        $lead = $this->lead();
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'I called', 'sent_elsewhere' => true])->assertOk();
        app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Jo', 'from_address' => 'hello@harbour.example', 'body' => 'Tell me more']);
        $this->as('sales')->getJson($this->url("sales/leads/$lead->id"))->assertJsonPath('data.needs_review', false);
        $this->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'Gladly'])->assertOk();
        $this->assertSame(0, OutreachApproval::query()->count());
    }

    public function test_automatic_emails_and_follow_ups_wait_too(): void
    {
        $this->as('sales')->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => true, 'automatic' => true])->assertOk();
        $lead = $this->lead();
        $this->approve($this->schedule($lead))->assertOk();
        $this->work();
        $this->travel(4)->days();
        $this->work();
        $second = $lead->sends()->where('step', 2)->sole();
        $this->assertSame(['draft', true], [$second->status, $second->automatic]);
        $this->assertSame(2, $lead->sends()->count(), 'written once, however long it waits');
        $this->approve($second)->assertOk();
        $this->work();
        $this->assertSame('simulated', $second->refresh()->status);
    }

    public function test_what_was_planned_before_the_review_existed_is_held(): void
    {
        $this->withoutReview();
        $send = $this->schedule($this->lead());
        $this->assertSame('scheduled', $send->status);
        $this->space->update(['settings' => []]);
        $this->work();
        $this->assertSame(['draft', 'Nobody approved this email yet.'], [$send->refresh()->status, $send->failure]);
    }

    public function test_only_an_admin_switches_the_review_off(): void
    {
        $save = fn (string $role, bool $review) => $this->as($role)->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => true, 'review' => $review]);
        $save('sales', true)->assertOk();
        $save('sales', false)->assertUnprocessable()->assertJsonValidationErrorFor('review');
        $save('admin', false)->assertOk()->assertJsonPath('data.settings.review', false);
        $this->assertFalse(ActivityLog::query()->where('action', 'sales.schedule_updated')->latest('id')->first()->details['review']);
        $send = $this->schedule($this->lead());
        $this->assertSame('scheduled', $send->status);
        // On again: what nobody approved goes back to a person.
        $save('admin', true)->assertOk()->assertJsonPath('data.review_total', 1);
        $this->assertSame('draft', $send->refresh()->status);
        $this->assertTrue(app(OutreachService::class)->settings($this->other)['review']);
    }

    public function test_who_may_not_plan_emails_may_not_approve_them(): void
    {
        $send = $this->schedule($this->lead());
        $hash = $this->review($send)['hash'];
        foreach (['writer', 'va', 'client', 'team_leader'] as $role) {
            $this->as($role)->postJson($this->url("sales/sends/$send->id/approve"), ['approved' => $hash])->assertNoAccess();
        }
        $this->as('owner')->postJson("/elsewhere/api/sales/sends/$send->id/approve", ['approved' => $hash])->assertNotFound();
        $this->getJson("/elsewhere/api/sales/sends/$send->id/review")->assertNotFound();
        $this->assertSame(0, OutreachApproval::query()->count());
    }

    public function test_who_may_not_share_a_page_cannot_open_it_by_approving(): void
    {
        $lead = $this->lead();
        $page = $this->page($lead);
        $send = $this->schedule($lead, 'See '.route('proposal.show', $page->slug));
        DB::table('role_permissions')->where('role', 'sales')->where('permission', 'sales.proposals.update')->delete();
        Cache::flush();
        $this->app->forgetScopedInstances();
        $this->people['sales'] = $this->people['sales']->fresh();
        $this->as('sales');
        $this->approve($send)->assertUnprocessable();
        $this->assertFalse($page->refresh()->is_public);
    }

    public function test_an_approval_of_test_mode_lets_nothing_leave(): void
    {
        $send = $this->schedule($this->lead());
        $this->approve($send)->assertOk();
        $this->live();
        $this->work();
        $this->assertSame(['draft', 0], [$send->refresh()->status, $this->left()]);
        $this->as('sales');
        $this->approve($send)->assertOk();
        $this->assertSame([false, true], OutreachApproval::query()->orderBy('id')->pluck('live')->all());
        $this->work();
        $this->assertSame(['sent', 1], [$send->refresh()->status, $this->left()]);
    }

    #[TestWith(['sending'])]
    #[TestWith(['sent'])]
    #[TestWith(['simulated'])]
    public function test_the_database_refuses_what_nobody_approved(string $status): void
    {
        $send = $this->schedule($this->lead());
        $refused = function (callable $change): void {
            try {
                DB::transaction($change);
                $this->fail('The database let it through.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('needs an approval of its exact text', $exception->getMessage());
            }
        };
        $refused(fn () => DB::table('outreach_sends')->where('id', $send->id)->update(['status' => $status]));
        $refused(fn () => DB::table('outreach_sends')->insert(['workspace_id' => $this->space->id, 'lead_id' => $send->lead_id, 'step' => 9, 'subject' => 'x', 'body' => 'x', 'status' => $status]));
        $this->approve($send)->assertOk();
        $refused(fn () => DB::table('outreach_sends')->where('id', $send->id)->update(['status' => $status, 'body' => 'Other']));
        $refused(fn () => DB::table('outreach_sends')->where('id', $send->id)->update(['status' => $status, 'live' => true]));
        $this->people['sales']->update(['is_active' => false]);
        $refused(fn () => DB::table('outreach_sends')->where('id', $send->id)->update(['status' => $status]));
        $this->people['sales']->update(['is_active' => true]);
        $this->assertSame(1, DB::table('outreach_sends')->where('id', $send->id)->update(['status' => $status]));
        $refused(fn () => DB::table('outreach_sends')->where('id', $send->id)->update(['body' => 'Rewritten afterwards']));
    }

    public function test_an_approval_that_was_given_stays_when_the_text_is_replaced(): void
    {
        $lead = $this->lead();
        $send = $this->schedule($lead);
        $this->approve($send)->assertOk();
        $this->patchJson($this->url("sales/sends/$send->id"), ['subject' => 'Ideas', 'body' => 'New'])->assertOk();
        $this->schedule($lead, 'Newer');
        $this->assertSame(['cancelled', 1], [$send->refresh()->status, OutreachApproval::query()->count()]);
    }
}
