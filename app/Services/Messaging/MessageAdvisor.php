<?php

namespace App\Services\Messaging;

use App\Enums\ArticleStage;
use App\Enums\InboxCategory;
use App\Models\Article;
use App\Models\InboxMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a labelled client message into a suggestion for the Team Leader. It
 * only ever fills the suggestion of the message: pieces are moved and tasks are
 * made by a person through InboxService::decide().
 */
class MessageAdvisor
{
    private const SURE = 70;

    private const ABOUT_WORK = [InboxCategory::Approval, InboxCategory::ApprovalRevision, InboxCategory::Revision];

    /** The pieces a client can say something about: the ones they have seen. */
    public function pieces(InboxMessage $message): Collection
    {
        return $message->client
            ? $message->client->articles()->whereIn('stage', [ArticleStage::ClientReview, ...ArticleStage::done()])->orderByRaw('stage = ? desc', [ArticleStage::ClientReview->value])->latest('updated_at')->limit(50)->get(['id', 'workspace_id', 'client_id', 'title', 'stage', 'assigned_writer_id'])
            : collect();
    }

    /** An approval with a condition is not an approval, whoever labelled it. */
    public function guard(InboxCategory $category, int $confidence, string $body): array
    {
        $signals = TriageRules::signals($body);
        if ($category === InboxCategory::Approval && ($signals['withdrawn'] || $signals['negated'] || $signals['conditional'] || $signals['several'] || $signals['questioned'])) {
            return ['category' => $signals['questioned'] ? InboxCategory::Question : (($signals['withdrawn'] || $signals['negated']) && ! $signals['several'] ? InboxCategory::Revision : InboxCategory::ApprovalRevision), 'confidence' => min($confidence, 60)];
        }

        return ['category' => $category, 'confidence' => $confidence];
    }

    /**
     * @param  array{action?: ?string, reason?: ?string, piece?: ?int}  $ai  what Claude proposed; it can only make the suggestion more careful
     * @return array{suggested_action: ?string, suggested_article_id: ?int, suggestion_reason: ?string, suggestion_status: ?string}
     */
    public function advise(InboxMessage $message, array $ai = []): array
    {
        if ($message->client && $message->category === InboxCategory::NewRequest && ! $message->hasTask()) {
            return ['suggested_action' => 'task', 'suggested_article_id' => null, 'suggestion_reason' => 'The client asks for something new.', 'suggestion_status' => 'open'];
        }
        if (! $message->client || ! in_array($message->category, self::ABOUT_WORK, true)) {
            return ['suggested_action' => null, 'suggested_article_id' => null, 'suggestion_reason' => null, 'suggestion_status' => null];
        }

        $signals = TriageRules::signals($message->body);
        $pieces = $this->pieces($message);
        [$action, $why] = match (true) {
            $signals['several'] => [null, 'The message is about more than one piece, or names a piece only by its place in a list. Decide for each piece separately.'],
            $signals['withdrawn'] => ['changes', 'The client takes an earlier approval back.'],
            $signals['negated'] && $signals['vague'] => ['clarify', 'The client does not approve, but does not say what should change.'],
            $signals['negated'] => ['changes', 'The client does not approve.'],
            $message->category === InboxCategory::ApprovalRevision => ['changes', 'The client is positive, but asks for something first. That is not an approval yet.'],
            $signals['vague'] => ['clarify', 'The client wants changes, but does not say which.'],
            $message->category === InboxCategory::Revision => ['changes', 'The client asks for changes.'],
            $message->confidence < self::SURE => ['clarify', 'This may be an approval, but the wording is not clear.'],
            default => ['approve', 'The client approves without a condition.'],
        };
        if ($action === 'approve' && in_array($ai['action'] ?? null, ['changes', 'clarify', 'none'], true)) {
            [$action, $why] = [$ai['action'] === 'changes' ? 'changes' : 'clarify', 'The wording looks like an approval, but Claude read it differently.'];
        }

        [$piece, $which] = $action === null ? [null, null] : $this->match($message, $pieces, $action, $ai['piece'] ?? null);
        if ($action === 'approve' && $piece) {
            $shown = $piece->transitions()->where('to_stage', ArticleStage::ClientReview)->max('created_at');
            if ($piece->stage !== ArticleStage::ClientReview) {
                [$action, $which] = [null, "\"{$piece->title}\" is already \"{$piece->stage->label()}\", so there is nothing to approve."];
            } elseif ($shown && $message->received_at->lt($shown)) {
                [$action, $which] = ['clarify', "\"{$piece->title}\" was changed after this message, so the client may mean the earlier version."];
            }
        }
        $said = trim((string) ($ai['reason'] ?? ''));

        return [
            'suggested_action' => $action, 'suggested_article_id' => $piece?->id, 'suggestion_status' => 'open',
            'suggestion_reason' => Str::limit(implode(' ', array_filter([$why, $which, $said !== '' ? 'Claude: '.Str::limit($said, 250) : null])), 690),
        ];
    }

    /** @return array{0: ?Article, 1: ?string} a piece only when nothing else can be meant */
    private function match(InboxMessage $message, Collection $pieces, string $action, ?int $hint): array
    {
        $plain = fn (string $text) => ' '.trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))).' ';
        $body = $plain($message->body);
        $named = $pieces->filter(fn (Article $piece) => mb_strlen(trim($plain($piece->title))) >= 4 && str_contains($body, $plain($piece->title)));
        if ($named->count() === 1) {
            return [$named->first(), null];
        }
        if ($message->article_id && ($linked = $pieces->firstWhere('id', $message->article_id))) {
            return [$linked, null];
        }

        $review = $pieces->where('stage', ArticleStage::ClientReview);
        // Taking an approval back or asking for changes can also be about work that is already approved.
        $possible = $named->isNotEmpty() ? $named : ($action === 'approve' ? $review : $pieces);
        if ($possible->count() === 1) {
            return [$possible->first(), null];
        }
        $guess = $hint ? $pieces->firstWhere('id', $hint) : null;

        return [null, $possible->isEmpty() ? 'No piece of this client is waiting for an answer.' : "{$possible->count()} pieces could be meant. Choose the right one.".($guess ? " Claude thinks it is \"{$guess->title}\"." : '')];
    }
}
