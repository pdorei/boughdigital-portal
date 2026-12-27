<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum LeadStatus: string
{
    use HasOptions;

    case Queued = 'queued';
    case ProposalReady = 'proposal_ready';
    case Sent = 'sent';
    case Opened = 'opened';
    case Replied = 'replied';
    case Meeting = 'meeting';
    case Won = 'won';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::ProposalReady => 'Proposal ready',
            self::Sent => 'Sent',
            self::Opened => 'Opened',
            self::Replied => 'Replied',
            self::Meeting => 'Meeting',
            self::Won => 'Won',
            self::Lost => 'Lost',
        };
    }
}
