<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum InboxCategory: string
{
    use HasOptions;

    case NewRequest = 'new_request';
    case Revision = 'revision';
    case Approval = 'approval';
    case ApprovalRevision = 'approval_revision';
    case Question = 'question';
    case Complaint = 'complaint';
    case Billing = 'billing';
    case LeadReply = 'lead_reply';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::NewRequest => 'New request',
            self::Revision => 'Revision',
            self::Approval => 'Approval',
            self::ApprovalRevision => 'Approval + revision',
            self::Question => 'Question',
            self::Complaint => 'Complaint',
            self::Billing => 'Billing',
            self::LeadReply => 'Lead reply',
            self::Other => 'Other',
        };
    }
}
