<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum OutboxStatus: string
{
    use HasOptions;

    case Waiting = 'waiting';
    case Approved = 'approved';
    case Held = 'held';
    case Sent = 'sent';
    case Simulated = 'simulated';
    case Cancelled = 'cancelled';
    /** Only shown, never stored: a reminder that waits for its first approval. */
    case OwnerReview = 'owner_review';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting',
            self::Approved => 'Approved',
            self::Held => 'Held',
            self::Sent => 'Sent',
            self::Simulated => 'Simulated, not sent',
            self::Cancelled => 'Cancelled',
            self::OwnerReview => 'Waiting for the Super Admin',
        };
    }
}
