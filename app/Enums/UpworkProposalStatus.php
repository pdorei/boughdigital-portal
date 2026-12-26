<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum UpworkProposalStatus: string
{
    use HasOptions;

    case Pending = 'pending';
    case Approved = 'approved';
    // Apply is sending it to Upwork right now (see UpworkApplyService).
    case Submitting = 'submitting';
    // Upwork answered PENDING, timed out or did not confirm: it may or may not
    // have the proposal. Sending is blocked until a person checks Upwork and
    // records "It was sent" or "It wasn't sent".
    case SubmissionUnknown = 'submission_unknown';
    case Sent = 'sent';
    case Rejected = 'rejected';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::SubmissionUnknown => 'Outcome unknown',
            default => ucfirst($this->value),
        };
    }

    /**
     * Statuses that still need a decision or a send.
     */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * Statuses that need a person: a decision, a send, or a check in Upwork.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Pending, self::Approved, self::SubmissionUnknown];
    }
}
