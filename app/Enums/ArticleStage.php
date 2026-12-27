<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** The delivery workflow. Moves are made only by DeliveryWorkflowService. */
enum ArticleStage: string
{
    use HasOptions;

    case NotStarted = 'not_started';
    case BriefReady = 'brief_ready';
    case Writing = 'writing';
    case Submitted = 'submitted';
    case AiCheck = 'ai_check';
    case TlEdit = 'tl_edit';
    case ClientReview = 'client_review';
    case Revisions = 'revisions';
    case Approved = 'approved';
    case Delivered = 'delivered';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not started',
            self::BriefReady => 'Brief ready',
            self::Writing => 'Writing',
            self::Submitted => 'Submitted',
            self::AiCheck => 'AI check',
            self::TlEdit => 'TL edit',
            self::ClientReview => 'Client review',
            self::Revisions => 'Revisions',
            self::Approved => 'Approved',
            self::Delivered => 'Delivered',
            self::Published => 'Published',
        };
    }

    /** The simple article status that belongs to each delivery stage. */
    public function articleStatus(): ArticleStatus
    {
        return match ($this) {
            self::NotStarted, self::BriefReady, self::Writing, self::Revisions => ArticleStatus::Draft,
            self::Submitted, self::AiCheck, self::TlEdit, self::ClientReview => ArticleStatus::Review,
            self::Approved, self::Delivered => ArticleStatus::Approved,
            self::Published => ArticleStatus::Published,
        };
    }

    /** What a client sees. Internal checking stages are not told apart. */
    public function clientLabel(): string
    {
        return match ($this) {
            self::NotStarted => 'Planned',
            self::BriefReady, self::Writing => 'In progress',
            self::Submitted, self::AiCheck, self::TlEdit => 'In review with us',
            self::ClientReview => 'Ready for your review',
            self::Revisions => 'Being revised',
            self::Approved, self::Delivered => 'Approved',
            self::Published => 'Published',
        };
    }

    public function isDone(): bool
    {
        return in_array($this, self::done(), true);
    }

    /** @return list<self> Stages that count as delivered work. */
    public static function done(): array
    {
        return [self::Approved, self::Delivered, self::Published];
    }

    /** @return list<self> Stages in which the assigned writer may edit the text. */
    public static function writerEditable(): array
    {
        return [self::BriefReady, self::Writing, self::Revisions];
    }

    /** @return list<self> Stages in which a manager may edit. Text being checked, reviewed or approved is locked for everyone. */
    public static function managerEditable(): array
    {
        return [self::NotStarted, self::BriefReady, self::Writing, self::TlEdit, self::Revisions];
    }
}
