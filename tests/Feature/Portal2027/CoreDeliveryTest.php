<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Delivery\GenerateContent;
use App\Jobs\Delivery\ScoreArticle;
use App\Models\ContentCalendarEntry;
use App\Models\ContentGeneration;
use App\Models\KeywordPosition;
use App\Models\OutboxMessage;
use App\Models\Prompt;
use App\Models\TrackedKeyword;
use App\Services\Ai\AiService;
use App\Services\Ai\DefaultPrompts;
use App\Services\Delivery\ContentGenerator;
use App\Services\Delivery\PiecePerformance;
use App\Services\Messaging\OutboxService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** From keywords to a published piece that is followed. */
class CoreDeliveryTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    private const BRIEF = ['summary' => 'Explain the first steps.', 'audience' => 'Founders', 'tone' => 'Plain', 'outline' => "## What it costs\nFees", 'information_gain' => 'Route A: real fee ranges.', 'client_data' => 'What did ten clients pay?', 'links' => 'Court website'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Queue::fake([GenerateContent::class, ScoreArticle::class]);
    }

    /** Each answer replaces the one before it. */
    private function claude(string $answer): void
    {
        Http::swap(new Factory);
        $this->fakeClaude($answer);
    }

    private function runGenerations(): void
    {
        ContentGeneration::query()->where('status', 'queued')->get()->each(fn ($row) => $this->asSystem(fn () => (new GenerateContent($row->workspace_id, $row->id))->handle(app(ContentGenerator::class))));
    }

    private function asSystem(callable $work): mixed
    {
        return DatabaseContext::forWorkspace($this->space, $work);
    }

    private function entry(array $attributes = []): ContentCalendarEntry
    {
        return $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'What a lawyer costs', 'target_keyword' => 'lawyer cost', 'secondary_keywords' => ['legal fees'], 'status' => 'planned', 'content_type' => 'blog', 'due_date' => '2027-02-10', 'angle' => 'Use the fee survey', 'topic' => 'Fees', ...$attributes]);
    }

    private function keyword(string $keyword, array $attributes = [], ?int $position = null): TrackedKeyword
    {
        $row = TrackedKeyword::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'keyword' => $keyword, ...$attributes]);
        if ($position) {
            KeywordPosition::query()->create(['workspace_id' => $this->space->id, 'tracked_keyword_id' => $row->id, 'date' => now()->toDateString(), 'position' => $position, 'source' => 'import']);
        }

        return $row;
    }

    public function test_one_click_in_the_calendar_writes_a_brief_with_everything_that_is_known(): void
    {
        $entry = $this->entry();
        $url = $this->url("delivery/clients/{$this->account->id}/entries/$entry->id/brief");
        $this->as('team_leader')->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('ai');
        $this->assertNull($entry->refresh()->article_id, 'nothing starts when Claude cannot write');
        $this->connectClaude();
        $this->account->aiConfig()->create(['brand_tone' => 'Calm and precise']);
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->postJson($url)->assertNoAccess();
        }
        $id = $this->as('team_leader')->postJson($url)->assertStatus(202)->assertJsonPath('data.status', 'queued')->json('data.id');
        $this->postJson($url)->assertStatus(202)->assertJsonPath('data.id', $id);
        Queue::assertPushed(GenerateContent::class, 1);
        $this->claude(json_encode(self::BRIEF));
        $this->runGenerations();

        $article = $entry->refresh()->article;
        $this->assertEquals(self::BRIEF, $article->brief);
        $this->assertSame(['blog', 'lawyer cost', ['legal fees'], 'not_started'], [$article->content_type->value, $article->primary_keyword, $article->secondary_keywords, $article->stage->value]);
        $version = $article->briefVersions()->sole();
        $this->assertSame(['ai', app(AiService::class)->current('delivery.brief')->id], [$version->source, $version->prompt_version_id]);
        $this->getJson($this->url("delivery/generations/$id"))->assertOk()->assertJsonPath('data.status', 'done');
        $this->as('writer')->getJson($this->url("delivery/generations/$id"))->assertNotFound();
        Http::assertSent(function (Request $request) {
            $text = $request['messages'][0]['content'];
            foreach (['Calm and precise', 'Use the fee survey', 'legal fees', 'Topic: Fees', 'Blog'] as $part) {
                $this->assertStringContainsString($part, $text);
            }

            return str_contains($request['system'], 'INFORMATION GAIN');
        });
    }

    public function test_a_brief_is_replaced_only_when_confirmed_and_every_state_is_kept(): void
    {
        $this->connectClaude();
        $piece = $this->piece(['stage' => 'not_started', 'brief' => ['summary' => 'Mine']]);
        $url = $this->url("delivery/articles/$piece->id");
        $this->as('team_leader')->postJson("$url/generate/brief")->assertUnprocessable()->assertJsonValidationErrors('replace');
        $this->postJson("$url/generate/brief", ['replace' => true])->assertStatus(202);
        $this->claude(json_encode(self::BRIEF));
        $this->runGenerations();
        $this->assertEquals(self::BRIEF, $piece->refresh()->brief);
        $versions = $this->getJson($url)->assertOk()->json('data.brief_versions');
        $this->assertSame([[2, 'ai'], [1, 'person']], array_map(fn ($row) => [$row['version'], $row['source']], $versions));
        $this->as('writer')->postJson("$url/brief-versions/{$versions[1]['id']}/restore")->assertForbidden();
        $this->as('team_leader')->postJson("$url/brief-versions/{$versions[1]['id']}/restore")->assertOk()->assertJsonPath('data.brief.summary', 'Mine')->assertJsonCount(3, 'data.brief_versions');
        $other = $this->piece(['title' => 'Other', 'brief' => ['summary' => 'x']]);
        $this->postJson($this->url("delivery/articles/$other->id/brief-versions/{$versions[1]['id']}/restore"))->assertNotFound();

        // Somebody writes a brief while Claude is busy.
        $race = $this->piece(['title' => 'Race', 'stage' => 'not_started']);
        $this->postJson($this->url("delivery/articles/$race->id/generate/brief"))->assertStatus(202);
        $this->patchJson($this->url("delivery/articles/$race->id/brief"), ['brief' => ['summary' => 'Written by hand']])->assertOk();
        $this->claude(json_encode(self::BRIEF));
        $this->runGenerations();
        $this->assertSame('Written by hand', $race->refresh()->brief['summary']);
        $this->assertSame('failed', ContentGeneration::query()->whereBelongsTo($race, 'article')->sole()->status);
    }

    public function test_the_questions_for_the_client_wait_for_the_team_leader(): void
    {
        $piece = $this->piece(['brief' => self::BRIEF]);
        $url = $this->url("delivery/articles/$piece->id/ask-client");
        $this->as('writer')->postJson($url, ['questions' => 'What did they pay?'])->assertForbidden();
        $this->as('admin')->postJson($url, ['questions' => 'What did they pay?'])->assertOk();
        $email = OutboxMessage::query()->sole();
        $this->assertSame(['waiting', 'kim@acorn.example'], [$email->status->value, $email->to]);
        $this->assertStringContainsString('What did they pay?', $email->body);
    }

    public function test_a_draft_goes_straight_into_the_editor_from_an_approved_brief(): void
    {
        $this->connectClaude();
        $piece = $this->piece(['stage' => 'not_started', 'content_body' => null, 'word_count' => 0, 'brief' => self::BRIEF]);
        $url = $this->url("delivery/articles/$piece->id");
        $this->as('team_leader')->postJson("$url/generate/draft")->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->postJson("$url/actions/brief_ready")->assertOk();
        $this->as('va')->postJson("$url/generate/draft")->assertNoAccess();
        $this->as('writer')->postJson("$url/generate/draft")->assertStatus(202);
        $this->claude("# How to choose a lawyer\n\nFirst part.\n\n#### Small\n* one\n* two");
        $this->runGenerations();
        $piece->refresh();
        $this->assertSame("First part.\n### Small\n- one\n- two", $piece->content_body);
        $this->assertSame(['writing', 5], [$piece->stage->value, $piece->word_count]);
        $this->assertSame('ai_draft', $piece->versions()->sole()->reason);
        Http::assertSent(fn (Request $request) => str_contains($request['system'], 'senior content writer') && str_contains($request['messages'][0]['content'], 'Route A: real fee ranges.'));
    }

    public function test_a_draft_never_replaces_what_a_writer_wrote(): void
    {
        $this->connectClaude();
        $piece = $this->piece(['brief' => self::BRIEF]);
        $url = $this->url("delivery/articles/$piece->id");
        $this->as('writer')->postJson("$url/generate/draft")->assertUnprocessable()->assertJsonValidationErrors('replace');
        $id = $this->postJson("$url/generate/draft", ['replace' => true])->assertStatus(202)->json('data.id');
        // The writer keeps typing. The confirmation was for the text as it was.
        $this->putJson($url, ['title' => $piece->title, 'body' => 'My own new text', 'revision' => $piece->revision])->assertOk();
        $this->claude('From Claude.');
        $this->runGenerations();
        $this->assertSame('My own new text', $piece->refresh()->content_body);
        $this->getJson($this->url("delivery/generations/$id"))->assertJsonPath('data.result.placed', false)->assertJsonPath('data.result.text', 'From Claude.');

        $this->postJson("$url/generate/draft", ['replace' => true])->assertStatus(202);
        $this->claude('From Claude.');
        $this->runGenerations();
        $this->assertSame('From Claude.', $piece->refresh()->content_body);
        $this->assertContains('My own new text', $piece->versions()->pluck('body')->all(), 'the replaced text stays in the history');
        // Text being reviewed is locked for everybody, also for Claude.
        $locked = $this->piece(['title' => 'Locked', 'stage' => 'client_review', 'brief' => self::BRIEF]);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$locked->id/generate/draft"), ['replace' => true])->assertForbidden();
    }

    public function test_a_failed_or_lost_run_changes_nothing_and_can_be_repeated(): void
    {
        $this->connectClaude();
        $piece = $this->piece(['stage' => 'not_started']);
        $url = $this->url("delivery/articles/$piece->id/generate/brief");
        $id = $this->as('team_leader')->postJson($url)->assertStatus(202)->json('data.id');
        Http::swap(new Factory);
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'x']], 529)]);
        $this->runGenerations();
        $this->getJson($this->url("delivery/generations/$id"))->assertJsonPath('data.status', 'failed');
        $this->assertNull($piece->refresh()->brief);
        $second = $this->postJson($url)->assertStatus(202)->json('data.id');
        $this->assertNotSame($id, $second);
        DB::table('content_generations')->where('id', $second)->update(['updated_at' => now()->subHour()]);
        $this->getJson($this->url("delivery/generations/$second"))->assertJsonPath('data.status', 'failed');
        // Someone who lost access in the meantime no longer changes anything.
        $third = $this->postJson($url)->assertStatus(202)->json('data.id');
        $this->people['team_leader']->clientAccess()->detach($this->account->id);
        $this->claude(json_encode(self::BRIEF));
        try {
            $this->runGenerations();
        } catch (HttpException) {
            $this->asSystem(fn () => (new GenerateContent($this->space->id, $third))->failed(null));
        }
        $this->assertNull($piece->refresh()->brief);
        $this->assertSame('failed', ContentGeneration::query()->findOrFail($third)->status);
    }

    private function assertFullMonthIsNotPlanned(string $url): void
    {
        $entry = $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'Already agreed', 'status' => 'planned', 'content_type' => 'blog', 'due_date' => '2027-02-10']);
        $this->as('team_leader')->postJson($url, ['months' => 1, 'pieces' => 1])->assertUnprocessable()->assertJsonValidationErrors('pieces');
        $this->assertDatabaseMissing('content_generations', ['kind' => 'plan', 'client_id' => $this->account->id]);
        $entry->delete();
    }

    public function test_claude_plans_a_calendar_that_a_person_edits_and_accepts(): void
    {
        $this->travelTo('2027-01-15 02:00:00');
        $url = $this->url("delivery/clients/{$this->account->id}/plan");
        $this->connectClaude();
        // A month that is already full is not sent to Claude.
        $this->assertFullMonthIsNotPlanned($url);
        $this->as('team_leader')->postJson($url, ['months' => 1])->assertUnprocessable()->assertJsonValidationErrors('client');
        $this->keyword('lawyer cost', ['volume' => 900], 12);
        $this->keyword('legal fees', ['volume' => 300]);
        $this->keyword('find a lawyer', ['volume' => 500]);
        $this->account->contentPillars()->create(['workspace_id' => $this->space->id, 'name' => 'Money', 'active' => true]);
        $kept = $this->entry(['title' => 'Stays', 'target_keyword' => 'something else', 'notes' => 'mine', 'due_date' => '2027-02-03']);
        foreach (['writer', 'sales', 'va', 'client'] as $role) {
            $this->as($role)->postJson($url, ['months' => 1])->assertNoAccess();
        }
        $id = $this->as('team_leader')->postJson($url, ['months' => 2, 'pieces' => 3])->assertStatus(202)->json('data.id');
        $piece = fn (string $keyword, array $more = []) => ['title' => "About $keyword", 'keyword' => $keyword, 'secondary_keywords' => ['legal fees', 'invented words'], 'topic' => 'Fees', 'pillar' => 'money', 'intent' => 'commercial', 'content_type' => 'landing_page', 'month' => 1, 'why' => 'Close to the top', 'angle' => 'Survey', ...$more];
        $this->claude(json_encode(['summary' => 'Fees first.', 'pieces' => [$piece('Lawyer cost'), $piece('made up keyword'), $piece('find a lawyer', ['month' => 2, 'pillar' => 'Choosing']), $piece('legal fees', ['month' => 9])]]));
        $this->runGenerations();
        $plan = $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'done')->json('data.result');
        $this->assertSame([['lawyer cost', 'Money', false], ['find a lawyer', 'Choosing', true]], array_map(fn ($row) => [$row['keyword'], $row['pillar'], $row['new_pillar']], $plan['pieces']));
        $this->assertSame(['legal fees'], $plan['pieces'][0]['secondary_keywords']);
        $this->assertStringStartsWith('2027-02', $plan['pieces'][0]['due']);
        $this->assertStringStartsWith('2027-03', $plan['pieces'][1]['due']);
        $this->assertSame(1, $this->account->calendarEntries()->count(), 'nothing is saved before it is accepted');

        $plan['pieces'][0]['title'] = 'Changed by a person';
        $this->as('writer')->postJson("$url/accept", ['replace' => true, 'pieces' => $plan['pieces']])->assertNoAccess();
        $this->as('team_leader')->postJson("$url/accept", ['replace' => true, 'pieces' => [[...$plan['pieces'][0], 'content_type' => 'nonsense']]])->assertUnprocessable();
        $this->postJson("$url/accept", ['generation_id' => $id, 'replace' => true, 'pieces' => $plan['pieces']])->assertOk()->assertJsonPath('data.added', 2);
        $entry = $this->account->calendarEntries()->where('title', 'Changed by a person')->sole();
        $this->assertSame(['landing_page', 'commercial', 'Money', 'Survey', 'Fees', 'ai'], [$entry->content_type->value, $entry->search_intent->value, $entry->pillar->name, $entry->angle, $entry->topic, $entry->source]);
        $this->assertSame('Fees', TrackedKeyword::query()->where('keyword', 'lawyer cost')->value('cluster'));
        $this->assertTrue($this->account->contentPillars()->where('name', 'Choosing')->exists());
        $this->assertModelExists($kept);
        // Accepting twice adds nothing twice.
        $this->postJson("$url/accept", ['replace' => false, 'pieces' => $plan['pieces']])->assertOk()->assertJsonPath('data.added', 0);
        $foreign = $this->keywordOfOther();
        $this->getJson($this->url("delivery/clients/{$this->foreign->id}/plan"))->assertNotFound();
        $this->assertModelExists($foreign);
    }

    private function keywordOfOther(): TrackedKeyword
    {
        return TrackedKeyword::query()->create(['workspace_id' => $this->other->id, 'client_id' => $this->foreign->id, 'keyword' => 'secret keyword']);
    }

    public function test_a_score_keeps_boughs_framework_the_reasons_and_the_exact_prompt(): void
    {
        $this->connectClaude();
        $answer = ['structure' => 18, 'grammar' => 17, 'eeat' => 12, 'uniqueness' => 11, 'brief' => 16, 'justifications' => ['structure' => 'Clear', 'grammar' => 'Clean', 'eeat' => 'No sources', 'uniqueness' => 'Generic', 'brief' => 'Close'], 'key_issues' => 'Weak sources', 'updates' => ['Add a source to the first claim'], 'workload' => 'Medium, 40 minutes', 'went_well' => ['Good flow'], 'improve' => ['Cite primary sources'], 'notes' => 'Find sources first.'];
        $this->claude(json_encode($answer));
        $piece = $this->piece(['stage' => 'ai_check']);
        $this->asSystem(fn () => app()->call([new ScoreArticle($this->space->id, $piece->id, $piece->revision), 'handle']));
        $first = app(AiService::class)->current('delivery.score');
        $score = $piece->scores()->sole();
        $this->assertSame([74, 'Tier 3', $first->id, 'No sources'], [$score->overall_score, $score->tier, $score->prompt_version_id, $score->details['justifications']['eeat']]);
        $this->assertStringContainsString("Areas for improvement:\n- Cite primary sources", $score->feedback);
        Http::assertSent(fn (Request $request) => str_contains($request['system'], 'Senior Editor and Quality Assurance Lead') && str_contains($request['system'], '11 - 15 (Good)') && str_contains($request['system'], 'Avg. 90 - 100'));

        $url = $this->url("delivery/articles/$piece->id");
        $shown = $this->as('team_leader')->getJson($url)->json('data.scores.0');
        $this->assertSame('Weak sources', $shown['details']['key_issues']);
        $this->assertStringContainsString('version 1', $shown['prompt']);
        $this->assertStringContainsString('Single Article Issue', $shown['action']);
        $writer = $this->as('writer')->getJson($url)->content();
        $this->assertStringNotContainsString('Weak sources', $writer);
        $this->assertStringContainsString('Cite primary sources', $writer);

        // A changed prompt is a new version; the old score still names the old one.
        app(AiService::class)->saveVersion($this->people['owner'], Prompt::query()->where('key', 'delivery.score')->sole(), ['system' => 'Our own words', 'template' => '{{body}}']);
        $this->as('writer')->postJson("$url/ai-score")->assertForbidden();
        $this->as('team_leader')->postJson("$url/ai-score")->assertStatus(202);
        $this->claude(json_encode($answer));
        $this->asSystem(fn () => app()->call([new ScoreArticle($this->space->id, $piece->id, $piece->revision, true), 'handle']));
        $this->assertSame([$first->id, app(AiService::class)->current('delivery.score')->id], $piece->scores()->orderBy('id')->pluck('prompt_version_id')->all());
        $this->assertSame('tl_edit', $piece->refresh()->stage->value);
        $this->postJson("$url/actions/send_to_client")->assertUnprocessable()->assertJsonValidationErrors('score');
        $this->assertSame('Our own words', app(AiService::class)->current('delivery.score')->system, 'a customised prompt is never replaced');
    }

    public function test_new_standard_text_replaces_only_untouched_prompts(): void
    {
        $prompt = app(AiService::class)->find('delivery.draft');
        $prompt->currentVersion->update(['system' => 'An older standard text']);
        $this->assertSame([2, DefaultPrompts::all()['delivery.draft']['system']], [($now = app(AiService::class)->current('delivery.draft'))->version, $now->system]);
        $now->update(['system' => 'Older again']);
        $this->assertSame(3, app(AiService::class)->current('delivery.draft')->version);
        $mine = app(AiService::class)->saveVersion($this->people['owner'], $prompt->refresh(), ['system' => 'Ours', 'template' => 'x']);
        $mine->update(['created_by' => null]);
        $this->assertSame('Ours', app(AiService::class)->current('delivery.draft')->system, 'also when its author has left');
    }

    public function test_the_team_leader_hears_when_a_client_cannot_be_emailed(): void
    {
        $this->account->contacts()->update(['email' => null]);
        $piece = $this->piece(['stage' => 'approved', 'client_approved_at' => now()]);
        $this->as('va')->postJson($this->url("delivery/articles/$piece->id/actions/publish"), ['published_url' => 'https://acorn.example/x'])->assertOk();
        $this->assertDatabaseMissing('outbox_messages', ['article_id' => $piece->id]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->people['team_leader']->id, 'event' => 'piece.no_contact']);
    }

    public function test_publishing_starts_tracking_and_results_belong_to_the_piece(): void
    {
        $this->travelTo('2027-03-01 02:00:00');
        $piece = $this->piece(['stage' => 'approved', 'client_approved_at' => now(), 'primary_keyword' => 'Lawyer Cost', 'secondary_keywords' => ['legal fees']]);
        $ranks = $this->keyword('legal fees', ['url' => 'https://acorn.example/old']);
        $this->as('va')->postJson($this->url("delivery/articles/$piece->id/actions/publish"), ['published_url' => 'https://acorn.example/blog/cost/'])->assertOk();
        $this->assertNotNull($piece->refresh()->tracking_started_at);
        $this->assertEquals(['lawyer cost' => 'https://acorn.example/blog/cost/', 'legal fees' => 'https://acorn.example/old'], $this->account->trackedKeywords()->pluck('url', 'keyword')->sortKeysDesc()->all());
        $email = $this->asSystem(fn () => OutboxMessage::query()->sole());
        $this->assertSame('waiting', $email->status->value);
        $this->assertStringContainsString('https://acorn.example/blog/cost/', $email->body);
        $results = fn () => app(PiecePerformance::class)->forPieces(collect([$piece->fresh()]))[$piece->id];
        $this->assertNull($results()['clicks'], 'nothing measured is not zero');

        $row = fn (string $date, string $page, array $figures) => DB::table('page_metrics')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => $date, 'page' => $page, 'created_at' => now(), 'updated_at' => now(), ...$figures]);
        $row('2027-02-20', '/blog/cost', ['clicks' => 99, 'impressions' => 99]);
        $row('2027-03-02', '/blog/cost', ['clicks' => 5, 'impressions' => 100, 'position' => 8]);
        $row('2027-03-03', '/blog/cost/', ['sessions' => 7, 'conversions' => 1]);
        $row('2027-03-03', '/blog/cost-other', ['clicks' => 50]);
        KeywordPosition::query()->create(['workspace_id' => $this->space->id, 'tracked_keyword_id' => $ranks->id, 'date' => '2027-03-03', 'position' => 6, 'source' => 'import']);
        $this->travelTo('2027-03-10 02:00:00');
        $this->assertSame([5, 100, 7, 1, 6, 1], array_values(array_intersect_key($results(), array_flip(['clicks', 'impressions', 'sessions', 'enquiries', 'best_position', 'keywords']))));
        foreach (['team_leader', 'writer', 'admin'] as $role) {
            $this->as($role)->getJson($this->url("delivery/articles/$piece->id"))->assertJsonPath('data.results.clicks', 5);
        }
        $this->as('writer')->getJson($this->url('delivery/mine'))->assertJsonPath('data.0.results.enquiries', 1);
        $this->as('client')->getJson($this->url('portal/content'))->assertOk()->assertJsonPath('data.0.results.clicks', 5);
    }

    public function test_an_approved_piece_is_delivered_the_way_the_client_wants(): void
    {
        $approved = fn (string $title) => $this->piece(['title' => $title, 'stage' => 'approved', 'client_approved_at' => now(), 'content_body' => "## Part\n**Bold** text"]);
        $deliver = fn ($piece, string $method) => $this->postJson($this->url("delivery/articles/$piece->id/deliver"), ['method' => $method]);
        $word = $approved('Word piece');
        $this->as('writer');
        $deliver($word, 'Email')->assertForbidden();
        $this->as('team_leader');
        $deliver($word, 'Pigeon')->assertUnprocessable();
        $deliver($word, 'Google Doc')->assertUnprocessable()->assertJsonValidationErrors('method');
        $this->assertSame('approved', $word->refresh()->stage->value);
        // The piece is delivered when its email has left, not when it is written.
        $deliver($word, 'Word document')->assertOk()->assertJsonPath('data.stage', 'approved')->assertJsonPath('data.delivery_method', 'Word document');
        $email = OutboxMessage::query()->sole();
        $this->assertSame(['waiting', 1], [$email->status->value, count($email->document_ids)]);
        $this->assertFalse($this->account->documents()->sole()->visible_to_client);
        $deliver($word, 'Email')->assertUnprocessable()->assertJsonValidationErrors('method');
        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'array']);
        $this->postJson($this->url("outbox/$email->id/approve"), ['send' => true, 'content_hash' => app(OutboxService::class)->hash($email)])->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame('delivered', $word->refresh()->stage->value);
        $this->assertNotNull($word->delivered_at);
        $deliver($word, 'Email')->assertUnprocessable();

        $deliver($approved('Email piece'), 'Email')->assertOk();
        $this->assertStringContainsString("Part\nBold text", OutboxMessage::query()->latest('id')->first()->body);
        $upload = $approved('Upload piece');
        $deliver($upload, 'VA upload to WordPress')->assertOk()->assertJsonPath('data.stage', 'approved');
        $this->as('va')->getJson($this->url('delivery/uploads'))->assertOk()->assertJsonPath('data.waiting.0.method', 'VA upload to WordPress');
        $deliver($this->piece(['title' => 'Not approved']), 'Email')->assertForbidden();
    }

    public function test_every_piece_in_delivery_has_a_place_in_the_calendar(): void
    {
        $piece = $this->piece(['stage' => null, 'due_date' => '2027-02-01', 'primary_keyword' => 'x']);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/start"))->assertOk();
        $entry = $this->account->calendarEntries()->sole();
        $this->assertSame([$piece->id, '2027-02-01', 'delivery'], [$entry->article_id, $entry->due_date->toDateString(), $entry->source]);
    }
}
