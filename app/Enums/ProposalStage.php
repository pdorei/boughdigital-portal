<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum ProposalStage: string
{
    use HasOptions;

    case Queued = 'queued';
    case PullingSemrush = 'pulling_semrush';
    case ReviewingWebsite = 'reviewing_website';
    case FindingContact = 'finding_contact';
    case Writing = 'writing';
    case Ready = 'ready';
    case Scheduled = 'scheduled';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::PullingSemrush => 'Pulling Semrush data',
            self::ReviewingWebsite => 'AI reviewing website',
            self::FindingContact => 'Finding contact details',
            self::Writing => 'Writing proposal',
            self::Ready => 'Proposal ready',
            self::Scheduled => 'Proposal ready, scheduled',
            self::Blocked => 'Needs attention',
        };
    }
}
