<?php

namespace Tests\Feature\Portal2027;

use App\Enums\ArticleStage;
use App\Models\Article;
use App\Models\ArticleCollaboration;
use App\Services\Delivery\DeliveryWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** What the collaboration server is told. The live part is tested in a browser; see docs/collaborative-editing.md. */
class CollaborationTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const SECRET = 'a-secret-for-tests-with-enough-letters';

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['portal.collaboration' => ['url' => 'wss://live.example/collaboration', 'secret' => self::SECRET]]);
        $this->article = $this->piece(['stage' => ArticleStage::Writing, 'content_body' => 'First text', 'assigned_writer_id' => $this->people['writer']->id])->refresh();
    }

    private function ticket(string $role): string
    {
        return $this->as($role)->postJson($this->url("delivery/articles/{$this->article->id}/ticket"))->assertOk()->json('data.ticket');
    }

    /** As the collaboration server: the secret and no signed-in person. */
    private function server(string $step, array $data, ?string $secret = self::SECRET): TestResponse
    {
        Auth::forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer $secret"])->postJson("/collaboration/$step", $data);
    }

    private function join(string $ticket, ?string $document = null): TestResponse
    {
        return $this->server('open', ['ticket' => $ticket, 'document' => $document ?? "piece.{$this->article->id}"]);
    }

    private function save(array $tickets, string $body, ?int $revision = null): TestResponse
    {
        return $this->server('store', ['tickets' => $tickets, 'title' => $this->article->title, 'body' => $body, 'revision' => $revision ?? $this->article->refresh()->revision, 'state' => 'c3RhdGU=']);
    }

    public function test_the_editor_learns_about_the_server_only_when_it_is_configured(): void
    {
        $show = fn () => $this->as('writer')->getJson($this->url("delivery/articles/{$this->article->id}"))->assertOk()->assertDontSee(self::SECRET);
        $show()->assertJsonPath('data.collaboration', ['url' => 'wss://live.example/collaboration', 'document' => "piece.{$this->article->id}"]);
        config(['portal.collaboration.secret' => 'short']);
        $show()->assertJsonPath('data.collaboration', null);
        $this->postJson($this->url("delivery/articles/{$this->article->id}/ticket"))->assertNotFound();
        $this->server('open', ['ticket' => 'x', 'document' => 'y'], 'short')->assertNotFound();
    }

    #[DataProvider('steps')]
    public function test_only_the_collaboration_server_may_call(string $step): void
    {
        $this->server($step, [], 'wrong')->assertNotFound();
        $this->server($step, [], '')->assertNotFound();
        $this->server($step, [])->assertUnprocessable();
    }

    public static function steps(): array
    {
        return [['open'], ['seed'], ['check'], ['store']];
    }

    public function test_the_ticket_gives_exactly_the_rights_of_the_person(): void
    {
        $this->join($this->ticket('writer'))->assertOk()->assertJson(['user' => ['id' => $this->people['writer']->id, 'name' => $this->people['writer']->name], 'edit' => true, 'body' => 'First text', 'state' => null]);
        $this->join($this->ticket('team_leader'))->assertOk()->assertJsonPath('edit', true);
        foreach (['sales', 'client'] as $role) {
            $status = $this->as($role)->postJson($this->url("delivery/articles/{$this->article->id}/ticket"))->status();
            $this->assertContains($status, [403, 404], $role);
        }
        $this->article->forceFill(['stage' => ArticleStage::TlEdit])->save();
        $this->join($this->ticket('writer'))->assertOk()->assertJsonPath('edit', false);
        $this->join($this->ticket('team_leader'))->assertOk()->assertJsonPath('edit', true);
        $this->article->forceFill(['stage' => ArticleStage::Approved])->save();
        $this->join($this->ticket('admin'))->assertOk()->assertJsonPath('edit', false);
    }

    public function test_a_ticket_opens_one_piece_for_one_minute(): void
    {
        $other = $this->piece(['stage' => ArticleStage::Writing]);
        $ticket = $this->ticket('writer');
        $this->join($ticket, "piece.$other->id")->assertForbidden();
        $this->join('made-up')->assertForbidden();
        $this->join(Crypt::encryptString('[]'))->assertForbidden();
        $this->travel(2)->minutes();
        $this->join($ticket)->assertForbidden();
        // Someone who is already in stays in.
        $this->server('check', ['tickets' => [$ticket], 'revision' => $this->article->revision])->assertOk()->assertJsonPath('access.0', ['view' => true, 'edit' => true])->assertJsonPath('text', null);
    }

    #[DataProvider('endings')]
    public function test_losing_access_ends_the_session_and_the_right_to_save(string $how): void
    {
        $ticket = $this->ticket('writer');
        $writer = $this->people['writer'];
        match ($how) {
            'client' => $writer->clientAccess()->detach($this->account->id),
            'membership' => $writer->memberships()->update(['is_active' => false]),
            'account' => $writer->forceFill(['is_active' => false])->save(),
            'password' => $writer->forceFill(['password' => 'something-new'])->save(),
            'sign out' => Session::getHandler()->destroy(json_decode(Crypt::decryptString($ticket), true)['session']),
            'reassigned' => $this->article->forceFill(['assigned_writer_id' => $this->people['team_leader']->id])->save(),
            'workspace' => $this->space->forceFill(['is_active' => false])->save(),
        };
        $this->server('check', ['tickets' => [$ticket], 'revision' => 0])->assertOk()->assertJsonPath('access.0', ['view' => false, 'edit' => false])->assertJsonPath('text', null)->assertDontSee('First text');
        $this->join($ticket)->assertForbidden()->assertDontSee('First text');
        $this->save([$ticket], 'Too late')->assertOk()->assertExactJson(['status' => 'refused', 'text' => null]);
        $this->assertSame('First text', $this->article->refresh()->content_body);
    }

    public static function endings(): array
    {
        return array_map(fn (string $how) => [$how], ['client' => 'client', 'membership' => 'membership', 'account' => 'account', 'password' => 'password', 'sign out' => 'sign out', 'reassigned' => 'reassigned', 'workspace' => 'workspace']);
    }

    public function test_the_shared_text_is_saved_with_its_history(): void
    {
        [$writer, $lead] = [$this->ticket('writer'), $this->ticket('team_leader')];
        $this->save([$writer], 'Second text here')->assertOk()->assertJson(['status' => 'saved', 'stage' => 'writing', 'words' => 3]);
        $this->save([$lead], 'Third text')->assertJsonPath('status', 'saved');
        $this->save([$writer], 'Fourth text')->assertJsonPath('status', 'saved');
        $this->assertSame('Fourth text', $this->article->refresh()->content_body);
        $this->assertSame(['First text'], $this->article->versions()->pluck('body')->all(), 'Taking turns must not fill the history.');
        $this->assertSame($this->article->revision, ArticleCollaboration::query()->sole()->revision);
        $this->travel(11)->minutes();
        $this->save([$lead], 'Fifth text')->assertJsonPath('status', 'saved');
        $this->assertSame(2, $this->article->versions()->count());
    }

    public function test_only_someone_who_may_still_edit_can_save_for_the_group(): void
    {
        [$writer, $lead] = [$this->ticket('writer'), $this->ticket('team_leader')];
        $this->article->forceFill(['stage' => ArticleStage::TlEdit])->save();
        $this->save([$writer], 'Not allowed')->assertOk()->assertJsonPath('status', 'refused')->assertJsonPath('text.body', 'First text');
        $this->save([$writer, $lead], 'Allowed')->assertJsonPath('status', 'saved');
        $this->article->forceFill(['stage' => ArticleStage::ClientReview])->save();
        $this->save([$writer, $lead, $this->ticket('admin')], 'Not allowed')->assertJsonPath('status', 'refused');
        $this->assertSame('Allowed', $this->article->refresh()->content_body);
    }

    public function test_a_change_from_elsewhere_wins_and_the_typing_is_kept(): void
    {
        $ticket = $this->ticket('writer');
        $old = $this->article->revision;
        app(DeliveryWorkflowService::class)->saveDraft($this->people['team_leader'], $this->article, 'New title', 'From elsewhere', $old);
        $this->server('check', ['tickets' => [$ticket], 'revision' => $old])->assertJsonPath('text.body', 'From elsewhere')->assertJsonPath('text.title', 'New title');
        $this->save([$ticket], 'Typed meanwhile', $old)->assertOk()->assertJsonPath('status', 'changed')->assertJsonPath('text.body', 'From elsewhere')->assertJsonPath('text.revision', $this->article->refresh()->revision);
        $this->assertSame('From elsewhere', $this->article->content_body);
        $this->assertSame('Typed meanwhile', $this->article->versions()->where('reason', 'unsaved')->sole()->body);
    }

    public function test_the_first_state_is_kept_once_and_never_shown(): void
    {
        $ticket = $this->ticket('writer');
        $this->server('seed', ['ticket' => $ticket, 'state' => 'Zmlyc3Q=', 'revision' => $this->article->revision])->assertOk()->assertExactJson(['state' => 'Zmlyc3Q=']);
        $this->server('seed', ['ticket' => $this->ticket('team_leader'), 'state' => 'c2Vjb25k', 'revision' => $this->article->revision])->assertExactJson(['state' => 'Zmlyc3Q=']);
        $this->server('seed', ['ticket' => 'made-up', 'state' => 'eA==', 'revision' => 0])->assertForbidden();
        $this->join($ticket)->assertJsonPath('state', 'Zmlyc3Q=');
        $this->as('writer')->getJson($this->url("delivery/articles/{$this->article->id}"))->assertDontSee('Zmlyc3Q=');
    }

    public function test_marks_are_not_counted_as_words(): void
    {
        $this->assertSame(7, DeliveryWorkflowService::words("## Two words\n- **three** more words\n1. [one](https://a.example) and"));
        $this->assertSame(5, DeliveryWorkflowService::words('Plain text with - signs'));
    }
}
