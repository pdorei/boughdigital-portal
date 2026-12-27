<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Jobs\Upwork\GenerateUpworkProposal;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\UpworkSample;
use App\Services\Upwork\ContactDetailsSanitizer;
use App\Services\Upwork\UpworkProfileService;
use App\Services\Upwork\UpworkPromptBuilder;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Proposal quality and the smaller safety fixes: profile context in the
 * prompts, no guessed bids, whole-sentence contact removal, the job type from
 * the job details only, kept cover letters, row-locked reviews, one hourly
 * floor and the stale-check schedule. Every Claude call is faked.
 */
class UpworkProposalQualityTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function job(array $attributes = []): UpworkJob
    {
        static $count = 0;
        $count++;

        return UpworkJob::query()->create([
            'upwork_job_id' => '~01q'.$count, 'title' => 'SEO writer '.$count, 'description' => 'Long-form SaaS articles.', 'url' => 'https://www.upwork.com/jobs/~01q'.$count,
            'track' => 'content', 'upwork_category_id' => $this->category('content')->id, 'job_type' => 'hourly', 'contract_type' => 'hourly',
            'hourly_min' => 30, 'hourly_max' => 50, 'proposals_count' => 5, 'client_payment_verified' => true,
            'details_fetched_at' => now(), 'posted_at' => now()->subMinutes(10), 'first_seen_at' => now(), 'status' => UpworkJobStatus::Accepted,
            ...$attributes,
        ]);
    }

    private function generate(UpworkJob $job, bool $humanApproved = false): ?UpworkProposal
    {
        return app(UpworkProposalService::class)->generate($job, $humanApproved)['proposal'];
    }

    /**
     * @return list<string> the prompt text of each Claude call, in order
     */
    private function prompts(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com'))
            ->map(fn (array $pair) => json_encode($pair[0]['messages'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->values()->all();
    }

    private function sample(string $title, array $tags, bool $clientSafe = true): UpworkSample
    {
        return UpworkSample::query()->create([
            'title' => $title, 'format' => 'article', 'tags' => $tags, 'url' => 'https://example.com/'.md5($title),
            'result' => 'Result for '.$title, 'client_safe' => $clientSafe,
        ]);
    }

    // --- Profile context ---------------------------------------------------------

    public function test_the_prompts_get_the_profile_two_won_proposals_and_three_matched_client_safe_samples(): void
    {
        $this->connectClaude();
        $this->category('content')->update(['sample_tags' => ['SEO', 'SaaS']]);
        app(UpworkProfileService::class)->update([
            'summary' => 'PROFILE-SUMMARY: ten years of SaaS SEO writing.',
            'won_proposals' => [
                ['title' => 'WON-WEBSITE', 'category' => 'website', 'text' => str_repeat('Website proposal text that won a build. ', 3)],
                ['title' => 'WON-GENERAL', 'category' => null, 'text' => str_repeat('General proposal text that won work. ', 3)],
                ['title' => 'WON-CONTENT', 'category' => 'content', 'text' => str_repeat('Content proposal text that won articles. ', 3)],
            ],
        ], $this->superAdmin());
        $best = [$this->sample('SAMPLE-A', ['seo', 'saas']), $this->sample('SAMPLE-B', ['SEO', 'SaaS']), $this->sample('SAMPLE-C', ['saas', 'seo', 'b2b'])];
        $this->sample('SAMPLE-WEAKER', ['seo']);
        $this->sample('SAMPLE-SECRET', ['seo', 'saas'], clientSafe: false);
        $this->sample('SAMPLE-UNRELATED', ['wordpress']);
        $this->fakeClaude($this->coverLetter(180), json_encode(['answers' => [['question' => 'Q1?', 'answer' => 'Yes, often.']]]));

        $proposal = $this->generate($this->job(['screening_questions' => ['Q1?']]));

        [$letterPrompt, $answersPrompt] = $this->prompts();
        foreach ([$letterPrompt, $answersPrompt] as $prompt) {
            $this->assertStringContainsString('PROFILE-SUMMARY', $prompt);
            $this->assertStringContainsString('WON-CONTENT', $prompt);
            $this->assertStringContainsString('WON-GENERAL', $prompt);
            $this->assertStringNotContainsString('WON-WEBSITE', $prompt);
            foreach (['SAMPLE-A', 'SAMPLE-B', 'SAMPLE-C'] as $title) {
                $this->assertStringContainsString($title, $prompt);
            }
            foreach (['SAMPLE-WEAKER', 'SAMPLE-SECRET', 'SAMPLE-UNRELATED', 'example.com'] as $absent) {
                $this->assertStringNotContainsString($absent, $prompt);
            }
        }
        // The category's own won proposal comes first.
        $this->assertLessThan(strpos($letterPrompt, 'WON-GENERAL'), strpos($letterPrompt, 'WON-CONTENT'));

        $this->assertEqualsCanonicalizing(collect($best)->pluck('id')->all(), $proposal->sample_ids);
        $this->actingAs($this->superAdmin())->getJson("/admin/api/upwork/proposals/{$proposal->id}")
            ->assertOk()->assertJsonCount(3, 'data.samples');
    }

    public function test_an_empty_profile_adds_nothing_and_a_legacy_template_still_gets_the_context(): void
    {
        $builder = app(UpworkPromptBuilder::class);
        $none = ['profile' => 'none', 'won_proposals' => 'none', 'samples' => 'none'];

        $this->assertSame('Write for JOB.', $builder->renderWithContext('Write for {{job}}.', [...$none, 'job' => 'JOB']));

        $legacy = $builder->renderWithContext('Old template: {{job}}', ['profile' => 'ME', 'won_proposals' => 'none', 'samples' => '- S1', 'job' => 'JOB']);
        $this->assertStringStartsWith('Old template: JOB', $legacy);
        $this->assertStringContainsString("About me:\nME", $legacy);
        $this->assertStringContainsString('- S1', $legacy);
        $this->assertStringNotContainsString('won work', $legacy);

        // A template that places the variable itself gets no second copy.
        $placed = $builder->renderWithContext("Me: {{profile}}\n{{job}}", ['profile' => 'ME', 'won_proposals' => 'none', 'samples' => 'none', 'job' => 'JOB']);
        $this->assertSame(1, substr_count($placed, 'ME'));
    }

    public function test_the_prompt_editor_lists_the_new_variables_in_the_defaults(): void
    {
        $prompts = app(UpworkSettingsService::class)->settings()['prompts'];

        foreach (['cover_letter', 'screening_answers'] as $key) {
            foreach (['{{profile}}', '{{won_proposals}}', '{{samples}}'] as $variable) {
                $this->assertStringContainsString($variable, $prompts[$key]);
            }
        }
    }

    // --- Drafting ------------------------------------------------------------------

    public function test_failed_screening_answers_keep_the_cover_letter_and_are_flagged(): void
    {
        $this->connectClaude();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->claudeResponse($this->coverLetter(180)))
            // Asked again a few times, and still overloaded.
            ->whenEmpty(Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529))]);
        Sleep::fake();

        $proposal = $this->generate($this->job(['screening_questions' => ['Why you?', 'Rate?']]));

        $this->assertNotNull($proposal);
        $this->assertStringContainsString('Your content plan', $proposal->cover_letter);
        $this->assertSame([['question' => 'Why you?', 'answer' => ''], ['question' => 'Rate?', 'answer' => '']], $proposal->screening_answers);
        $this->assertTrue(collect($proposal->quality_flags)->contains(fn (string $flag) => str_contains($flag, 'Screening answers could not be generated')));
        $this->assertSame(UpworkProposalStatus::Pending, $proposal->status);
    }

    public function test_the_job_type_for_sending_comes_only_from_the_job_details(): void
    {
        $this->connectClaude();
        $this->fakeClaude($this->coverLetter(), $this->coverLetter(), $this->coverLetter());

        $confirmed = $this->generate($this->job(['job_type' => 'hourly', 'contract_type' => 'hourly']));
        $this->assertSame('hourly', $confirmed->proposal_type);

        // Search said hourly, but the details did not confirm a contract type.
        $unconfirmed = $this->generate($this->job(['contract_type' => null]));
        $this->assertNull($unconfirmed->proposal_type);
        $this->assertTrue(collect($unconfirmed->quality_flags)->contains(fn (string $flag) => str_contains($flag, 'did not confirm the job type')));

        // No details fetched: never trust the search result's type.
        $noDetails = $this->generate($this->job(['details_fetched_at' => null]));
        $this->assertNull($noDetails->proposal_type);
    }

    public function test_a_person_saying_yes_to_a_skipped_job_gets_an_empty_bid_never_a_default(): void
    {
        $this->connectClaude();
        $this->fakeClaude($this->coverLetter(), $this->coverLetter(), $this->coverLetter());

        $cases = [
            'cheap hourly' => ['job_type' => 'hourly', 'contract_type' => 'hourly', 'hourly_min' => 10, 'hourly_max' => 15, 'client_country' => 'United States'],
            'small fixed' => ['job_type' => 'fixed', 'contract_type' => 'fixed', 'hourly_min' => null, 'hourly_max' => null, 'fixed_budget' => 50, 'client_country' => 'United States'],
            'fixed without a budget' => ['job_type' => 'fixed', 'contract_type' => 'fixed', 'hourly_min' => null, 'hourly_max' => null, 'fixed_budget' => null],
        ];

        foreach ($cases as $label => $attributes) {
            $job = $this->job($attributes);
            $this->assertNull($this->generate($job), $label.': the rules alone never draft it.');
            $job->forceFill(['status' => UpworkJobStatus::Accepted])->save();

            $proposal = $this->generate($job, humanApproved: true);

            $this->assertNotNull($proposal, $label);
            $this->assertNull($proposal->bid_amount, $label);
            $this->assertNotEmpty($proposal->quality_flags, $label);

            try {
                app(UpworkProposalService::class)->approve($proposal, $this->superAdmin());
                $this->fail($label.': approve must refuse a proposal without a bid.');
            } catch (ValidationException) {
                $this->assertSame(UpworkProposalStatus::Pending, $proposal->refresh()->status);
            }
        }
    }

    // --- Sanitizer -----------------------------------------------------------------

    public function test_the_sanitizer_removes_the_whole_sentence_around_contact_details(): void
    {
        $sanitizer = app(ContactDetailsSanitizer::class);

        $result = $sanitizer->sanitize("I would love to help with this. You can reach me on WhatsApp +61 412 345 678 or at www.boughdigital.com for samples. Thanks for reading.\n\nBest, Rob");

        $this->assertSame("I would love to help with this. Thanks for reading.\n\nBest, Rob", $result['text']);
        $this->assertNotSame([], $result['removed']);
        foreach (['reach me', ' on or at', 'WhatsApp', 'for samples'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $result['text']);
        }

        $this->assertSame('', $sanitizer->sanitize('Contact me at test@example.com for samples.')['text']);
    }

    public function test_a_removed_sentence_is_flagged_on_the_draft(): void
    {
        $this->connectClaude();
        $this->fakeClaude($this->coverLetter(180).' You can reach me on Skype: rob.reeve or by email.');

        $proposal = $this->generate($this->job());

        $this->assertStringNotContainsString('reach me', $proposal->cover_letter);
        $this->assertTrue(collect($proposal->quality_flags)->contains(fn (string $flag) => str_contains($flag, 'whole sentence was taken out')));
    }

    // --- Row locks -----------------------------------------------------------------

    public function test_a_review_decision_is_made_once(): void
    {
        Queue::fake();
        $admin = $this->superAdmin();
        $job = $this->job(['status' => UpworkJobStatus::Review]);

        $this->actingAs($admin)->postJson("/admin/api/upwork/jobs/{$job->id}/review", ['decision' => 'yes'])->assertOk();
        $this->actingAs($admin)->postJson("/admin/api/upwork/jobs/{$job->id}/review", ['decision' => 'no'])->assertUnprocessable();

        $this->assertSame(UpworkJobStatus::Accepted, $job->refresh()->status);
        Queue::assertPushed(GenerateUpworkProposal::class, 1);
    }

    public function test_reject_and_edit_respect_the_current_status(): void
    {
        $admin = $this->superAdmin();
        $proposal = UpworkProposal::query()->create([
            'upwork_job_id' => $this->job()->id, 'bid_type' => 'hourly', 'bid_amount' => 40, 'cover_letter' => $this->coverLetter(),
            'status' => UpworkProposalStatus::Sent, 'expires_at' => now()->addHour(),
        ]);

        $this->actingAs($admin)->postJson("/admin/api/upwork/proposals/{$proposal->id}/reject")->assertUnprocessable();
        $this->actingAs($admin)->patchJson("/admin/api/upwork/proposals/{$proposal->id}", ['bid_amount' => 10])->assertUnprocessable();

        $proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Sent, $proposal->status);
        $this->assertEquals(40, $proposal->bid_amount);
    }

    // --- One hourly floor ----------------------------------------------------------

    public function test_there_is_one_hourly_floor(): void
    {
        $settings = app(UpworkSettingsService::class)->settings();

        $this->assertArrayNotHasKey('min_hourly_rate', $settings['fit']);
        $this->assertEquals(25, $settings['search']['min_hourly_rate']);

        // The old fit floor is no longer accepted by the settings form.
        $this->actingAs($this->superAdmin())->patchJson('/admin/api/settings/upwork', ['fit' => ['min_hourly_rate' => 5]]);
        $this->assertArrayNotHasKey('min_hourly_rate', app(UpworkSettingsService::class)->settings()['fit']);
    }

    public function test_the_floor_migration_keeps_the_stricter_floor_and_drops_the_old_key(): void
    {
        $migration = require database_path('migrations/2026_12_20_002200_merge_upwork_hourly_floors.php');

        foreach ([
            [['search' => ['min_hourly_rate' => 25], 'fit' => ['min_hourly_rate' => 30]], 30],
            [['search' => ['min_hourly_rate' => 25], 'fit' => ['min_hourly_rate' => 20]], 25],
            [['search' => ['min_hourly_rate' => null], 'fit' => ['min_hourly_rate' => 22]], 22],
            [['fit' => ['min_hourly_rate' => 18, 'min_fixed_budget' => 900]], 25],
        ] as [$stored, $expected]) {
            DB::table('application_settings')->updateOrInsert(['key' => 'upwork'], [
                'encrypted_value' => Crypt::encryptString(json_encode([...$stored, 'apply' => ['enabled' => false]])),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $migration->up();

            $after = json_decode(Crypt::decryptString(DB::table('application_settings')->where('key', 'upwork')->value('encrypted_value')), true);
            $this->assertEquals($expected, $after['search']['min_hourly_rate'], json_encode($stored));
            $this->assertArrayNotHasKey('min_hourly_rate', $after['fit']);
            $this->assertSame(['enabled' => false], $after['apply'], 'Other keys are kept.');
        }

        $this->assertSame(900, $after['fit']['min_fixed_budget']);
    }

    // --- Schedule ------------------------------------------------------------------

    public function test_stale_queued_checks_are_cleaned_up_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => $event->description === 'upwork:abandon-stale-checks');

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
