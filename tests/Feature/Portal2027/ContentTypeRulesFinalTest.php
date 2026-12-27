<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Delivery\ScoreArticle;
use App\Models\Article;
use App\Models\ArticleTransition;
use App\Services\Content\ContentTypeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

class ContentTypeRulesFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Queue::fake([ScoreArticle::class]);
    }

    private function rules(string $key, array $rules, array $data = []): TestResponse
    {
        return $this->as('admin')->putJson($this->url("delivery/content-types/$key"), ['name' => ucfirst($key), 'is_active' => true, 'rules' => $rules, ...$data]);
    }

    private function act(Article $piece, string $action, array $data = []): TestResponse
    {
        return $this->postJson($this->url("delivery/articles/$piece->id/actions/$action"), $data);
    }

    private function draft(array $attributes = []): Article
    {
        return $this->piece(['stage' => null, 'content_type' => 'video', 'content_body' => null, 'word_count' => 0, ...$attributes]);
    }

    private function score(Article $piece): TestResponse
    {
        $names = array_column($this->getJson($this->url("delivery/articles/$piece->id"))->json('data.score_categories'), 'value');

        return $this->postJson($this->url("delivery/articles/$piece->id/score"), ['categories' => array_fill_keys($names, 18)]);
    }

    public function test_a_type_is_set_up_without_code_and_wrong_values_are_refused(): void
    {
        $rules = ['required_brief' => ['summary', 'audience', 'due_date'], 'brief_template' => ['outline' => 'Hook, body, close', 'tone' => null], 'article_template' => "## Hook\n\n## Shots", 'quality_prompt' => 'Check the length.', 'checklist' => ['  Sound is clear ', 'Sound is clear', 'Logo is shown'], 'ai_check' => false, 'client_review' => true, 'va_upload' => false, 'delivery_methods' => ['Email'], 'publish_needs' => ['meta_title']];
        $row = collect($this->rules('video', $rules, ['description' => 'Short films'])->assertOk()->json('data'))->firstWhere('value', 'video');
        $this->assertSame('Short films', $row['description']);
        $this->assertSame(['Sound is clear', 'Logo is shown'], $row['rules']['checklist']);
        $this->assertSame(['outline' => 'Hook, body, close'], $row['rules']['brief_template']);
        $this->assertFalse($row['rules']['ai_check']);
        // One part of the rules can be saved without losing the others.
        $row = collect($this->rules('video', ['ai_check' => true])->json('data'))->firstWhere('value', 'video');
        $this->assertTrue($row['rules']['ai_check']);
        $this->assertSame(['Email'], $row['rules']['delivery_methods']);

        foreach ([['required_brief' => ['price']], ['delivery_methods' => ['Fax']], ['publish_needs' => ['margin']], ['team_leader_release' => false], ['checklist' => array_fill(0, 21, 'x')], ['brief_template' => ['other' => 'x']]] as $wrong) {
            $this->rules('video', $wrong)->assertUnprocessable();
        }
        foreach (['sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->putJson($this->url('delivery/content-types/video'), ['name' => 'Video', 'is_active' => true, 'rules' => ['client_review' => false]])->assertForbidden();
        }
    }

    public function test_the_three_points_are_named_as_missing_and_never_block(): void
    {
        $types = collect($this->as('admin')->getJson($this->url('delivery/content-types'))->json('data'))->keyBy('value');
        foreach (['social', 'video', 'podcast', 'webcast', 'email'] as $type) {
            $this->assertTrue($types[$type]['points_missing'], $type);
            $this->assertSame([], $types[$type]['rules']['checklist']);
        }
        $this->assertFalse($types['article']['points_missing']);
        $piece = $this->piece(['content_type' => 'video', 'stage' => 'tl_edit']);
        $this->as('team_leader')->getJson($this->url("delivery/articles/$piece->id"))->assertJsonPath('data.review.missing', true)->assertJsonPath('data.review.can_tick', false);
        $this->score($piece)->assertOk();
        $this->act($piece, 'send_to_client')->assertOk()->assertJsonPath('data.stage', 'client_review');
    }

    public function test_a_piece_keeps_the_rules_it_was_started_with(): void
    {
        $this->rules('video', ['required_brief' => ['audience'], 'brief_template' => ['outline' => 'Hook, body, close'], 'article_template' => '## Hook']);
        $piece = $this->draft();
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/start"))->assertOk()->assertJsonPath('data.brief.outline', 'Hook, body, close')->assertJsonPath('data.has_template', true);
        $this->rules('video', ['required_brief' => [], 'brief_template' => [], 'article_template' => null]);

        // A starting text nobody touched is not a brief.
        $this->as('team_leader');
        $this->act($piece, 'brief_ready')->assertJsonValidationErrors('brief');
        $this->patchJson($this->url("delivery/articles/$piece->id/brief"), ['brief' => ['outline' => 'A real outline']])->assertOk();
        $this->act($piece, 'brief_ready')->assertJsonValidationErrors(['brief' => 'audience']);
        $this->patchJson($this->url("delivery/articles/$piece->id/brief"), ['brief' => ['outline' => 'A real outline', 'audience' => 'Owners']])->assertOk();
        $this->act($piece, 'brief_ready')->assertOk();

        $this->as('writer')->postJson($this->url("delivery/articles/$piece->id/template"))->assertOk()->assertJsonPath('data.body', '## Hook')->assertJsonPath('data.stage', 'writing');
        $this->postJson($this->url("delivery/articles/$piece->id/template"))->assertJsonValidationErrors('template');
        $this->act($piece, 'submit')->assertJsonValidationErrors('content_body');

        $later = $this->draft(['title' => 'Later']);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$later->id/start"))->assertOk()->assertJsonPath('data.has_template', false);
        // Another type brings its own rules.
        $this->patchJson($this->url("delivery/articles/$piece->id/brief"), ['content_type' => 'podcast'])->assertOk();
        $this->assertSame([], $piece->refresh()->type_rules['required_brief']);
    }

    public function test_the_team_leader_ticks_every_point_for_the_version_that_goes_out(): void
    {
        $piece = $this->piece(['content_type' => 'video', 'stage' => 'tl_edit', 'type_rules' => ['checklist' => ['Sound is clear', 'Logo is shown']]]);
        $path = $this->url("delivery/articles/$piece->id/checklist");
        foreach (['admin', 'owner'] as $role) {
            $this->as($role)->postJson($path, ['points' => ['Sound is clear', 'Logo is shown']])->assertForbidden();
        }
        foreach (['writer', 'va', 'client', 'sales'] as $role) {
            $this->assertContains($this->as($role)->postJson($path, ['points' => []])->status(), [403, 404], $role);
        }
        $this->as('team_leader');
        $this->score($piece)->assertOk();
        $this->postJson($path, ['points' => ['Sound is clear', 'Invented']])->assertOk()->assertJsonPath('data.review.ticked', ['Sound is clear']);
        $this->act($piece, 'send_to_client')->assertJsonValidationErrors(['checklist' => 'Logo is shown']);
        $this->postJson($path, ['points' => ['Sound is clear', 'Logo is shown']])->assertOk();
        $this->putJson($this->url("delivery/articles/$piece->id"), ['title' => $piece->title, 'body' => 'New text', 'revision' => $piece->refresh()->revision])->assertOk();
        $this->score($piece)->assertOk()->assertJsonPath('data.review.ticked', []);
        $this->act($piece, 'send_to_client')->assertJsonValidationErrors('checklist');
        $this->postJson($path, ['points' => ['Sound is clear', 'Logo is shown']])->assertOk();
        $this->act($piece, 'send_to_client')->assertOk();
        $this->postJson($path, ['points' => []])->assertJsonValidationErrors('points');
    }

    public function test_without_a_client_review_the_team_leader_still_releases(): void
    {
        $piece = $this->piece(['stage' => 'tl_edit', 'type_rules' => ['client_review' => false, 'va_upload' => false, 'publish_needs' => ['meta_title']]]);
        foreach (['admin', 'owner'] as $role) {
            $this->assertNotContains('release', $this->as($role)->getJson($this->url("delivery/articles/$piece->id"))->json('data.actions'));
            $this->act($piece, 'release')->assertForbidden();
        }
        $this->as('writer')->act($piece, 'release')->assertForbidden();
        $shown = $this->as('team_leader')->getJson($this->url("delivery/articles/$piece->id"))->json('data');
        $this->assertContains('release', $shown['actions']);
        $this->assertNotContains('send_to_client', $shown['actions']);
        $this->assertNotContains('client_review', array_column($shown['steps'], 'value'));
        $this->act($piece, 'release')->assertJsonValidationErrors('score');
        $this->score($piece)->assertOk();
        $this->act($piece, 'release')->assertJsonValidationErrors('publish');
        $piece->refresh()->update(['meta_title' => 'Choose a lawyer']);
        $this->act($piece, 'release')->assertOk()->assertJsonPath('data.stage', 'approved');
        $this->assertStringContainsString('no client review', ArticleTransition::query()->where('article_id', $piece->id)->latest('id')->value('note'));
        $this->assertNotContains($piece->id, array_column($this->as('va')->getJson($this->url('delivery/uploads'))->json('data.waiting'), 'id'));

        $normal = $this->piece(['stage' => 'tl_edit']);
        $this->as('team_leader');
        $this->score($normal)->assertOk();
        $this->act($normal, 'release')->assertJsonValidationErrors('stage');
    }

    public function test_the_ai_check_can_be_left_out_and_gets_the_extra_instructions_otherwise(): void
    {
        $piece = $this->piece(['type_rules' => ['ai_check' => false]]);
        $this->as('writer')->act($piece, 'submit')->assertOk()->assertJsonPath('data.stage', 'tl_edit');
        Queue::assertNotPushed(ScoreArticle::class);

        $checked = $this->piece(['stage' => 'ai_check', 'type_rules' => ['quality_prompt' => 'Check the length of the hook.']]);
        $this->connectClaude();
        $this->fakeClaude('{}');
        app()->call([new ScoreArticle($this->space->id, $checked->id, $checked->revision), 'handle']);
        Http::assertSent(fn ($request) => str_contains($request->body(), 'Check the length of the hook.'));
    }

    public function test_only_the_allowed_ways_of_delivery_are_offered_and_accepted(): void
    {
        $piece = $this->piece(['stage' => 'approved', 'client_approved_at' => now(), 'type_rules' => ['delivery_methods' => ['Upwork message', 'VA upload to WordPress'], 'va_upload' => false]]);
        $this->as('team_leader')->getJson($this->url("delivery/articles/$piece->id"))->assertJsonPath('data.delivery_methods', ['Upwork message']);
        foreach (['Email', 'VA upload to WordPress'] as $method) {
            $this->postJson($this->url("delivery/articles/$piece->id/deliver"), ['method' => $method])->assertJsonValidationErrors('method');
        }
        $this->postJson($this->url("delivery/articles/$piece->id/deliver"), ['method' => 'Upwork message'])->assertOk()->assertJsonPath('data.stage', 'delivered');
    }

    public function test_pieces_from_before_work_as_they_did(): void
    {
        $this->rules('article', ['client_review' => false, 'checklist' => ['New point'], 'delivery_methods' => ['Email']]);
        $piece = $this->piece(['stage' => 'tl_edit']);
        $this->assertSame(ContentTypeService::RULES, ContentTypeService::rulesOf($piece));
        $this->as('team_leader');
        $this->score($piece)->assertOk();
        $this->act($piece, 'send_to_client')->assertOk()->assertJsonPath('data.stage', 'client_review');
    }
}
