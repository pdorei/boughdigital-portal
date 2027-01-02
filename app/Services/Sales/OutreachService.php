<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Enums\EmailSource;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Messaging\OutboundMail;
use App\Support\Tenancy\DatabaseContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The daily outreach schedule. Times are planned in the workspace's own time
 * zone, between opening and closing time, with random gaps, up to the limit.
 * A send is claimed under a lock, so a retry or a second worker cannot repeat it.
 * In test mode an email ends as "simulated": the lead, the counts and the real limit stay as they were.
 */
class OutreachService
{
    /** Still to leave. A draft waits for a person, the others for their time. */
    public const WAITING = ['queued', 'scheduled', 'sending'];

    /** The first email and its follow-ups, in days after the first one. A workspace writes its own. */
    private const STEPS = [
        ['days' => 0, 'subject' => 'Some ideas for {{company}}', 'body' => "Hi {{name}},\n\nWe looked at the website of {{company}} and wrote down what we found, with a plan for the first 90 days:\n{{link}}\n\nWould a 15 minute call be useful?"],
        ['days' => 3, 'subject' => 'Re: Some ideas for {{company}}', 'body' => "Hi {{name}},\n\nJust checking that you saw the plan we wrote for {{company}}:\n{{link}}\n\nI am happy to walk you through it in 15 minutes."],
        ['days' => 7, 'subject' => 'Re: Some ideas for {{company}}', 'body' => "Hi {{name}},\n\nIs content for the website something you are looking at this quarter? If someone else decides about it, a name would help.\n\nThe plan is still here:\n{{link}}"],
        ['days' => 14, 'subject' => 'Re: Some ideas for {{company}}', 'body' => "Hi {{name}},\n\nThis is my last email about this. If the timing is not right, no problem. The plan stays here if you want it later:\n{{link}}"],
    ];

    public function __construct(private OutboundMail $mail, private ActivityLogger $activity, private DateTimePreferenceService $dates, private AiService $ai) {}

    /** @return array{daily_limit: int, paused: ?array{at: ?string, by: ?string}, weekends: bool, automatic: bool, automatic_since: ?string, review: bool, booking_url: ?string, steps: list<array{days: int, subject: string, body: string}>} */
    public function settings(Workspace $workspace): array
    {
        $stored = data_get($workspace->settings, 'sales.daily_limit');
        [$least, $most] = config('portal.sales.daily_limits');

        return [
            // Set before the limits existed: brought inside them.
            'daily_limit' => max($least, min($most, (int) ($stored ?: config('portal.sales.daily_limit')))),
            // A limit of 0 was the only way to stop sending. It stays stopped until a person resumes.
            'paused' => data_get($workspace->settings, 'sales.paused', $stored !== null && (int) $stored === 0 ? ['at' => null, 'by' => null] : null) ?: null,
            'weekends' => (bool) data_get($workspace->settings, 'sales.weekends', config('portal.sales.weekends')),
            // A person approves every first email and follow-up, with its page, before it may leave.
            'review' => (bool) data_get($workspace->settings, 'sales.review', true),
            // Off until someone switches it on: then the portal writes and plans emails to leads by itself.
            'automatic' => (bool) data_get($workspace->settings, 'sales.automatic', false),
            'automatic_since' => data_get($workspace->settings, 'sales.automatic_since'),
            'booking_url' => data_get($workspace->settings, 'sales.booking_url'),
            'steps' => data_get($workspace->settings, 'sales.steps') ?: self::STEPS,
            // Starts with a few emails a day and grows to the daily limit, so mail servers learn to trust the address.
            'warmup' => ['enabled' => false, 'start' => 5, 'days' => 21, 'since' => null, ...data_get($workspace->settings, 'sales.warmup', [])],
        ];
    }

    /** How many first and follow-up emails may leave on this day. Never more than the daily limit. */
    public function limit(Workspace $workspace, CarbonImmutable $day): int
    {
        ['daily_limit' => $limit, 'warmup' => $warmup] = $this->settings($workspace);
        if (! $warmup['enabled'] || ! $warmup['since'] || $limit <= $warmup['start']) {
            return $limit;
        }
        $since = $warmup['since'];
        if (OutboundMail::isLive()) {
            // Days of test mode taught no mail server anything, so the count starts at the first real email.
            $since = OutreachSend::query()->whereBelongsTo($workspace)->reallySent()->whereDate('send_date', '>=', $since)->min('send_date') ?? $day->toDateString();
        }
        $passed = (int) max(0, CarbonImmutable::parse(substr($since, 0, 10), $day->getTimezone())->startOfDay()->diffInDays($day->startOfDay()));

        return $passed >= $warmup['days'] ? $limit : (int) floor($warmup['start'] + ($limit - $warmup['start']) * $passed / $warmup['days']);
    }

    public function updateSettings(Workspace $workspace, User $user, array $data): array
    {
        abort_unless($user->hasPermission('sales.schedule.update', $workspace), 403);
        if (array_key_exists('review', $data) && (bool) $data['review'] !== $this->settings($workspace)['review'] && ! LeadChecks::isAdmin($user, $workspace)) {
            throw ValidationException::withMessages(['review' => 'Only an Admin can change the review before sending.']);
        }
        // The workspace row belongs to its managers; only the sales part of it is changed here.
        DatabaseContext::forWorkspace($workspace, fn () => DB::transaction(function () use ($workspace, $data) {
            $fresh = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $settings = $fresh->settings ?? [];
            $before = $settings['sales'] ?? [];
            $settings['sales'] = [...$before, 'paused' => $this->settings($fresh)['paused'], ...Arr::only($data, ['booking_url', 'steps']), 'daily_limit' => (int) $data['daily_limit'], 'weekends' => (bool) $data['weekends']];
            if (array_key_exists('review', $data)) {
                $settings['sales']['review'] = (bool) $data['review'];
            }
            if (isset($data['warmup'])) {
                $old = $before['warmup'] ?? [];
                $on = (bool) $data['warmup']['enabled'];
                // Changing the numbers does not start the count again; switching it on does.
                $since = $on ? (($old['enabled'] ?? false) ? $old['since'] : CarbonImmutable::now($this->dates->workspaceBusinessPreferences($fresh)['timezone'])->toDateString()) : null;
                $settings['sales']['warmup'] = ['enabled' => $on, 'start' => (int) $data['warmup']['start'], 'days' => (int) $data['warmup']['days'], 'since' => $since];
            }
            if (array_key_exists('automatic', $data) && (bool) $data['automatic'] !== (bool) ($before['automatic'] ?? false)) {
                // Leads written to before this moment are left alone.
                $settings['sales'] = [...$settings['sales'], 'automatic' => (bool) $data['automatic'], 'automatic_since' => $data['automatic'] ? now()->toISOString() : null];
                if (! $data['automatic']) {
                    OutreachSend::query()->where('workspace_id', $fresh->id)->where('automatic', true)->whereIn('status', ['queued', 'scheduled'])->update(['status' => 'cancelled', 'failure' => 'Automatic sending was switched off.']);
                }
            }
            $fresh->update(['settings' => $settings]);
            // Times not used yet are planned again under the new settings.
            OutreachSend::query()->where('workspace_id', $fresh->id)->where('status', 'scheduled')->update(['status' => 'queued', 'scheduled_at' => null, 'send_date' => null]);
        }));
        $workspace->refresh();
        $this->activity->log(ActivityEvent::ScheduleUpdated, $workspace, $user, null, Arr::except($this->settings($workspace), ['steps']));
        $this->plan($workspace);

        return $this->settings($workspace);
    }

    /**
     * Holds every planned email, or lets them go on. What had a time goes back in the queue, so after a pause the
     * emails get new times from now on, with the usual gaps and within the limit.
     */
    public function pause(Workspace $workspace, User $user, bool $paused): void
    {
        abort_unless($user->hasPermission('sales.schedule.update', $workspace), 403);
        $changed = DatabaseContext::forWorkspace($workspace, fn () => DB::transaction(function () use ($workspace, $user, $paused) {
            // The lock of the sender: an email is claimed before the pause or not at all.
            DB::select('select pg_advisory_xact_lock(48174, ?)', [$workspace->id]);
            $fresh = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $now = $this->settings($fresh);
            if ((bool) $now['paused'] === $paused) {
                return false;
            }
            $settings = $fresh->settings ?? [];
            $settings['sales'] = [...$settings['sales'] ?? [], 'daily_limit' => $now['daily_limit'], 'paused' => $paused ? ['at' => now()->toISOString(), 'by' => $user->name] : null];
            $fresh->update(['settings' => $settings]);
            OutreachSend::query()->where('workspace_id', $fresh->id)->where('status', 'scheduled')->update(['status' => 'queued', 'scheduled_at' => null, 'send_date' => null]);

            return true;
        }));
        $workspace->refresh();
        if ($changed) {
            $this->activity->log($paused ? ActivityEvent::SchedulePaused : ActivityEvent::ScheduleResumed, $workspace, $user);
        }
        $this->plan($workspace);
    }

    /** Read again each time: a worker may hold a workspace from before the pause. */
    private function isPaused(Workspace $workspace): bool
    {
        return (bool) $this->settings(Workspace::query()->findOrFail($workspace->id, ['id', 'settings']))['paused'];
    }

    /** First emails leave inside these hours of the workspace, on the days it sends. */
    private function isOpen(Workspace $workspace, CarbonImmutable $local): bool
    {
        [$open, $close] = config('portal.sales.window');

        return $local->format('H:i') >= $open && $local->format('H:i') <= $close && ($this->settings($workspace)['weekends'] || ! $local->isWeekend());
    }

    public function enqueue(Lead $lead, User $user, string $subject, string $body, bool $automatic = false): OutreachSend
    {
        abort_unless($user->hasPermission('sales.schedule.update', $lead->workspace_id), 403);
        $review = $this->settings($lead->workspace)['review'];
        if ($problem = $this->problem($lead) ?? self::unreadable($lead, "$subject\n$body", $review)) {
            throw ValidationException::withMessages(['lead' => $problem]);
        }

        $send = DB::transaction(function () use ($lead, $user, $subject, $body, $automatic, $review) {
            Lead::query()->lockForUpdate()->findOrFail($lead->id);
            if ($lead->sends()->whereIn('status', self::WAITING)->exists()) {
                throw ValidationException::withMessages(['lead' => 'An email to this lead is already waiting.']);
            }
            // What the person writes now replaces a draft that waited for them.
            $lead->sends()->where('status', 'draft')->whereNotExists(fn ($q) => $q->from('outreach_approvals')->whereColumn('outreach_send_id', 'outreach_sends.id'))->delete();
            $lead->sends()->where('status', 'draft')->update(['status' => 'cancelled', 'failure' => 'Replaced by a newer text.']);

            return $lead->sends()->create([
                'workspace_id' => $lead->workspace_id, 'step' => (int) $lead->sends()->max('step') + 1, 'subject' => $subject, 'body' => $body, 'created_by' => $user->id, 'automatic' => $automatic, 'status' => $review ? 'draft' : 'queued',
            ]);
        });
        $this->plan($lead->workspace);

        return $send->refresh();
    }

    public function cancel(OutreachSend $send, User $user): void
    {
        abort_unless($user->hasPermission('sales.schedule.update', $send->workspace_id), 403);
        if (! OutreachSend::query()->whereKey($send->id)->whereIn('status', ['draft', 'queued', 'scheduled'])->update(['status' => 'cancelled', 'failure' => "Cancelled by {$user->name}"])) {
            throw ValidationException::withMessages(['send' => 'This email has already been sent or cancelled.']);
        }
        if ($send->automatic) {
            // Otherwise the portal would write the same step again a minute later.
            $send->lead()->update(['follow_ups' => false]);
        }
    }

    /** Nothing written before may leave any more: the lead answered, was won or lost, or became a client. */
    public static function stop(Lead $lead, string $reason, bool $drafts = true): void
    {
        $lead->sends()->whereIn('status', [...$drafts ? ['draft'] : [], 'queued', 'scheduled'])->update(['status' => 'cancelled', 'failure' => $reason]);
    }

    /**
     * The next step for every lead that has not answered. Only with the switch on, only for leads first
     * written to since then, and never after a reply, a failed email or a word from a person.
     * Test mode also follows up what it simulated. Real sending looks at real emails only.
     */
    public function queueFollowUps(Workspace $workspace, ?CarbonImmutable $now = null): int
    {
        $settings = $this->settings($workspace);
        if (! $settings['automatic'] || ! $settings['automatic_since'] || $this->isPaused($workspace)) {
            return 0;
        }
        $now ??= CarbonImmutable::now();
        $steps = $settings['steps'];
        $live = OutboundMail::isLive();
        $at = 'coalesce(sent_at, simulated_at)';
        $leads = Lead::query()->whereBelongsTo($workspace)->with(['proposal', 'sends' => fn ($q) => $q->written()->oldest('step')])->whereIn('status', [LeadStatus::Sent, LeadStatus::Opened, ...$live ? [] : [LeadStatus::Queued, LeadStatus::ProposalReady]])->whereNull('client_id')->where('follow_ups', true)->whereNotNull('email')
            ->whereDoesntHave('messages', fn ($q) => $q->where('direction', 'in'))
            ->whereDoesntHave('sends', fn ($q) => $q->whereIn('status', [...self::WAITING, ...$settings['review'] ? ['draft'] : []])->orWhere(fn ($q) => $q->where('status', 'failed')->when($live, fn ($q) => $q->where('live', true))))
            ->whereHas('sends', fn ($q) => $q->written()->whereRaw("$at <= ?", [$now->subDay()->utc()]))
            ->whereDoesntHave('sends', fn ($q) => $q->written()->whereRaw("$at < ?", [CarbonImmutable::parse($settings['automatic_since'])->utc()]))
            ->oldest('last_contact_at')->limit(500)->get();
        $added = 0;
        foreach ($leads as $lead) {
            $written = $lead->sends->count();
            if (! $step = $steps[$written] ?? null) {
                continue;
            }
            $due = $lead->sends->map(fn (OutreachSend $send) => $send->sent_at ?? $send->simulated_at)->max()->toImmutable()->addDays($step['days'] - $steps[$written - 1]['days']);
            // Opening the page is the best moment to write again, the day after.
            if ($written === 1 && ($opened = $lead->proposal?->first_viewed_at)) {
                $due = $due->min($opened->toImmutable()->addDay());
            }
            if ($due->gt($now) || $this->problem($lead)) {
                continue;
            }
            $email = $this->fill($lead, $step);
            if (self::unreadable($lead, "$email[subject]\n$email[body]", $settings['review'])) {
                continue;
            }
            $lead->sends()->createOrFirst(['step' => (int) $lead->sends()->max('step') + 1], ['workspace_id' => $lead->workspace_id, ...$email, 'automatic' => true, 'status' => $settings['review'] ? 'draft' : 'queued', 'created_by' => $lead->owner_id]);
            $added++;
        }

        return $added;
    }

    /** A lead opened its page. With the switch off, the follow-up is written but waits for a person. */
    public function draftAfterView(Lead $lead): void
    {
        $settings = $this->settings($lead->workspace);
        $sent = $lead->sends()->reallySent()->count();
        if ($settings['automatic'] || ! ($step = $settings['steps'][$sent] ?? null) || $sent === 0 || $this->problem($lead) || $lead->sends()->whereIn('status', ['draft', ...self::WAITING])->exists()) {
            return;
        }
        $lead->sends()->createOrFirst(['step' => (int) $lead->sends()->max('step') + 1], ['workspace_id' => $lead->workspace_id, ...$this->fill($lead, $step), 'status' => 'draft', 'created_by' => $lead->owner_id]);
    }

    /**
     * What to write to this lead now: an answer, the first email or the next follow-up. Nothing is saved or sent.
     *
     * @return array{kind: string, subject: string, body: string, source: string}
     */
    public function suggest(Lead $lead, User $user): array
    {
        abort_unless($user->hasPermission('sales.leads.update', $lead->workspace_id), 403);
        $last = $lead->messages()->latest('id')->first();
        $steps = $this->settings($lead->workspace)['steps'];
        $sent = $lead->messages()->where('direction', 'out')->when(OutboundMail::isLive(), fn ($q) => $q->whereRaw("delivery is distinct from 'simulated'"))->count();
        $kind = $lead->messages()->where('direction', 'in')->exists() ? 'reply' : ($sent ? 'follow_up' : 'first');
        $text = $this->fill($lead, $steps[min($sent, count($steps) - 1)]);
        if (! $this->ai->isAvailable()) {
            if ($kind === 'reply') {
                throw ValidationException::withMessages(['body' => 'Claude is not connected, so this reply has to be written by hand.']);
            }

            return ['kind' => $kind, ...$text, 'source' => 'template'];
        }
        try {
            return ['kind' => $kind, ...$this->write($lead, $kind, $text, $user, $last?->body), 'source' => 'claude'];
        } catch (ClaudeException $exception) {
            if ($kind === 'reply') {
                throw ValidationException::withMessages(['body' => $exception->getMessage()]);
            }

            return ['kind' => $kind, ...$text, 'source' => 'template'];
        }
    }

    /** The first email for a lead whose page is ready: Claude when it is connected, otherwise the text of the workspace. */
    public function firstEmail(Lead $lead): array
    {
        $text = $this->fill($lead, $this->settings($lead->workspace)['steps'][0]);
        if (! $this->ai->isAvailable()) {
            return $text;
        }
        try {
            return $this->write($lead, 'first', $text);
        } catch (ClaudeException) {
            return $text;
        }
    }

    /** @throws ClaudeException */
    private function write(Lead $lead, string $kind, array $example, ?User $user = null, ?string $message = null): array
    {
        $link = $this->link($lead);
        $answer = $this->ai->json('sales.email', [
            'kind' => ['reply' => 'an answer to their last message', 'follow_up' => 'a short follow-up, they have not answered', 'first' => 'the first email'][$kind], 'company' => $lead->company, 'contact' => $lead->contact_name, 'industry' => $lead->industry,
            'findings' => implode(' ', array_slice($lead->proposal?->content['findings'] ?? [], 0, 4)) ?: null, 'link' => $link ?? 'none, do not mention a page', 'example' => $example['body'], 'message' => $message,
        ], ['type' => 'object', 'additionalProperties' => false, 'required' => ['subject', 'body'], 'properties' => ['subject' => ['type' => 'string'], 'body' => ['type' => 'string']]], $lead->workspace_id, user: $user, maxTokens: 1200);
        // Only our own page may be linked, and a first email without it makes no sense.
        $body = trim(preg_replace_callback('~(?:https?://|www\.)[^\s<>")]+~i', fn ($found) => $link && rtrim($found[0], '.,') === $link ? $link : '', strip_tags((string) ($answer['body'] ?? ''))));
        if ($body === '') {
            throw new ClaudeException(ClaudeException::REQUEST_FAILED, 'Claude returned an empty email.');
        }
        if ($link && $kind === 'first' && ! str_contains($body, $link)) {
            $body .= "\n\n$link";
        }

        return ['subject' => mb_substr(Str::squish(strip_tags((string) ($answer['subject'] ?? ''))), 0, 200) ?: $example['subject'], 'body' => mb_substr($body, 0, 10000)];
    }

    /** @param array{subject: string, body: string} $step */
    public function fill(Lead $lead, array $step): array
    {
        return EmailText::fill($lead, $step['subject'], $step['body'], $this->link($lead), $this->settings($lead->workspace)['booking_url'], fn () => app(PastClientService::class)->matches($lead)[0] ?? null);
    }

    /** The address of the proposal page, when it can be opened. With the review on, the approval of the email opens it. */
    private function link(Lead $lead): ?string
    {
        $opens = $lead->proposal?->is_public || ($lead->email && $this->settings($lead->workspace)['review']);

        return $opens && filled($lead->proposal?->content) ? route('proposal.show', $lead->proposal->slug) : null;
    }

    /**
     * An email must not point at a page the reader cannot open, or show a variable nobody filled in.
     *
     * @param  bool  $beforeReview  the page may still be private, because approving the email opens it
     */
    public static function unreadable(Lead $lead, string $body, bool $beforeReview = false): ?string
    {
        if ($open = EmailText::open($body)) {
            return 'This email still has a part that is not filled in: '.implode(', ', $open).'.';
        }
        $proposal = $lead->proposal()->first();

        return $proposal && str_contains($body, "/p/$proposal->slug") && ! (($beforeReview || $proposal->is_public) && filled($proposal->content)) ? ($beforeReview ? 'This email links to the proposal page, which has no text yet.' : 'This email links to the proposal page, which is still private. Make the page visible first.') : null;
    }

    /**
     * Real sending never takes over what test mode left behind: a person checks such an email first. A follow-up to an
     * email that was only simulated makes no sense to the reader, so it is cancelled. The other way round, what still
     * waits while test mode is on is marked, so it does not leave by itself later either.
     */
    private function holdTestEmails(Workspace $workspace): void
    {
        $waiting = fn () => OutreachSend::query()->whereBelongsTo($workspace)->whereIn('status', ['queued', 'scheduled']);
        if (! OutboundMail::isLive()) {
            $waiting()->where('live', true)->update(['live' => false]);

            return;
        }
        $clear = ['scheduled_at' => null, 'send_date' => null];
        $waiting()->where('live', false)->where('automatic', true)
            ->whereExists(fn ($q) => $q->from('outreach_sends as earlier')->whereColumn('earlier.lead_id', 'outreach_sends.lead_id')->where('earlier.delivery', 'simulated'))
            ->whereNotExists(fn ($q) => $q->from('outreach_sends as earlier')->whereColumn('earlier.lead_id', 'outreach_sends.lead_id')->where('earlier.status', 'sent')->whereRaw("earlier.delivery is distinct from 'simulated'"))
            ->update(['status' => 'cancelled', 'failure' => 'It followed an email that was only simulated.', ...$clear]);
        $waiting()->where('live', false)->update(['status' => 'draft', 'failure' => 'Planned in test mode. Check it and schedule it again.', ...$clear]);
    }

    /** Gives waiting emails a time today, as far as the limit and the closing time allow. Safe to run repeatedly. */
    public function plan(Workspace $workspace, ?CarbonImmutable $now = null): int
    {
        $timezone = $this->dates->workspaceBusinessPreferences($workspace)['timezone'];
        $now = ($now ?? CarbonImmutable::now())->setTimezone($timezone);
        $this->holdTestEmails($workspace);
        OutreachReview::hold($workspace);
        if ($now->isWeekend() && ! $this->settings($workspace)['weekends']) {
            return 0;
        }

        return DB::transaction(function () use ($workspace, $now) {
            DB::select('select pg_advisory_xact_lock(48174, ?)', [$workspace->id]);
            if ($this->isPaused($workspace)) {
                return 0;
            }
            $today = $now->toDateString();
            // Yesterday's unsent times go back in the queue instead of all leaving at once.
            OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'scheduled')->whereDate('send_date', '<', $today)->update(['status' => 'queued', 'scheduled_at' => null, 'send_date' => null]);

            $planned = OutreachSend::query()->whereBelongsTo($workspace)->whereDate('send_date', $today)->takesPlace();
            $room = $this->limit($workspace, $now) - (clone $planned)->count();
            if ($room <= 0) {
                return 0;
            }
            [$open, $close] = array_map(fn ($time) => $now->setTimeFromTimeString($time), config('portal.sales.window'));
            [$min, $max] = config('portal.sales.gap_minutes');
            $last = (clone $planned)->max('scheduled_at');
            $cursor = $last ? CarbonImmutable::parse($last, 'UTC')->setTimezone($now->getTimezone()) : null;
            $time = $cursor && $cursor->gt($now) ? $cursor->addMinutes(random_int($min, $max)) : ($now->lt($open) ? $open->addMinutes(random_int(0, 20)) : $now->addMinutes(random_int($min, $max)));

            $count = 0;
            foreach (OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'queued')->oldest('id')->limit($room)->get() as $send) {
                if ($time->gt($close)) {
                    break;
                }
                $send->update(['status' => 'scheduled', 'scheduled_at' => $time->utc(), 'send_date' => $today]);
                $time = $time->addMinutes(random_int($min, $max));
                $count++;
            }

            return $count;
        });
    }

    /** Sends at most one due email per workspace, so a delayed worker never sends a burst. */
    public function sendDue(Workspace $workspace, ?CarbonImmutable $now = null): ?OutreachSend
    {
        $now ??= CarbonImmutable::now();
        $local = $now->setTimezone($this->dates->workspaceBusinessPreferences($workspace)['timezone']);
        if (! $this->isOpen($workspace, $local)) {
            return null;
        }

        $send = DB::transaction(function () use ($workspace, $now) {
            DB::select('select pg_advisory_xact_lock(48174, ?)', [$workspace->id]);
            // Stopped halfway: it may or may not have left, so it is never sent again by itself.
            OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'sending')->where('updated_at', '<', $now->subMinutes(15)->utc())->update(['status' => 'failed', 'failure' => 'Stopped while sending. Check whether it arrived before writing again.']);
            if ($this->isPaused($workspace)) {
                return null;
            }
            $gap = (int) config('portal.sales.gap_minutes.0');
            if (OutreachSend::query()->whereBelongsTo($workspace)->where(OutboundMail::isLive() ? 'sent_at' : 'simulated_at', '>', $now->subMinutes($gap)->utc())->exists()) {
                return null;
            }
            OutreachReview::hold($workspace);
            // Checked here too: what test mode planned never leaves for real.
            $send = OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'scheduled')->when(OutboundMail::isLive(), fn ($q) => $q->where('live', true))->where('scheduled_at', '<=', $now->utc())->oldest('scheduled_at')->first();
            $send?->update(['status' => 'sending']);

            return $send;
        });
        if (! $send) {
            return null;
        }

        $lead = $send->lead;
        if ($problem = $this->problem($lead) ?? self::unreadable($lead, "$send->subject\n$send->body")) {
            // Once a person confirms the address it can still leave, so it waits for them instead of being lost.
            $send->update($problem === self::unconfirmed($lead) ? ['status' => 'draft', 'failure' => $problem, 'scheduled_at' => null, 'send_date' => null] : ['status' => 'cancelled', 'failure' => $problem]);

            return $send;
        }
        [$body, $url] = CommercialEmail::sign($lead->workspace_id, $lead->email, $send->body);

        try {
            $delivery = $this->mail->send($lead->email, $send->subject, $body, unsubscribeUrl: $url, workspaceId: $lead->workspace_id, threadId: $lead->thread_id);
        } catch (Throwable $exception) {
            report($exception);
            // Not retried automatically: the provider may have accepted it before the error.
            $send->update(['status' => 'failed', 'failure' => 'The mail server did not confirm this email. Check before sending again.']);

            return $send;
        }
        DB::transaction(function () use ($send, $lead, $delivery, $now) {
            $simulated = $delivery === 'simulated';
            $send->update(['status' => $simulated ? 'simulated' : 'sent', $simulated ? 'simulated_at' : 'sent_at' => $now->utc(), 'delivery' => $delivery]);
            $lead->messages()->create(['workspace_id' => $lead->workspace_id, 'direction' => 'out', 'channel' => 'email', 'body' => $send->subject."\n\n".$send->body, 'delivery' => $delivery, 'created_by' => $send->created_by]);
            if ($simulated) {
                return;
            }
            $lead->update(['last_contact_at' => now(), ...$this->mail->threadId ? ['thread_id' => $this->mail->threadId] : []]);
            app(LeadService::class)->move($lead, [LeadStatus::Queued, LeadStatus::ProposalReady], LeadStatus::Sent);
        });

        return $send;
    }

    public function today(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('sales.schedule.view', $workspace), 403);
        $timezone = $this->dates->workspaceBusinessPreferences($workspace)['timezone'];
        $sends = OutreachSend::query()->whereBelongsTo($workspace)->whereDate('send_date', CarbonImmutable::now($timezone)->toDateString())->with(['lead:id,company', 'approval'])->orderBy('scheduled_at')->get();
        $next = OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'queued')->with(['lead:id,company', 'approval'])->oldest('id')->limit(100)->get();
        $review = OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'draft');

        return [
            'settings' => $this->settings($workspace), 'limits' => config('portal.sales.daily_limits'), 'limit_today' => $this->limit($workspace, CarbonImmutable::now($timezone)), 'timezone' => $timezone, 'live' => OutboundMail::isLive(),
            'sent' => $sends->filter(fn (OutreachSend $send) => $send->result() === 'sent')->count(), 'simulated' => $sends->filter(fn (OutreachSend $send) => $send->result() === 'simulated')->count(), 'waiting' => OutreachSend::query()->whereBelongsTo($workspace)->where('status', 'queued')->count(),
            'sends' => $sends->map(fn (OutreachSend $send) => [
                'id' => $send->id, 'company' => $send->lead->company, 'subject' => $send->subject, 'step' => $send->step, 'status' => $send->result(),
                'delivery' => $send->delivery, 'failure' => $send->failure, 'time' => $send->scheduled_at?->setTimezone($timezone)->format('H:i'), 'automatic' => $send->automatic, 'lead_id' => $send->lead_id, 'approved_by' => $send->approval?->approver_name, 'approved_at' => $send->approval?->approved_at?->toISOString(),
            ])->values(),
            'queue' => $next->map(fn (OutreachSend $send) => ['id' => $send->id, 'lead_id' => $send->lead_id, 'company' => $send->lead->company, 'subject' => $send->subject, 'step' => $send->step, 'automatic' => $send->automatic, 'approved_by' => $send->approval?->approver_name]),
            'review_total' => (clone $review)->count(),
            'review' => $review->with('lead:id,company')->oldest('id')->limit(100)->get()->map(fn (OutreachSend $send) => ['id' => $send->id, 'lead_id' => $send->lead_id, 'company' => $send->lead->company, 'subject' => $send->subject, 'step' => $send->step, 'automatic' => $send->automatic, 'note' => $send->failure]),
            'may_change_review' => LeadChecks::isAdmin($user, $workspace),
        ];
    }

    public function unsubscribe(string $token): bool
    {
        try {
            [$workspaceId, $email] = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }
        // The signed link names the workspace; the visitor has no account.
        CommercialEmail::suppress((int) $workspaceId, $email, CommercialEmail::UNSUBSCRIBED);

        return true;
    }

    public function unsubscribeUrl(Lead $lead): string
    {
        return CommercialEmail::sign($lead->workspace_id, $lead->email, '')[1];
    }

    /**
     * A first email written by hand counts like a planned one: it takes a place
     * in today's limit. An answer to someone who wrote to us does not. In test mode it is recorded as simulated.
     *
     * @param  ?string  $approved  the mark of the text the person read and approved, needed while the review is on
     */
    public function recordFirstContact(Lead $lead, User $user, string $subject, string $body, string $delivery, ?string $approved = null): void
    {
        $now = CarbonImmutable::now();
        $simulated = $delivery === 'simulated';
        $send = $lead->sends()->create(['workspace_id' => $lead->workspace_id, 'step' => (int) $lead->sends()->max('step') + 1, 'subject' => $subject, 'body' => $body, 'created_by' => $user->id, 'status' => 'draft']);
        if ($this->settings($lead->workspace)['review']) {
            app(OutreachReview::class)->record($lead, $send, $user, (string) $approved);
        }
        $send->update([
            'status' => $simulated ? 'simulated' : 'sent', 'delivery' => $delivery,
            'scheduled_at' => $now->utc(), $simulated ? 'simulated_at' : 'sent_at' => $now->utc(), 'send_date' => $now->setTimezone($this->dates->workspaceBusinessPreferences($lead->workspace)['timezone'])->toDateString(),
        ]);
    }

    /** A first email by hand follows the pause, the hours and the limit of the planned ones. */
    public function ensureRoomToday(Workspace $workspace): void
    {
        $now = CarbonImmutable::now($this->dates->workspaceBusinessPreferences($workspace)['timezone']);
        $today = $now->toDateString();
        DB::select('select pg_advisory_xact_lock(48174, ?)', [$workspace->id]);
        if ($this->isPaused($workspace)) {
            throw ValidationException::withMessages(['body' => 'Sending is paused. Schedule this email, so it leaves after somebody resumes.']);
        }
        if (! $this->isOpen($workspace, $now)) {
            [$open, $close] = config('portal.sales.window');
            throw ValidationException::withMessages(['body' => "First emails leave between $open and $close ({$now->getTimezone()->getName()})".($this->settings($workspace)['weekends'] ? '' : ', Monday to Friday').'. Schedule this email instead.']);
        }
        if (OutreachSend::query()->whereBelongsTo($workspace)->whereDate('send_date', $today)->takesPlace()->count() >= $this->limit($workspace, $now)) {
            throw ValidationException::withMessages(['body' => 'Today\'s limit for new contacts is reached. Schedule this email instead.']);
        }
    }

    /** Why no planned email may go to this lead, or null. */
    public function problem(Lead $lead): ?string
    {
        return match (true) {
            ! filter_var((string) $lead->email, FILTER_VALIDATE_EMAIL) => 'This lead has no email address.',
            LeadService::isClientAddress($lead->workspace_id, $lead->email) => 'This address belongs to a client. Emails to clients go through the outbox.',
            $lead->client_id !== null => 'This lead is already a client.',
            in_array($lead->status, [LeadStatus::Replied, LeadStatus::Meeting, LeadStatus::Won, LeadStatus::Lost], true) => "This lead is \"{$lead->status->label()}\", so automatic emails have stopped.",
            default => CommercialEmail::problem($lead->workspace_id, $lead->email) ?? self::unconfirmed($lead),
        };
    }

    /** Nobody knows where the address came from, so nothing is sent until a person confirms it. */
    public static function unconfirmed(Lead $lead): ?string
    {
        return ($lead->email_source ?? EmailSource::Unknown) === EmailSource::Unknown ? 'Nobody recorded where this address came from. Confirm it first.' : null;
    }
}
