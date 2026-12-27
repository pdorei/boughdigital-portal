<?php

namespace Tests\Feature\Portal2027;

use App\Enums\LeadStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\WriterProfile;
use App\Services\Content\ContentTypeService;
use App\Services\Platform\PortalDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;
use ZipArchive;

class ContentTypesAndOverviewsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function type(array $data, ?string $key = null): TestResponse
    {
        return $this->json($key ? 'PUT' : 'POST', $this->url('delivery/content-types'.($key ? "/$key" : '')), ['is_active' => true, ...$data]);
    }

    public function test_an_admin_renames_and_adds_types_and_pieces_follow(): void
    {
        $piece = $this->piece();
        $this->as('admin')->type(['name' => 'Long read', 'steps' => 'Outline first'], 'article')->assertOk()->assertJsonFragment(['value' => 'article', 'label' => 'Long read', 'steps' => 'Outline first']);
        $this->type(['name' => 'Case file'])->assertOk()->assertJsonFragment(['value' => 'case_file', 'is_standard' => false]);
        $this->type(['name' => 'LONG READ'])->assertJsonValidationErrors('name');
        $this->type(['name' => 'Nothing'], 'unknown_type')->assertNotFound();
        $this->as('writer')->getJson($this->url("delivery/articles/$piece->id"))->assertOk()->assertJsonPath('data.process.label', 'Long read')->assertJsonPath('data.process.steps', 'Outline first');
        $this->assertTrue(ActivityLog::query()->where('workspace_id', $this->space->id)->where('action', 'workspace.content_type_saved')->exists());
        $this->assertSame('Case file', app(ContentTypeService::class)->label($this->space->id, 'case_file'));
        $this->assertNotContains('case_file', app(ContentTypeService::class)->keys($this->other));
    }

    public function test_a_hidden_type_stays_on_its_pieces_and_cannot_be_chosen_again(): void
    {
        $this->as('admin')->type(['name' => 'Case file'])->assertOk();
        $kept = $this->piece(['content_type' => 'case_file']);
        $this->type(['name' => 'Case file', 'is_active' => false], 'case_file')->assertOk();
        $this->as('team_leader')->patchJson($this->url("delivery/articles/$kept->id/brief"), ['content_type' => 'case_file', 'word_target' => 900])->assertSuccessful();
        $this->patchJson($this->url("delivery/articles/{$this->piece()->id}/brief"), ['content_type' => 'case_file'])->assertJsonValidationErrors('content_type');
        $this->assertSame(900, $kept->refresh()->word_target);
    }

    public function test_only_settings_managers_change_types(): void
    {
        foreach (['sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->type(['name' => 'Mine'])->assertForbidden();
        }
        $this->assertDatabaseCount('content_types', 0);
    }

    public function test_defaults_are_for_super_admins_and_are_used(): void
    {
        $values = collect(PortalDefaults::FIELDS)->keys()->mapWithKeys(fn ($key) => [str_replace('.', '_', $key) => (int) config("portal.$key")])->all();
        foreach (array_diff(array_keys($this->people), ['owner']) as $role) {
            $this->assertContains($this->as($role)->putJson('/admin/api/portal-defaults', $values)->status(), [403, 404], $role);
        }
        $this->as('owner')->putJson('/admin/api/portal-defaults', [...$values, 'margin_percent' => 96])->assertJsonValidationErrors('margin_percent');
        $this->putJson('/admin/api/portal-defaults', [...$values, 'keyword_cadence_daily_above' => $values['keyword_cadence_weekly_below'] - 1])->assertJsonValidationErrors('keyword_cadence_daily_above');
        $this->putJson('/admin/api/portal-defaults', [...$values, 'invoice_terms_days' => 21])->assertOk()->assertJsonFragment(['key' => 'invoice_terms_days', 'value' => 21, 'standard' => $values['invoice_terms_days']]);
        $this->postJson($this->url('money/invoices'), ['client_id' => $this->account->id, 'issue_date' => '2026-03-02', 'currency' => 'AUD', 'gst' => true, 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1]]])->assertSuccessful()->assertJsonPath('data.due_date', '2026-03-23');
    }

    public function test_the_list_of_pieces_shows_what_each_person_may_open(): void
    {
        $colleague = $this->member($this->space, UserRole::Writer);
        $this->grantClientAccess($colleague, $this->account);
        $this->piece(['title' => 'Mine', 'primary_keyword' => 'wills', 'due_date' => '2026-03-01']);
        $this->piece(['title' => 'Theirs', 'assigned_writer_id' => $colleague->id, 'content_type' => 'landing_page']);
        $this->piece(['title' => 'Done', 'stage' => 'published', 'client_approved_at' => now()]);
        $hidden = $this->client($this->space, 'hidden-client');
        $this->piece(['title' => 'Hidden', 'client_id' => $hidden->id]);
        $this->piece(['title' => 'Foreign', 'client_id' => $this->foreign->id, 'workspace_id' => $this->other->id]);
        $titles = fn (string $role, string $query = '') => collect($this->as($role)->getJson($this->url("delivery/pieces$query"))->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        $this->assertSame(['Mine'], $titles('writer'));
        $this->assertSame(['Mine', 'Theirs'], $titles('team_leader'));
        $this->assertSame(['Hidden', 'Mine', 'Theirs'], $titles('admin'));
        $this->assertSame(['Done'], $titles('team_leader', '?view=finished'));
        $this->assertSame(['Mine'], $titles('team_leader', '?view=all&search=WILL'));
        $this->assertSame(['Theirs'], $titles('team_leader', '?type=landing_page'));
        foreach (['sales', 'client'] as $role) {
            $this->as($role)->getJson($this->url('delivery/pieces'))->assertForbidden();
        }
    }

    public function test_the_best_writer_is_found_by_topic_and_type(): void
    {
        [$topic, $type] = array_keys(config('writer_preferences'));
        $better = $this->member($this->space, UserRole::Writer, ['name' => 'Better']);
        WriterProfile::query()->create(['workspace_id' => $this->space->id, 'user_id' => $better->id, 'preferences' => ["$topic|Insurance" => 9]]);
        $choices = $this->as('admin')->getJson($this->url('people/writers'))->assertOk()->json('choices');
        $this->assertContains('Insurance', $choices['topics']);
        $this->getJson($this->url('people/writers/match?topic=Insurance&type='.urlencode($choices['types'][0])))->assertOk()->assertJsonPath('data.0.name', 'Better')->assertJsonPath('data.0.industry_rating', 9);
        $this->getJson($this->url('people/writers/match?topic=Nonsense'))->assertUnprocessable();
        foreach (['sales', 'writer', 'client'] as $role) {
            $this->as($role)->getJson($this->url('people/writers/match?topic=Insurance'))->assertForbidden();
        }
    }

    /** @return array{string, string} the document and its links */
    private function open(TestResponse $response): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $path = tempnam(sys_get_temp_dir(), 'word');
        file_put_contents($path, $response->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $parts[$zip->getNameIndex($index)] = $zip->getFromIndex($index);
            $this->assertNotFalse(simplexml_load_string($zip->getFromIndex($index)), $zip->getNameIndex($index));
        }
        unlink($path);

        return [$parts['word/document.xml'], $parts['word/_rels/document.xml.rels']];
    }

    public function test_a_piece_and_an_invoice_download_as_valid_word_files(): void
    {
        $piece = $this->piece(['title' => 'Wills & <Trusts>', 'content_body' => "## First steps\nUse **bold *both*** and [our guide](https://acorn.example/?a=1&b=2)\n- One\n  - Two\n1. Three\n\x07"]);
        [$document, $links] = $this->open($this->as('writer')->get($this->url("delivery/articles/$piece->id/word")));
        $this->assertStringContainsString('Wills &amp; &lt;Trusts&gt;', $document);
        $this->assertStringContainsString('w:val="Heading2"', $document);
        $this->assertStringContainsString('https://acorn.example/?a=1&amp;b=2', $links);
        $this->assertSame('First steps', substr($plain = strip_tags(strstr($document, 'First steps')), 0, 11));
        $this->assertStringNotContainsString('**', $plain);
        $this->as('sales')->get($this->url("delivery/articles/$piece->id/word"))->assertNotFound();

        $id = $this->as('owner')->postJson($this->url('money/invoices'), ['client_id' => $this->account->id, 'issue_date' => '2026-03-02', 'currency' => 'AUD', 'gst' => true, 'lines' => [['description' => 'Fish & chips', 'quantity' => 2, 'unit_price' => 50]]])->json('data.id');
        [$document] = $this->open($this->get($this->url("money/invoices/$id/word")));
        $this->assertStringContainsString('Fish &amp; chips', $document);
        $this->assertStringContainsString('Total: AUD 110.00', $document);
        foreach (['team_leader', 'writer', 'sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->get($this->url("money/invoices/$id/word"))->status(), [403, 404], $role);
        }
    }

    public function test_a_team_leader_sees_only_the_own_team(): void
    {
        $this->travelTo('2026-03-11 03:00:00');
        $this->piece(['due_date' => '2026-03-01']);
        $this->piece(['due_date' => '2026-03-13']);
        $this->piece(['due_date' => '2026-03-25']);
        $this->piece(['client_id' => $this->client($this->space, 'hidden-client')->id, 'due_date' => '2026-03-01']);
        $this->as('team_leader')->getJson($this->url('delivery/team'))->assertOk()->assertJsonCount(1, 'data.clients')
            ->assertJsonPath('data.clients.0.open', 3)->assertJsonPath('data.clients.0.late', 1)
            ->assertJsonPath('data.writers.0.open', 3)->assertJsonPath('data.writers.0.late', 1)->assertJsonPath('data.writers.0.this_week', 2);
        foreach (['sales', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->getJson($this->url('delivery/team'))->assertForbidden();
        }
    }

    public function test_the_sales_overview_counts_each_step(): void
    {
        foreach ([LeadStatus::Queued, LeadStatus::Sent, LeadStatus::Replied, LeadStatus::Meeting, LeadStatus::Lost] as $index => $status) {
            $this->lead(['company' => "Company $index", 'website' => "https://c$index.example", 'status' => $status]);
        }
        $data = $this->as('sales')->getJson($this->url('sales/overview'))->assertOk()->json('data');
        $this->assertSame([5, 3, 2, 2, 1, 0], array_column($data['funnel'], 'count'));
        $this->assertSame([1, 1, 1], [$data['meetings'], $data['lost'], $data['waiting']['replied']]);
        foreach (['writer', 'va', 'client'] as $role) {
            $this->as($role)->getJson($this->url('sales/overview'))->assertForbidden();
        }
    }

    public function test_revenue_is_compared_with_the_same_part_of_the_year_before(): void
    {
        $this->travelTo('2026-06-30 03:00:00');
        $this->as('owner');
        foreach (['2025-02-01' => 400, '2025-11-01' => 9000, '2026-02-01' => 500] as $date => $price) {
            $id = $this->postJson($this->url('money/invoices'), ['client_id' => $this->account->id, 'issue_date' => $date, 'currency' => 'AUD', 'gst' => false, 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => $price]]])->json('data.id');
            $this->postJson($this->url("money/invoices/$id/issue"))->assertOk();
        }
        $this->piece(['stage' => 'published', 'client_approved_at' => '2026-03-01 00:00:00']);
        $data = $this->getJson($this->url('money/revenue?year=2026'))->assertOk()->json('data');
        $this->assertEquals([400, 25, 1, 500], [$data['previous'], $data['growth'], $data['writers'], $data['per_writer']]);
    }
}
