<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum UpworkProposalStatus: string
{
    use HasOptions;

    case Pending = 'pending';
    case Approved = 'approved';
    // Robert confirmed Apply; the apply task has a single-use token.
    case Submitting = 'submitting';
    // The apply task needs a person to confirm in the Claude session.
    case NeedsConfirmation = 'needs_confirmation';
    // The apply task reported a failure, or Robert checked Upwork and it was not sent.
    case Failed = 'failed';
    // No report arrived in time: check Upwork before doing anything else.
    case SubmissionUnknown = 'submission_unknown';
    case Sent = 'sent';
    case Rejected = 'rejected';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Submitting => 'Submitting via Claude',
            self::NeedsConfirmation => 'Needs confirmation',
            self::SubmissionUnknown => 'Unknown, check Upwork',
            default => ucfirst($this->value),
        };
    }

    /**
     * Statuses that still need a decision, a send or a check.
     */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Pending, self::Approved, ...self::submission()];
    }

    /**
     * Statuses of a proposal that went to the apply task.
     *
     * @return list<self>
     */
    public static function submission(): array
    {
        return [self::Submitting, self::NeedsConfirmation, self::Failed, self::SubmissionUnknown];
    }
}
