<?php

namespace Tests\Feature\Portal2027;

use App\Enums\ArticleStage;
use App\Enums\InboxCategory;
use App\Enums\UserRole;
use App\Jobs\Messaging\TriageMessage;
use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\ArticleTransition;
use App\Models\InboxMessage;
use App\Models\MessageDecision;
use App\Models\OutboxMessage;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\TriageRules;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** A client's message suggests; a person decides; only then does a piece move. */
class MessageDecisionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function review(string $title = 'How to choose a lawyer', string $stage = 'client_review'): Article
    {
        $done = in_array($stage, ['approved', 'delivered', 'published'], true);

        return $this->piece(['title' => $title, 'stage' => $stage, 'status' => ArticleStage::from($stage)->articleStatus(), 'client_approved_at' => $done ? now() : null]);
    }

    private function message(string $body, string $channel = 'email', ?string $external = null): InboxMessage
    {
        $id = app(InboxService::class)->receive($this->space, ['channel' => $channel, 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => $body, 'external_id' => $external])->id;

        return $this->stored($id);
    }

    private function stored(int $id): InboxMessage
    {
        return DatabaseContext::forWorkspace($this->space, fn () => InboxMessage::query()->findOrFail($id));
    }

    private function total(string $model): int
    {
        return DatabaseContext::forWorkspace($this->space, fn () => $model::query()->count());
    }

    private function stage(Article $piece): string
    {
        return DatabaseContext::forWorkspace($this->space, fn () => $piece->refresh()->stage->value);
    }

    /** @return array<string, array{0: string, 1: string, 2: ?string}> body, category, suggestion with one piece in review */
    public static function wordings(): array
    {
        return [
            'clear approval' => ['Looks great, approved.', 'approval', 'approve'],
            'positive with a change' => ['Looks good, but please change the title.', 'approval_revision', 'changes'],
            'conditional approval' => ['Approved once you update the introduction.', 'approval_revision', 'changes'],
            'only thanks' => ['Thanks for sending this.', 'other', null],
            'changes without detail' => ['Please make some changes.', 'revision', 'clarify'],
            'one of two' => ['I approve the first article, but not the second.', 'approval_revision', null],
            'refusal' => ['This is not approved.', 'revision', 'clarify'],
            'approval withdrawn' => ['Please ignore my previous approval.', 'revision', 'changes'],
            'question' => ['Is this approved?', 'question', null],
            'approval with a polite ending' => ['Approved, no changes needed. Let me know if you need anything else.', 'approval', 'approve'],
            'both' => ['Happy with both, approved.', 'approval_revision', null],
            'curly apostrophe' => ['I can’t approve this yet, the tone in the second section is wrong.', 'revision', 'changes'],
            'capital letters' => ['APPROVED EXCEPT THE HEADING', 'approval_revision', 'changes'],
        ];
    }

    #[DataProvider('wordings')]
    public function test_wording_leads_to_a_suggestion_and_never_moves_a_piece(string $body, string $category, ?string $action): void
    {
        $piece = $this->review();
        foreach (['email', 'whatsapp', 'upwork', 'portal'] as $channel) {
            $message = $this->message($body, $channel);
            $this->assertSame([$category, $action], [$message->category->value, $message->suggested_action]);
        }
        $this->assertSame('client_review', $this->stage($piece));
        $this->assertSame([0, 0], [$this->total(ArticleTransition::class), $this->total(MessageDecision::class)]);
    }

    public function test_a_withdrawn_approval_leaves_an_approved_piece_alone_until_it_is_confirmed(): void
    {
        $piece = $this->review(stage: 'approved');
        $message = $this->message('Please ignore my previous approval.');
        $this->assertSame(['changes', $piece->id, 'approved'], [$message->suggested_action, $message->suggested_article_id, $this->stage($piece)]);
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/decide"), ['action' => 'changes', 'article_id' => $piece->id, 'stage' => 'approved', 'note' => 'Client took the approval back.'])->assertOk();
        $this->assertSame('revisions', $this->stage($piece));
    }

    public function test_confirming_moves_the_piece_and_records_everything(): void
    {
        $piece = $this->review();
        $message = $this->message('Looks great, approved.');
        $this->as('team_leader')->getJson($this->url("inbox/$message->id"))->assertOk()
            ->assertJsonPath('data.suggestion.action', 'approve')->assertJsonPath('data.suggestion.article_id', $piece->id)->assertJsonPath('data.suggestion.pieces.0.approve', true);
        $this->getJson($this->url('inbox?to_decide=1'))->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($this->url("inbox/$message->id/decide"), ['action' => 'approve', 'article_id' => $piece->id, 'stage' => 'client_review'])->assertOk()
            ->assertJsonPath('data.suggestion.status', 'decided')->assertJsonPath('data.suggestion.decisions.0.by', $this->people['team_leader']->name);

        $this->assertSame('approved', $this->stage($piece));
        DatabaseContext::forWorkspace($this->space, function () use ($message, $piece) {
            $decision = MessageDecision::query()->sole();
            $this->assertSame([$message->id, $piece->id, InboxCategory::Approval, 75, 'rules', 'approve', 'approve', 'confirmed', ArticleStage::ClientReview, ArticleStage::Approved, $this->people['team_leader']->id],
                [$decision->inbox_message_id, $decision->article_id, $decision->category, $decision->confidence, $decision->classified_by, $decision->suggested_action, $decision->action, $decision->outcome, $decision->from_stage, $decision->to_stage, $decision->decided_by]);
            $this->assertNotNull($decision->decided_at);
            $this->assertStringContainsString("message #$message->id", ArticleTransition::query()->latest('id')->first()->note);
            $this->assertSame(1, ActivityLog::query()->where('action', 'inbox.decided')->count());
        });
        $this->getJson($this->url('inbox?to_decide=1'))->assertJsonCount(0, 'data');
        // Pressing twice changes nothing more.
        $this->postJson($this->url("inbox/$message->id/decide"), ['action' => 'approve', 'article_id' => $piece->id])->assertUnprocessable();
        $this->assertSame(1, $this->total(MessageDecision::class));
    }

    public function test_the_team_leader_can_choose_something_else(): void
    {
        $piece = $this->review();
        $message = $this->message('Looks great, approved.');
        $url = $this->url("inbox/$message->id/decide");
        $this->as('team_leader')->postJson($url, ['action' => 'changes', 'article_id' => $piece->id])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($url, ['action' => 'changes', 'article_id' => $piece->id, 'note' => 'They phoned about the title.'])->assertOk()->assertJsonPath('data.suggestion.decisions.0.outcome', 'modified');
        $this->assertSame('revisions', $this->stage($piece));
    }

    public function test_a_correction_keeps_the_first_label_in_the_record(): void
    {
        $piece = $this->review();
        $message = $this->message('Thanks for sending this.');
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/confirm"), ['category' => 'approval'])->assertOk()->assertJsonPath('data.suggestion.action', 'approve');
        $this->assertSame('client_review', $this->stage($piece), 'naming the category is not a decision');
        $this->postJson($this->url("inbox/$message->id/decide"), ['action' => 'approve', 'article_id' => $piece->id])->assertOk();
        DatabaseContext::forWorkspace($this->space, fn () => $this->assertSame([InboxCategory::Other, 'rules'], [MessageDecision::query()->sole()->category, MessageDecision::query()->sole()->classified_by]));
    }

    public function test_several_possible_pieces_have_to_be_chosen(): void
    {
        [$first, $second] = [$this->review('Selling a house'), $this->review('Buying a house')];
        $message = $this->message('Looks great, approved.');
        $this->assertSame(['approve', null], [$message->suggested_action, $message->suggested_article_id]);
        $this->assertStringContainsString('2 pieces could be meant', $message->suggestion_reason);
        $url = $this->url("inbox/$message->id/decide");
        $this->as('team_leader')->postJson($url, ['action' => 'approve'])->assertUnprocessable()->assertJsonValidationErrors('article_id');
        $this->assertSame(['client_review', 'client_review'], [$this->stage($first), $this->stage($second)]);

        $named = $this->message('Approved: Selling a house.');
        $this->assertSame($first->id, $named->suggested_article_id);

        // One message can decide about both, each on its own.
        $both = $this->message('I approve the first article, but not the second.');
        $this->assertSame([null, null], [$both->suggested_action, $both->suggested_article_id]);
        $url = $this->url("inbox/$both->id/decide");
        $this->postJson($url, ['action' => 'approve', 'article_id' => $first->id])->assertOk();
        $this->postJson($url, ['action' => 'changes', 'article_id' => $second->id, 'note' => 'Not approved'])->assertOk()->assertJsonCount(2, 'data.suggestion.decisions');
        $this->assertSame(['approved', 'revisions'], [$this->stage($first), $this->stage($second)]);
    }

    public function test_an_approval_of_an_older_version_asks_first(): void
    {
        $piece = $this->review();
        DatabaseContext::forWorkspace($this->space, fn () => $piece->transitions()->create(['workspace_id' => $this->space->id, 'from_stage' => 'tl_edit', 'to_stage' => 'client_review'])->forceFill(['created_at' => now()->addMinute()])->save());
        $message = $this->message('Looks great, approved.');
        $this->assertSame('clarify', $message->suggested_action);
        $this->assertStringContainsString('earlier version', $message->suggestion_reason);
    }

    public function test_a_piece_that_moved_meanwhile_is_not_decided_on_old_information(): void
    {
        $piece = $this->review();
        $message = $this->message('Please change the title.');
        DatabaseContext::forWorkspace($this->space, fn () => $piece->update(['stage' => 'approved', 'status' => 'approved']));
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/decide"), ['action' => 'changes', 'article_id' => $piece->id, 'stage' => 'client_review', 'note' => 'Title'])->assertUnprocessable();
        $this->assertSame('approved', $this->stage($piece));
        $this->assertSame(0, $this->total(MessageDecision::class));
    }

    public function test_asking_the_client_only_writes_an_email_for_approval(): void
    {
        $piece = $this->review();
        $message = $this->message('Please make some changes.');
        $url = $this->url("inbox/$message->id/decide");
        $this->as('team_leader')->postJson($url, ['action' => 'clarify'])->assertUnprocessable();
        $this->postJson($url, ['action' => 'clarify', 'note' => 'Which changes would you like?'])->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.suggestion.decisions.0.outcome', 'clarification');
        DatabaseContext::forWorkspace($this->space, fn () => $this->assertSame('waiting', OutboxMessage::query()->sole()->status->value));
        $this->assertSame('client_review', $this->stage($piece));
    }

    public function test_dismissing_and_closing_change_no_piece(): void
    {
        $piece = $this->review();
        [$first, $second] = [$this->message('Looks great, approved.'), $this->message('Approved!')];
        $this->as('team_leader')->postJson($this->url("inbox/$first->id/decide"), ['action' => 'dismiss'])->assertOk()->assertJsonPath('data.suggestion.status', 'dismissed');
        $this->postJson($this->url("inbox/$first->id/decide"), ['action' => 'approve', 'article_id' => $piece->id])->assertUnprocessable();
        $this->postJson($this->url("inbox/$second->id/close"))->assertOk();
        $this->assertSame(['client_review', 2], [$this->stage($piece), $this->total(MessageDecision::class)]);
    }

    public function test_only_people_responsible_for_the_client_can_decide(): void
    {
        $piece = $this->review();
        $message = $this->message('Looks great, approved.');
        $url = $this->url("inbox/$message->id/decide");
        $data = ['action' => 'approve', 'article_id' => $piece->id];
        $stranger = $this->member($this->space, UserRole::TeamLeader);
        $this->actingAs($stranger)->postJson($url, $data)->assertNotFound();
        foreach (['sales' => 404, 'writer' => 403, 'va' => 403, 'client' => 403] as $role => $status) {
            $this->as($role)->postJson($url, $data)->assertStatus($status);
        }
        $elsewhere = $this->member($this->other, UserRole::Admin);
        $this->actingAs($elsewhere)->postJson($url, $data)->assertForbidden();
        $foreign = Article::query()->create(['workspace_id' => $this->other->id, 'client_id' => $this->foreign->id, 'title' => 'Foreign', 'status' => 'review', 'stage' => 'client_review']);
        $this->as('team_leader')->postJson($url, ['action' => 'approve', 'article_id' => $foreign->id])->assertUnprocessable();
        DB::table('role_permissions')->where(['role' => 'team_leader', 'permission' => 'delivery.articles.approve'])->delete();
        $this->postJson($url, $data)->assertForbidden();
        $this->assertSame(['client_review', 0], [$this->stage($piece), $this->total(MessageDecision::class)]);
    }

    public function test_the_same_message_is_processed_once(): void
    {
        $this->review();
        $first = $this->message('Looks great, approved.', external: 'gmail-1');
        $this->assertSame($first->id, $this->message('Looks great, approved.', external: 'gmail-1')->id);
        app()->call([new TriageMessage($this->space->id, $first->id), 'handle']);
        $this->assertSame(1, $this->total(InboxMessage::class));
        $this->assertSame($first->updated_at->timestamp, $this->stored($first->id)->updated_at->timestamp);
    }

    public function test_claude_cannot_turn_a_conditional_message_into_an_approval(): void
    {
        $this->connectClaude();
        [$piece, $other] = [$this->review('Selling a house'), $this->review('Buying a house')];
        $answer = json_encode(['category' => 'approval', 'confidence' => 99, 'reply' => 'Great!', 'tone' => 90, 'action' => 'approve', 'piece' => 1, 'reason' => 'They like it.']);
        $this->fakeClaude(...array_fill(0, 6, $answer));
        foreach (['Approved once you update the introduction.', 'I approve the first article, but not the second.', 'This is not approved.', 'Please ignore my previous approval.', 'Looks good, but please change the title.'] as $body) {
            $message = $this->message($body);
            $this->assertNotSame('approve', $message->suggested_action, $body);
            $this->assertNotSame('approval', $message->category->value, $body);
            $this->assertTrue($message->needs_review, $body);
        }
        // Even a clear approval names no piece when two are possible; Claude's guess is only mentioned.
        $clear = $this->message('Approved.');
        $this->assertSame(['approve', null, 'ai'], [$clear->suggested_action, $clear->suggested_article_id, $clear->first_source]);
        $this->assertStringContainsString('Claude thinks it is', $clear->suggestion_reason);
        $this->assertSame(['client_review', 'client_review'], [$this->stage($piece), $this->stage($other)]);
    }

    public function test_claude_can_only_make_a_suggestion_more_careful(): void
    {
        $this->connectClaude();
        $this->review();
        $this->fakeClaude(json_encode(['category' => 'approval', 'confidence' => 90, 'reply' => '', 'tone' => 50, 'action' => 'clarify', 'piece' => 999, 'reason' => 'Sounds sarcastic.']));
        $message = $this->message('Oh great, approved I guess.');
        $this->assertSame('clarify', $message->suggested_action);
        $this->assertStringContainsString('Sounds sarcastic.', $message->suggestion_reason);
    }

    public function test_the_client_still_decides_directly_in_the_portal(): void
    {
        $piece = $this->review();
        $this->as('client')->postJson($this->url("portal/content/$piece->id/decision"), ['approve' => true])->assertOk();
        $this->assertSame('approved', $this->stage($piece));
        $this->assertSame(0, $this->total(MessageDecision::class));
    }

    public function test_the_database_keeps_a_decision_complete_and_single(): void
    {
        $piece = $this->review();
        $message = $this->message('Approved.');
        $row = ['workspace_id' => $this->space->id, 'inbox_message_id' => $message->id, 'article_id' => $piece->id, 'action' => 'approve', 'outcome' => 'confirmed', 'decided_at' => now()];
        $this->expectException(QueryException::class);
        DatabaseContext::forWorkspace($this->space, fn () => MessageDecision::query()->create($row));
    }

    public function test_leads_and_unknown_senders_get_no_suggestion(): void
    {
        $this->assertSame('lead_reply', TriageRules::classify('Approved', true)['category']->value);
        Queue::fake();
        $message = app(InboxService::class)->receive($this->space, ['channel' => 'email', 'from_name' => 'Stranger', 'from_address' => 'x@unknown.example', 'body' => 'Approved']);
        app(InboxService::class)->triage($message);
        $this->assertNull($this->stored($message->id)->suggestion_status);
        $this->as('admin')->postJson($this->url("inbox/$message->id/decide"), ['action' => 'approve'])->assertUnprocessable();
    }

    public function test_the_note_stops_saying_that_a_decision_is_needed(): void
    {
        $piece = $this->review();
        $message = $this->message('Approved, thank you.');
        $this->assertStringContainsString('Waiting for a decision', (string) $message->routing_note);
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/decide"), ['action' => 'approve', 'article_id' => $piece->id, 'stage' => 'client_review'])->assertSuccessful();
        $this->assertStringNotContainsString('Waiting for a decision', (string) $this->stored($message->id)->routing_note);
    }
}
