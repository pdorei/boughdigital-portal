<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Sales\SendDueOutreach;
use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Services\Messaging\InboxService;
use App\Services\Sales\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** One switch holds every planned email, and what is sent by hand keeps to the same hours and limit. */
class SendingPauseTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->withoutReview();
        $this->at('2026-03-10 09:00');
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Australia/Sydney'));
    }

    private function prospect(string $name): Lead
    {
        return $this->lead(['company' => $name, 'website' => "https://$name.example", 'email' => "a@$name.example"]);
    }

    private function plan(string ...$names): void
    {
        foreach ($names as $name) {
            $this->as('sales')->postJson($this->url("sales/leads/{$this->prospect($name)->id}/sends"), ['subject' => 'Hi', 'body' => 'Text'])->assertOk();
        }
    }

    private function pause(bool $paused = true): TestResponse
    {
        return $this->as('sales')->postJson($this->url('sales/schedule/pause'), ['paused' => $paused]);
    }

    private function settings(array $data = []): TestResponse
    {
        return $this->as('sales')->patchJson($this->url('sales/schedule'), ['daily_limit' => 45, 'weekends' => true, ...$data]);
    }

    /** Runs the scheduler every minute. @return list<string> the minutes at which an email left */
    private function work(int $minutes): array
    {
        $left = [];
        for ($i = 0; $i < $minutes; $i++) {
            $before = OutreachSend::query()->where('status', 'simulated')->count();
            SendDueOutreach::dispatchSync($this->space->id);
            if (OutreachSend::query()->where('status', 'simulated')->count() > $before) {
                $left[] = now('Australia/Sydney')->format('H:i');
            }
            $this->travel(1)->minutes();
        }

        return $left;
    }

    public function test_a_pause_holds_every_planned_email_and_a_restart_is_no_burst(): void
    {
        $this->plan('one', 'two', 'three');
        $this->assertSame(3, OutreachSend::query()->where('status', 'scheduled')->count());
        $this->pause()->assertOk()->assertJsonPath('data.settings.paused.by', 'QA Sales')->assertJsonPath('data.waiting', 3)->assertJsonPath('data.sends', []);
        $this->plan('four');
        $this->assertSame([], $this->work(100));
        $this->assertSame(['queued'], OutreachSend::query()->distinct()->pluck('status')->all());
        $this->as('sales')->getJson($this->url('sales/overview'))->assertJsonPath('data.paused', true);

        $resumed = now('Australia/Sydney')->format('H:i');
        $this->pause(false)->assertOk()->assertJsonPath('data.settings.paused', null);
        $left = $this->work(125);
        $this->assertCount(4, $left);
        $this->assertGreaterThan($resumed, $left[0]);
        for ($i = 1; $i < 4; $i++) {
            $this->assertGreaterThanOrEqual(3, CarbonImmutable::parse($left[$i - 1])->diffInMinutes(CarbonImmutable::parse($left[$i])));
        }
        $this->assertSame(['sales.schedule_paused', 'sales.schedule_resumed'], ActivityLog::query()->where('action', 'like', 'sales.schedule_%')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_pause_of_days_does_not_exceed_the_limit_of_the_day(): void
    {
        $this->settings(['warmup' => ['enabled' => true, 'start' => 2, 'days' => 90]])->assertOk();
        $this->pause()->assertOk();
        $this->plan('one', 'two', 'three', 'four', 'five');
        $this->at('2026-03-12 09:00');
        $this->pause(false)->assertOk()->assertJsonPath('data.limit_today', 2);
        $this->assertSame([2, 3], [OutreachSend::query()->where('status', 'scheduled')->count(), OutreachSend::query()->where('status', 'queued')->count()]);
    }

    public function test_a_worker_that_started_before_the_pause_sends_nothing(): void
    {
        $this->plan('one');
        $before = $this->space->refresh();
        $outreach = app(OutreachService::class);
        $this->pause()->assertOk();
        OutreachSend::query()->update(['status' => 'scheduled', 'scheduled_at' => now(), 'send_date' => '2026-03-10']);
        $this->assertNull($outreach->sendDue($before));
        OutreachSend::query()->update(['status' => 'queued', 'scheduled_at' => null, 'send_date' => null]);
        $this->assertSame(0, $outreach->plan($before));
    }

    public function test_no_follow_up_is_written_during_a_pause(): void
    {
        $this->settings(['automatic' => true])->assertOk();
        $this->plan('one');
        $this->assertCount(1, $this->work(60));
        $this->pause()->assertOk();
        $this->travel(5)->days();
        $this->assertSame([], $this->work(3));
        $this->assertSame(1, OutreachSend::query()->count());
        $this->pause(false)->assertOk();
        $this->work(1);
        $this->assertSame(2, OutreachSend::query()->count());
    }

    public function test_changing_other_settings_does_not_end_a_pause(): void
    {
        $this->plan('one');
        $this->pause()->assertOk();
        $this->settings(['daily_limit' => 50])->assertOk()->assertJsonPath('data.settings.paused.by', 'QA Sales');
        $this->assertSame('queued', OutreachSend::query()->sole()->status);
        $this->pause()->assertOk();
        $this->assertSame(1, ActivityLog::query()->where('action', 'sales.schedule_paused')->count());
    }

    public function test_only_who_may_change_the_schedule_can_pause_and_only_here(): void
    {
        foreach (['writer', 'client', 'va'] as $role) {
            $this->assertContains($this->as($role)->postJson($this->url('sales/schedule/pause'), ['paused' => true])->status(), [403, 404]);
        }
        $this->as('sales')->postJson('/elsewhere/api/sales/schedule/pause', ['paused' => true])->assertNoAccess();
        $this->assertNull(app(OutreachService::class)->settings($this->space->refresh())['paused']);
        $this->pause()->assertOk();
        $this->assertNull(app(OutreachService::class)->settings($this->other->refresh())['paused']);
    }

    public function test_the_limit_is_40_to_50_and_starts_at_45(): void
    {
        $this->as('sales')->getJson($this->url('sales/schedule'))->assertJsonPath('data.settings.daily_limit', 45)->assertJsonPath('data.limits', [40, 50]);
        foreach ([0, 39, 51, 200] as $refused) {
            $this->settings(['daily_limit' => $refused])->assertUnprocessable()->assertJsonValidationErrorFor('daily_limit');
        }
        foreach ([40, 50] as $allowed) {
            $this->settings(['daily_limit' => $allowed])->assertOk()->assertJsonPath('data.limit_today', $allowed);
        }
        // The slow start is still allowed to be lower.
        $this->settings(['warmup' => ['enabled' => true, 'start' => 5, 'days' => 20]])->assertOk()->assertJsonPath('data.limit_today', 5);
    }

    public function test_an_older_number_comes_inside_the_limits_and_zero_stays_stopped(): void
    {
        $outreach = app(OutreachService::class);
        $stored = function (int $limit) use ($outreach) {
            $this->space->update(['settings' => ['sales' => ['review' => false, 'daily_limit' => $limit]]]);

            return $outreach->settings($this->space->refresh());
        };
        $this->assertSame([50, null], [$stored(200)['daily_limit'], $stored(200)['paused']]);
        $this->assertSame([40, null], [$stored(3)['daily_limit'], $stored(3)['paused']]);
        $this->assertSame(45, $stored(0)['daily_limit']);
        $this->plan('one');
        $this->assertSame([], $this->work(40));
        // Saving another number is not a decision to start.
        $this->settings()->assertOk();
        $this->assertSame([], $this->work(40));
        $this->pause(false)->assertOk()->assertJsonPath('data.settings.paused', null);
        $this->assertCount(1, $this->work(40));
    }

    public function test_a_first_email_by_hand_follows_the_hours_the_limit_and_the_pause(): void
    {
        $lead = $this->prospect('hand');
        $write = fn (Lead $to) => $this->as('sales')->postJson($this->url("sales/leads/$to->id/reply"), ['body' => 'Hello']);
        foreach (['2026-03-10 07:29', '2026-03-10 21:01'] as $closed) {
            $this->at($closed);
            $write($lead)->assertUnprocessable()->assertJsonPath('errors.body.0', 'First emails leave between 07:30 and 21:00 (Australia/Sydney). Schedule this email instead.');
        }
        $this->settings(['weekends' => false])->assertOk();
        $this->at('2026-03-14 12:00');
        $write($lead)->assertUnprocessable();
        $this->at('2026-03-16 12:00');
        $this->pause()->assertOk();
        $write($lead)->assertUnprocessable();
        $this->pause(false)->assertOk();
        $this->assertSame(0, $lead->messages()->count());
        $this->settings(['warmup' => ['enabled' => true, 'start' => 1, 'days' => 90]])->assertOk();
        $write($lead)->assertOk();
        $write($this->prospect('second'))->assertUnprocessable();
        // What was sent elsewhere is only recorded.
        $this->postJson($this->url("sales/leads/{$this->prospect('third')->id}/reply"), ['body' => 'Hello', 'sent_elsewhere' => true])->assertOk();
    }

    public function test_an_answer_goes_at_once_at_night_during_a_pause(): void
    {
        $lead = $this->prospect('asks');
        $this->pause()->assertOk();
        $this->at('2026-03-14 23:30');
        app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Jo', 'from_address' => 'a@asks.example', 'body' => 'What does it cost?']);
        $this->as('sales')->postJson($this->url("sales/leads/$lead->id/reply"), ['body' => 'It depends'])->assertOk();
        $this->assertSame('simulated', $lead->messages()->where('direction', 'out')->sole()->delivery);
        $this->assertSame(0, $lead->sends()->count(), 'it takes no place in the limit');
    }
}
