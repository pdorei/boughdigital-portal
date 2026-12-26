<?php

namespace Tests\Feature\Upwork;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\UpworkSample;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspaces\WorkspaceStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Upwork > Profile: the freelancer summary, won proposals and the samples
 * library. Super Admin only; sample files stay on the private disk and are
 * served only through the authorized download route.
 */
class UpworkProfileTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = app(WorkspaceStorageService::class)->privateDisk();
        Storage::fake($this->disk);
    }

    private function wonProposal(string $title, ?string $category = 'content'): array
    {
        return ['title' => $title, 'category' => $category, 'text' => str_repeat('I helped a SaaS client grow organic traffic with long-form articles. ', 2)];
    }

    public function test_the_profile_is_saved_and_returned(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->patchJson('/admin/api/upwork/profile', [
            'summary' => '  Ten years of SEO writing for SaaS.  ',
            'won_proposals' => [$this->wonProposal('SaaS blog'), $this->wonProposal('Agency site', null)],
        ])->assertOk()->assertJsonPath('data.summary', 'Ten years of SEO writing for SaaS.');

        $this->actingAs($admin)->getJson('/admin/api/upwork/profile')->assertOk()
            ->assertJsonPath('data.summary', 'Ten years of SEO writing for SaaS.')
            ->assertJsonCount(2, 'data.won_proposals')
            ->assertJsonPath('data.won_proposals.0.category', 'content')
            ->assertJsonPath('data.won_proposals.1.category', null)
            ->assertJsonPath('data.samples', []);

        // Counts only: no profile or proposal text in the activity log.
        $log = ActivityLog::query()->where('action', 'upwork.profile_updated')->firstOrFail();
        $this->assertStringNotContainsString('SaaS', json_encode($log->details));
    }

    public function test_the_profile_is_validated(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->patchJson('/admin/api/upwork/profile', [
            'won_proposals' => [['title' => 'Short', 'text' => 'Too short.'], ['title' => 'Bad', 'category' => 'no-such-category', 'text' => str_repeat('x', 60)]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['won_proposals.0.text', 'won_proposals.1.category']);

        $this->actingAs($admin)->patchJson('/admin/api/upwork/profile', [
            'won_proposals' => array_map(fn (int $i) => $this->wonProposal('P'.$i), range(1, 6)),
        ])->assertUnprocessable()->assertJsonValidationErrors(['won_proposals']);

        $this->actingAs($admin)->patchJson('/admin/api/upwork/profile', ['summary' => str_repeat('x', 4001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['summary']);
    }

    public function test_a_sample_with_a_link_is_created_updated_and_deleted(): void
    {
        $admin = $this->superAdmin();

        $id = $this->actingAs($admin)->postJson('/admin/api/upwork/samples', [
            'title' => 'SaaS pillar page', 'format' => 'article', 'tags' => ['SEO', 'SaaS'],
            'url' => 'https://example.com/pillar', 'result' => 'Ranked #1 for the main keyword.', 'client_safe' => '1',
        ])->assertCreated()->assertJsonPath('data.client_safe', true)->assertJsonPath('data.has_file', false)->json('data.id');

        $this->actingAs($admin)->postJson("/admin/api/upwork/samples/{$id}", ['title' => 'SaaS pillar page (2026)', 'client_safe' => '0'])
            ->assertOk()->assertJsonPath('data.title', 'SaaS pillar page (2026)')->assertJsonPath('data.client_safe', false)
            ->assertJsonPath('data.url', 'https://example.com/pillar');

        $this->actingAs($admin)->deleteJson("/admin/api/upwork/samples/{$id}")->assertOk();
        $this->assertDatabaseMissing('upwork_samples', ['id' => $id]);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.sample_created']);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.sample_deleted']);
    }

    public function test_a_sample_needs_a_link_or_a_file_and_valid_fields(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->postJson('/admin/api/upwork/samples', ['title' => 'No source', 'format' => 'article'])
            ->assertUnprocessable()->assertJsonValidationErrors(['url']);
        $this->actingAs($admin)->postJson('/admin/api/upwork/samples', ['format' => 'nonsense', 'url' => 'javascript:alert(1)'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'format', 'url']);
        $this->actingAs($admin)->post('/admin/api/upwork/samples', [
            'title' => 'Script', 'format' => 'other', 'file' => UploadedFile::fake()->create('run.php', 1, 'text/x-php'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $this->assertSame(0, UpworkSample::query()->count());
    }

    public function test_a_sample_file_is_private_replaced_safely_and_downloaded_through_the_route(): void
    {
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)->post('/admin/api/upwork/samples', [
            'title' => 'Case study', 'format' => 'case_study', 'file' => UploadedFile::fake()->create('case-study.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $sample = UpworkSample::query()->findOrFail($response->json('data.id'));
        $firstPath = $sample->file_path;
        $this->assertStringStartsWith('platform/upwork/samples/', $firstPath);
        Storage::disk($this->disk)->assertExists($firstPath);

        // The resource gives the authorized download URL, never the storage path.
        $this->assertStringNotContainsString($firstPath, $response->getContent());
        $this->assertStringNotContainsString('file_path', $response->getContent());
        $this->assertSame("/admin/api/upwork/samples/{$sample->id}/download", $response->json('data.download_url'));

        $this->actingAs($admin)->get("/admin/api/upwork/samples/{$sample->id}/download")->assertOk()->assertDownload('case-study.pdf');

        // A replacement is stored before the old file is removed.
        $this->actingAs($admin)->post("/admin/api/upwork/samples/{$sample->id}", [
            'file' => UploadedFile::fake()->create('case-study-v2.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.file_name', 'case-study-v2.pdf');

        $sample->refresh();
        $this->assertNotSame($firstPath, $sample->file_path);
        Storage::disk($this->disk)->assertExists($sample->file_path);
        Storage::disk($this->disk)->assertMissing($firstPath);

        $this->actingAs($admin)->deleteJson("/admin/api/upwork/samples/{$sample->id}")->assertOk();
        Storage::disk($this->disk)->assertMissing($sample->file_path);
    }

    public function test_samples_are_super_admin_only(): void
    {
        $sample = UpworkSample::query()->create(['title' => 'Private', 'format' => 'article', 'url' => 'https://example.com/a', 'client_safe' => true]);
        $workspace = Workspace::query()->create(['name' => 'Bough Digital', 'slug' => 'bough']);
        $admin = User::factory()->create(['workspace_id' => $workspace->id, 'role' => UserRole::Admin]);

        $this->actingAs($admin)->postJson("/admin/api/upwork/samples/{$sample->id}", ['title' => 'Hacked'])->assertForbidden();
        $this->actingAs($admin)->deleteJson("/admin/api/upwork/samples/{$sample->id}")->assertForbidden();
        $this->actingAs($admin)->get("/admin/api/upwork/samples/{$sample->id}/download")->assertForbidden();

        $this->assertSame('Private', $sample->refresh()->title);
    }
}
