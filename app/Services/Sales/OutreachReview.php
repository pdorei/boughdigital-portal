<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Models\Lead;
use App\Models\LeadProposal;
use App\Models\OutreachApproval;
use App\Models\OutreachSend;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Messaging\OutboundMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Review before sending": a person reads the email and the proposal page together and approves that exact text.
 * The database refuses to let an email leave without it (outreach_requires_approval).
 */
class OutreachReview
{
    private const WAITING = ['draft', 'queued', 'scheduled'];

    public function __construct(private OutreachService $outreach, private ActivityLogger $activity) {}

    /** Everything the reader will see, and the mark of this exact text. */
    public function show(Lead $lead, User $user, string $subject, string $body, ?OutreachSend $send = null): array
    {
        abort_unless($user->hasPermission('sales.schedule.view', $lead->workspace_id), 403);
        $page = self::page($lead, "$subject $body");

        return [
            'id' => $send?->id, 'lead_id' => $lead->id, 'company' => $lead->company, 'to' => $lead->email, 'source' => $lead->email_source?->label(),
            'step' => $send?->step, 'automatic' => (bool) $send?->automatic, 'status' => $send?->status, 'note' => $send?->failure, 'subject' => $subject, 'body' => $body,
            'page' => $page ? ['content' => $page->content, 'figures' => $page->semrush_snapshot, 'is_public' => $page->is_public, 'booking_url' => ($page->content['booking_url'] ?? null) ?: $this->outreach->settings($lead->workspace)['booking_url']] : null,
            'problem' => $this->problem($lead, $user, $subject, $body, $page), 'hash' => self::hash($subject, $body, $page),
            'can_approve' => $user->hasPermission('sales.schedule.update', $lead->workspace_id),
        ];
    }

    /** Approves what the person has on the screen, opens the page for the reader and gives the email its place in the queue. */
    public function approve(OutreachSend $send, User $user, string $hash): void
    {
        DB::transaction(function () use ($send, $user, $hash): void {
            $lead = Lead::query()->lockForUpdate()->findOrFail($send->lead_id);
            $send = OutreachSend::query()->lockForUpdate()->findOrFail($send->id);
            if ($send->status !== 'draft') {
                throw ValidationException::withMessages(['send' => 'This email is no longer waiting for approval.']);
            }
            if ($lead->sends()->whereIn('status', OutreachService::WAITING)->exists()) {
                throw ValidationException::withMessages(['send' => 'Another email to this lead is already waiting.']);
            }
            $this->record($lead, $send, $user, $hash);
            $send->update(['status' => 'queued', 'failure' => null, 'live' => OutboundMail::isLive()]);
        });
        $this->outreach->plan($send->lead->workspace);
    }

    /** Keeps who approved what. Call it inside a transaction, before the email may leave. */
    public function record(Lead $lead, OutreachSend $send, User $user, string $hash): void
    {
        abort_unless($user->hasPermission('sales.schedule.update', $lead->workspace_id), 403);
        $page = self::page($lead, "$send->subject $send->body", lock: true);
        if (! hash_equals(self::hash($send->subject, $send->body, $page), $hash)) {
            throw ValidationException::withMessages(['approved' => 'The email or the page changed after you opened it. Read it again and approve the new text.']);
        }
        if ($problem = $this->problem($lead, $user, $send->subject, $send->body, $page)) {
            throw ValidationException::withMessages(['approved' => $problem]);
        }
        if ($page && ! $page->is_public) {
            app(ProposalService::class)->publish($page, $user, true);
            $lead->unsetRelation('proposal');
        }
        OutreachApproval::query()->create([
            'workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'outreach_send_id' => $send->id, 'approved_by' => $user->id, 'approver_name' => $user->name, 'approved_at' => now(),
            'subject' => $send->subject, 'body' => $send->body, 'page' => $page?->content, 'live' => OutboundMail::isLive(),
        ]);
        $this->activity->log(ActivityEvent::OutreachApproved, $lead->workspace, $user, $lead, ['name' => $lead->company, 'step' => $send->step, 'page' => $page !== null]);
    }

    /** Another text needs another approval, so it waits for one again. */
    public function rewrite(OutreachSend $send, User $user, string $subject, string $body): OutreachSend
    {
        abort_unless($user->hasPermission('sales.schedule.update', $send->workspace_id), 403);
        if ($problem = OutreachService::unreadable($send->lead, "$subject\n$body", beforeReview: true)) {
            throw ValidationException::withMessages(['body' => $problem]);
        }
        $changed = OutreachSend::query()->whereKey($send->id)->whereIn('status', self::WAITING)
            ->update(['subject' => $subject, 'body' => $body, 'status' => 'draft', 'failure' => null, 'scheduled_at' => null, 'send_date' => null]);
        if (! $changed) {
            throw ValidationException::withMessages(['send' => 'This email has already been sent or cancelled.']);
        }

        return $send->refresh();
    }

    /** Planned emails without an approval of their present text go back to a person. */
    public static function hold(Workspace $workspace): void
    {
        OutreachSend::query()->whereBelongsTo($workspace)->whereIn('status', ['queued', 'scheduled'])->whereRaw('not outreach_send_approved(outreach_sends)')->update([
            'status' => 'draft', 'scheduled_at' => null, 'send_date' => null,
            'failure' => DB::raw("case when exists (select 1 from outreach_approvals a where a.outreach_send_id = outreach_sends.id) then 'It changed after it was approved. Read it again and approve the new text.' else 'Nobody approved this email yet.' end"),
        ]);
    }

    private function problem(Lead $lead, User $user, string $subject, string $body, ?LeadProposal $page): ?string
    {
        return $this->outreach->problem($lead) ?? OutreachService::unreadable($lead, "$subject\n$body", beforeReview: true)
            ?? ($page && ! $page->is_public && ! $user->hasPermission('sales.proposals.update', $lead->workspace_id) ? 'The page is still private and you may not make it visible. Ask somebody who may.' : null);
    }

    /** The proposal page this text links to. */
    private static function page(Lead $lead, string $text, bool $lock = false): ?LeadProposal
    {
        $page = LeadProposal::query()->where('lead_id', $lead->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $page && str_contains($text, "/p/$page->slug") ? $page : null;
    }

    private static function hash(string $subject, string $body, ?LeadProposal $page): string
    {
        return hash('sha256', json_encode([$subject, $body, $page?->content], JSON_THROW_ON_ERROR));
    }
}
