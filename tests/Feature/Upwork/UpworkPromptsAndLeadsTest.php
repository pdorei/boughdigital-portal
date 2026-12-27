<?php

namespace Tests\Feature\Upwork;

use App\Enums\LeadStatus;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\ActivityLog;
use App\Models\AiRun;
use App\Models\Lead;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\Workspace;
use App\Services\Ai\AiService;
use App\Services\Ai\DefaultPrompts;
use App\Services\Upwork\UpworkFitService;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** The Upwork prompts have versions, every call names its version, and a proposal can become a lead. */
class UpworkPromptsAndLeadsTest extends TestCase
{
    use CreatesPortalFixtures;
    use RefreshDatabase;
    use UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function job(array $attributes = []): UpworkJob
    {
        return UpworkJob::query()->create([
            'upwork_job_id' => '~01'.uniqid(), 'title' => 'SEO content writer', 'description' => 'Long-form articles.',
            'url' => 'https://www.upwork.com/jobs/~01x', 'track' => 'content', 'upwork_category_id' => $this->category('content')->id,
            'job_type' => 'hourly', 'hourly_min' => 30, 'hourly_max' => 50, 'proposals_count' => 5, 'client_payment_verified' => true,
            'client_country' => 'Australia', 'screening_questions' => ['Why you?'], 'details_fetched_at' => now(),
            'posted_at' => now()->subMinutes(10), 'first_seen_at' => now(), 'status' => UpworkJobStatus::New, ...$attributes,
        ]);
    }

    private function proposal(UpworkProposalStatus $status = UpworkProposalStatus::Approved): UpworkProposal
    {
        return $this->job()->proposal()->create([
            'bid_type' => 'hourly', 'bid_amount' => 77, 'cover_letter' => 'A private letter.', 'status' => $status,
            'expires_at' => now()->addHour(), 'sent_at' => $status === UpworkProposalStatus::Sent ? now() : null,
        ]);
    }

    private function toLead(UpworkProposal $proposal, Workspace $workspace)
    {
        return $this->postJson("/admin/api/upwork/proposals/{$proposal->id}/lead", ['workspace_id' => $workspace->id]);
    }

    public function test_every_upwork_call_is_logged_with_the_prompt_version_it_used(): void
    {
        $this->connectClaude();
        $this->fakeClaude(
            json_encode(['category_slug' => 'content', 'score' => 90, 'outcome' => 'accept', 'reason' => 'Good.', 'sector' => 'SaaS', 'deliverables' => [], 'ongoing' => true, 'red_flags' => []]),
            $this->coverLetter(),
            json_encode(['answers' => [['question' => 'Why you?', 'answer' => 'I write these every week.']]]),
        );
        $job = $this->job();

        app(UpworkFitService::class)->evaluate($job);
        $this->assertNotNull(app(UpworkProposalService::class)->generate($job->refresh())['proposal']);

        $ai = app(AiService::class);
        $runs = AiRun::query()->orderBy('id')->get();
        $this->assertSame(['upwork.fit_check', 'upwork.cover_letter', 'upwork.screening_answers'], $runs->pluck('purpose')->all());
        foreach ($runs as $run) {
            $this->assertSame([$ai->current($run->purpose)->id, "upwork_job:{$job->id}", null, 1000, 200], [$run->prompt_version_id, $run->job, $run->workspace_id, $run->input_tokens, $run->output_tokens]);
        }
    }

    public function test_a_changed_prompt_is_a_new_version_wherever_it_is_changed(): void
    {
        $this->connectClaude();
        $this->as('owner');
        $text = 'Write a short cover letter for this job: {{job}}';

        $this->patchJson('/admin/api/settings/upwork', ['prompts' => ['cover_letter' => $text]])->assertOk()->assertJsonPath('data.prompts.cover_letter', $text);
        $this->patchJson('/admin/api/settings/upwork', ['prompts' => ['cover_letter' => $text]])->assertOk();
        $prompt = collect($this->getJson('/admin/api/operations/prompts')->assertOk()->json('data'))->firstWhere('key', 'upwork.cover_letter');
        $this->assertSame([2, $text, DefaultPrompts::all()['upwork.cover_letter']['system']], [$prompt['version'], $prompt['template'], $prompt['system']], 'Saving the same text adds nothing.');

        // Changed on the prompts page, with other instructions: Upwork uses it at once.
        app(AiService::class)->saveVersion($this->people['owner'], app(AiService::class)->find('upwork.cover_letter'), ['system' => 'Be brief.', 'template' => 'Second text {{job}}', 'model' => null]);
        $this->assertSame('Second text {{job}}', app(UpworkSettingsService::class)->settings()['prompts']['cover_letter']);
        $this->fakeClaude($this->coverLetter());
        $this->assertNotNull(app(UpworkProposalService::class)->generate($this->job(['screening_questions' => [], 'status' => UpworkJobStatus::Accepted]), true)['proposal']);
        $sent = Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com'))->sole()[0];
        $this->assertSame('Be brief.', $sent['system']);
        $this->assertStringStartsWith('Second text', $sent['messages'][0]['content']);

        $this->as('admin')->patchJson('/admin/api/settings/upwork', ['prompts' => ['cover_letter' => $text]])->assertForbidden();
    }

    public function test_the_migration_keeps_a_customised_prompt_and_runs_once(): void
    {
        $migration = require database_path('migrations/2026_12_27_010100_move_upwork_prompts_to_versions.php');
        $custom = "My own letter prompt for {{job}}\n";
        DB::table('application_settings')->updateOrInsert(['key' => 'upwork'], [
            'encrypted_value' => Crypt::encryptString(json_encode(['fit' => ['min_fixed_budget' => 900], 'prompts' => ['cover_letter' => $custom, 'fit_check' => DefaultPrompts::all()['upwork.fit_check']['template']]])),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration->up();
        $migration->up();

        $prompt = app(AiService::class)->find('upwork.cover_letter');
        $this->assertSame([2, $custom, 2], [$prompt->currentVersion->version, $prompt->currentVersion->template, $prompt->versions()->count()]);
        $settings = app(UpworkSettingsService::class);
        $this->assertSame($custom, $settings->settings()['prompts']['cover_letter']);
        $this->assertSame(1, app(AiService::class)->current('upwork.fit_check')->version);

        // Saving other settings leaves both the version and the old copy alone.
        $settings->update(['fit' => ['max_proposals' => 20]], $this->people['owner']);
        $stored = json_decode(Crypt::decryptString(DB::table('application_settings')->where('key', 'upwork')->value('encrypted_value')), true);
        $this->assertSame([$custom, 900, 20], [$stored['prompts']['cover_letter'], $stored['fit']['min_fixed_budget'], $stored['fit']['max_proposals']]);
        $this->assertSame(2, app(AiService::class)->current('upwork.cover_letter')->version);
    }

    public function test_a_proposal_becomes_one_lead_and_shows_nothing_private(): void
    {
        $proposal = $this->proposal();

        $this->as('owner');
        $this->toLead($proposal, $this->space)->assertOk()->assertJsonPath('data.lead.workspace.slug', $this->space->slug)->assertJsonPath('data.can.add_lead', false);
        $this->toLead($proposal, $this->space)->assertOk();
        $this->toLead($proposal, $this->other)->assertUnprocessable()->assertJsonValidationErrors('workspace_id');

        $lead = Lead::query()->sole();
        $this->assertSame([LeadStatus::Queued, 'Upwork', null, null, false], [$lead->status, $lead->salesType->name, $lead->country, $lead->website, $lead->follow_ups]);
        $this->assertStringNotContainsString('private letter', json_encode($lead->getAttributes()));
        $this->assertStringNotContainsString('SEO content writer', json_encode($lead->getAttributes()), 'Upwork allows job data to be kept for a day only.');
        $this->assertStringNotContainsString('77', json_encode([$lead->extra, $lead->notes, $lead->monthly_value]));
        $this->assertTrue(ActivityLog::query()->where('action', 'lead.created')->where('workspace_id', $this->space->id)->exists());

        // It gets no proposal page, and keeps its job when it is renamed.
        $this->getJson($this->url('sales/pipeline'))->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson($this->url("sales/leads/{$lead->id}"), ['company' => 'Acme'])->assertOk();
        $this->assertStringStartsWith('upwork:', $lead->refresh()->identity);

        // Sending the proposal moves its lead.
        $this->postJson("/admin/api/upwork/proposals/{$proposal->id}/sent")->assertOk()->assertJsonPath('data.lead.status', LeadStatus::Sent->label());
        $this->assertSame([LeadStatus::Sent, 1], [$lead->refresh()->status, Lead::query()->count()]);
    }

    public function test_sent_proposals_reach_the_leads_only_when_a_workspace_is_chosen(): void
    {
        $this->as('owner');
        $this->postJson('/admin/api/upwork/proposals/'.$this->proposal()->id.'/sent')->assertOk()->assertJsonPath('data.lead', null);
        $this->assertSame(0, Lead::query()->count());

        $this->patchJson('/admin/api/settings/upwork', ['leads' => ['workspace_id' => 999999]])->assertJsonValidationErrors('leads.workspace_id');
        $this->patchJson('/admin/api/settings/upwork', ['leads' => ['workspace_id' => $this->space->id]])->assertOk();
        $this->postJson('/admin/api/upwork/proposals/'.$this->proposal()->id.'/sent')->assertOk()->assertJsonPath('data.lead.status', LeadStatus::Sent->label());
        $this->assertSame(1, Lead::query()->whereBelongsTo($this->space)->count());

        $this->toLead($this->proposal(UpworkProposalStatus::Rejected), $this->space)->assertUnprocessable();
    }

    public function test_only_a_super_admin_can_turn_a_proposal_into_a_lead(): void
    {
        $proposal = $this->proposal();

        foreach (['admin', 'sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->as($role);
            // With the database rules on, the proposal does not even exist for them.
            $this->assertContains($this->toLead($proposal, $this->space)->status(), [403, 404]);
        }
        $this->assertSame(0, Lead::query()->count());
    }
}
