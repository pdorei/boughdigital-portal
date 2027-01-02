<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Services\Messaging\OutboundMail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One planned, sent or simulated email to a lead. "sent" means that it really left; test mode ends in "simulated".
 */
class OutreachSend extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** The latest one. Whether it still fits the text is decided by outreach_send_approved in the database. */
    public function approval(): HasOne
    {
        return $this->hasOne(OutreachApproval::class)->latestOfMany();
    }

    protected static function booted(): void
    {
        static::creating(function (OutreachSend $send): void {
            $send->live ??= OutboundMail::isLive();
        });
    }

    /** Emails that really left. Rows of before "simulated" existed are told apart by their delivery. */
    public function scopeReallySent(Builder $query): void
    {
        $query->where('status', 'sent')->whereRaw("delivery is distinct from 'simulated'");
    }

    /** What counts as written so far: real emails, and in test mode the simulated ones too. */
    public function scopeWritten(Builder $query): void
    {
        OutboundMail::isLive() ? $query->reallySent() : $query->whereIn('status', ['sent', 'simulated']);
    }

    /** What takes a place in today's limit. Test mode has a count of its own, so it never uses up the real one. */
    public function scopeTakesPlace(Builder $query): void
    {
        $real = fn (Builder $q) => $q->where('live', true)->orWhere(fn (Builder $q) => $q->reallySent());
        $query->whereIn('status', ['scheduled', 'sending', 'sent', 'simulated', 'failed']);
        OutboundMail::isLive() ? $query->where($real)->where('status', '!=', 'simulated') : $query->whereNot($real);
    }

    /** The result to show. */
    public function result(): string
    {
        return $this->status === 'sent' && $this->delivery === 'simulated' ? 'simulated' : $this->status;
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'send_date' => 'date',
            'sent_at' => 'datetime',
            'automatic' => 'boolean',
            'live' => 'boolean',
            'simulated_at' => 'datetime',
        ];
    }
}
