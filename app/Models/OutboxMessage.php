<?php

namespace App\Models;

use App\Enums\OutboxStatus;
use App\Models\Concerns\BelongsToWorkspace;
use App\Services\Messaging\OutboundMail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One message to a client. "sent" means that it really left; test mode ends in "simulated". */
class OutboxMessage extends Model
{
    use BelongsToWorkspace;

    /** About an unpaid invoice. A Super Admin approves it before the Team Leader does. */
    public const REMINDER = 'invoice_reminder';

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function inboxMessage(): BelongsTo
    {
        return $this->belongsTo(InboxMessage::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ownerApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_approved_by');
    }

    public function isReminder(): bool
    {
        return $this->source === self::REMINDER;
    }

    /** Whether the first of the two approvals is missing. One of test mode does not count once sending is real. */
    public function needsOwner(): bool
    {
        return $this->isReminder() && (! $this->owner_approved_at || (OutboundMail::isLive() && ! $this->owner_approved_live));
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(OutboxApproval::class);
    }

    /** Rows of before "simulated" existed are told apart by their delivery. */
    public function isSimulated(): bool
    {
        return $this->status === OutboxStatus::Simulated || ($this->status === OutboxStatus::Sent && $this->delivery === 'simulated');
    }

    /** The approval that counts now. One of test mode never lets a message really leave. */
    public function currentApproval(): ?OutboxApproval
    {
        return $this->approvals->whereNull('revoked_at')->sortByDesc('id')->first(fn (OutboxApproval $approval) => $approval->live || ! OutboundMail::isLive());
    }

    /** The status to show: an approval that no longer counts means that the message waits again. */
    public function result(): OutboxStatus
    {
        return match (true) {
            $this->isSimulated() => OutboxStatus::Simulated,
            in_array($this->status, [OutboxStatus::Waiting, OutboxStatus::Approved], true) && $this->needsOwner() => OutboxStatus::OwnerReview,
            $this->status === OutboxStatus::Approved && ! $this->currentApproval() => OutboxStatus::Waiting,
            default => $this->status,
        };
    }

    public function scopeReallySent(Builder $query): void
    {
        $query->where('status', OutboxStatus::Sent)->whereRaw("delivery is distinct from 'simulated'");
    }

    /** What test mode recorded and nobody received. */
    public function scopeSimulated(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('status', OutboxStatus::Simulated)->orWhere(fn (Builder $q) => $q->where('status', OutboxStatus::Sent)->where('delivery', 'simulated')));
    }

    /** A reminder that waits for a Super Admin. */
    public function scopeToApproveFirst(Builder $query): void
    {
        $query->where('source', self::REMINDER)->whereIn('status', [OutboxStatus::Waiting, OutboxStatus::Approved])
            ->where(fn (Builder $q) => $q->whereNull('owner_approved_at')->when(OutboundMail::isLive(), fn (Builder $q) => $q->orWhere('owner_approved_live', false)));
    }

    /** Waits for the Team Leader, also when the only approval was given in test mode. */
    public function scopeToApprove(Builder $query): void
    {
        $query->whereNot(fn (Builder $q) => $q->toApproveFirst())->where(fn (Builder $q) => $q->where('status', OutboxStatus::Waiting)
            ->when(OutboundMail::isLive(), fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->where('status', OutboxStatus::Approved)->whereDoesntHave('approvals', self::counts(...)))));
    }

    public function scopeApproved(Builder $query): void
    {
        $query->where('status', OutboxStatus::Approved)->whereNot(fn (Builder $q) => $q->toApproveFirst())->when(OutboundMail::isLive(), fn (Builder $q) => $q->whereHas('approvals', self::counts(...)));
    }

    private static function counts(Builder $approvals): void
    {
        $approvals->whereNull('revoked_at')->where('live', true);
    }

    protected function casts(): array
    {
        return [
            'status' => OutboxStatus::class,
            'document_ids' => 'array',
            'sent_at' => 'datetime',
            'simulated_at' => 'datetime',
            'portal_at' => 'datetime',
            'owner_approved_at' => 'datetime',
            'owner_approved_live' => 'boolean',
        ];
    }
}
