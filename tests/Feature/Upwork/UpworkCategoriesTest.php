<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Services\Upwork\UpworkFitService;
use App\Services\Upwork\UpworkHardRules;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Upwork categories: the migration, the Categories API, the fit check that
 * only sees enabled categories, and the focus-country and rating rules.
 */
class UpworkCategoriesTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private function job(array $attributes = []): UpworkJob
    {
        return UpworkJob::query()->create([
            'upwork_job_id' => '~01'.uniqid(),
            'title' => 'SEO content writer',
            'description' => 'Long-form articles for a SaaS blog.',
            'url' => 'https://www.upwork.com/jobs/~01x',
            'track' => 'content',
            'upwork_category_id' => $this->category('content')->id,
            'job_type' => 'hourly',
            'hourly_min' => 30,
            'hourly_max' => 50,
            'proposals_count' => 5,
            'client_payment_verified' => true,
            'details_fetched_at' => now(),
            'posted_at' => now()->subMinutes(10),
            'first_seen_at' => now(),
            'status' => UpworkJobStatus::New,
            ...$attributes,
        ]);
    }

    private function fitJson(int $score, string $category = 'content', string $outcome = 'accept'): string
    {
        return json_encode([
            'category_slug' => $category, 'score' => $score, 'outcome' => $outcome, 'reason' => 'Clear scope.', 'sector' => 'SaaS',
            'deliverables' => ['4 articles'], 'ongoing' => true, 'red_flags' => [],
        ]);
    }

    // --- Migration ---------------------------------------------------------------

    public function test_the_migration_seeds_content_and_website_and_maps_old_track_values(): void
    {
        $migration = require database_path('migrations/2026_12_19_002000_create_upwork_categories.php');
        $migration->down();

        // Keywords saved on the old Automation page are carried over.
        app(UpworkSettingsService::class)->update(['tracks' => ['content' => ['keywords' => ['ghostwriter', 'seo blog']]]], $this->superAdmin());
        foreach (['content' => 'c1', 'wordpress' => 'w1', 'other' => 'o1'] as $track => $id) {
            DB::table('upwork_jobs')->insert([
                'upwork_job_id' => '~01'.$id, 'title' => 'Job '.$id, 'url' => 'https://www.upwork.com/jobs/~01'.$id, 'track' => $track,
                'job_type' => 'hourly', 'status' => 'new', 'first_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration->up();

        $categories = UpworkCategory::query()->ordered()->get();
        $this->assertSame(['content', 'website'], $categories->pluck('slug')->all());
        $this->assertSame(['ghostwriter', 'seo blog'], $categories[0]->keywordList());
        $this->assertSame(['wordpress developer', 'wordpress website', 'elementor', 'woocommerce'], $categories[1]->keywordList());
        $this->assertFalse($categories[0]->combined_search);
        $this->assertFalse($categories[1]->combined_search);
        $this->assertTrue($categories->every->enabled);

        $jobs = UpworkJob::query()->get()->keyBy('upwork_job_id');
        $this->assertSame($categories[0]->id, $jobs['~01c1']->upwork_category_id);
        $this->assertSame($categories[1]->id, $jobs['~01w1']->upwork_category_id);
        $this->assertNull($jobs['~01o1']->upwork_category_id);
        // Old track values are left as they were.
        $this->assertSame('wordpress', $jobs['~01w1']->track);
    }

    // --- Categories API ----------------------------------------------------------

    public function test_a_super_admin_can_add_edit_disable_and_delete_a_category(): void
    {
        $admin = $this->superAdmin();

        $created = $this->actingAs($admin)->postJson('/admin/api/upwork/categories', [
            'name' => 'AI Automation',
            'keywords' => ['ai automation', 'zapier', 'make.com'],
            'description' => 'Automation with AI tools.',
            'good_fit' => ['Zapier or Make workflows'],
            'proposal_guidance' => 'Mention automation projects.',
        ])->assertCreated()->json('data');

        $this->assertSame('ai-automation', $created['slug']);
        $this->assertTrue($created['combined_search'], 'New categories default to one combined search.');
        $this->assertTrue($created['can']['delete']);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.category_created']);

        $this->actingAs($admin)->patchJson("/admin/api/upwork/categories/{$created['id']}", ['slug' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors(['slug']);
        $this->actingAs($admin)->patchJson("/admin/api/upwork/categories/{$created['id']}", [
            'enabled' => false, 'filters' => ['payment_type' => 'fixed', 'client_countries' => ['Australia']],
        ])->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.slug', 'ai-automation')->assertJsonPath('data.filters.payment_type', 'fixed');
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.category_updated']);

        $this->actingAs($admin)->deleteJson("/admin/api/upwork/categories/{$created['id']}")->assertOk();
        $this->assertDatabaseMissing('upwork_categories', ['slug' => 'ai-automation']);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.category_deleted']);
    }

    public function test_category_input_is_validated(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->postJson('/admin/api/upwork/categories', ['name' => 'X', 'keywords' => [], 'slug' => 'Bad Slug', 'filters' => ['payment_type' => 'weekly']])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'keywords', 'slug', 'filters.payment_type']);
        $this->actingAs($admin)->postJson('/admin/api/upwork/categories', ['name' => 'Content', 'keywords' => ['x writer']])
            ->assertUnprocessable()->assertJsonValidationErrors(['slug']);
    }

    public function test_a_category_used_by_jobs_cannot_be_deleted(): void
    {
        $admin = $this->superAdmin();
        $this->job();
        $content = $this->category('content');

        $this->actingAs($admin)->getJson('/admin/api/upwork/categories')
            ->assertOk()->assertJsonPath('data.0.slug', 'content')->assertJsonPath('data.0.jobs_count', 1)->assertJsonPath('data.0.can.delete', false);

        $this->actingAs($admin)->deleteJson("/admin/api/upwork/categories/{$content->id}")
            ->assertUnprocessable()->assertJsonValidationErrors(['category']);
        $this->assertDatabaseHas('upwork_categories', ['slug' => 'content']);

        // Disabling keeps it and its jobs.
        $this->actingAs($admin)->patchJson("/admin/api/upwork/categories/{$content->id}", ['enabled' => false])->assertOk();
        $this->assertSame(1, UpworkJob::query()->where('upwork_category_id', $content->id)->count());
    }

    // --- Fit check ---------------------------------------------------------------

    public function test_the_fit_check_only_sees_enabled_categories_and_returns_the_chosen_one(): void
    {
        $this->connectClaude();
        $this->category('website')->update(['enabled' => false]);
        $ai = $this->makeCategory('ai-automation', ['zapier'], ['name' => 'AI Automation', 'description' => 'Automation with AI tools.']);
        $this->fakeClaude($this->fitJson(90, 'ai-automation'));
        $job = $this->job();

        app(UpworkFitService::class)->evaluate($job);

        Http::assertSent(function (Request $request) {
            $body = json_encode($request->data());

            return str_contains($body, 'ai-automation') && str_contains($body, 'content') && ! str_contains($body, 'category_slug: website');
        });
        $job->refresh();
        $this->assertSame($ai->id, $job->upwork_category_id);
        $this->assertSame('ai-automation', $job->track);
        $this->assertSame(UpworkJobStatus::Accepted, $job->status);
    }

    public function test_a_category_of_none_skips_the_job(): void
    {
        $this->connectClaude();
        $this->fakeClaude($this->fitJson(88, 'none'));
        $job = $this->job();

        app(UpworkFitService::class)->evaluate($job);

        $this->assertSame(UpworkJobStatus::Skipped, $job->refresh()->status);
        $this->assertStringContainsStringIgnoringCase('category', $job->latestDecision->reason);
    }

    public function test_a_disabled_category_answer_is_treated_as_none(): void
    {
        $this->connectClaude();
        $this->category('website')->update(['enabled' => false]);
        $this->fakeClaude($this->fitJson(88, 'website'));
        $job = $this->job();

        app(UpworkFitService::class)->evaluate($job);

        $this->assertSame(UpworkJobStatus::Skipped, $job->refresh()->status);
        $this->assertSame($this->category('content')->id, $job->upwork_category_id);
    }

    public function test_with_no_enabled_category_nothing_is_sent_to_claude(): void
    {
        $this->connectClaude();
        Http::fake();
        $job = $this->job();
        UpworkCategory::query()->update(['enabled' => false]);

        app(UpworkFitService::class)->evaluate($job);

        $this->assertSame(UpworkJobStatus::Skipped, $job->refresh()->status);
        Http::assertNothingSent();
    }

    // --- Focus-country and rating rules ------------------------------------------

    public function test_a_small_fixed_job_from_a_focus_country_goes_to_review_with_an_empty_bid(): void
    {
        $this->connectClaude();
        // Score 95 would auto-accept; the focus exception caps it at review.
        $this->fakeClaude($this->fitJson(95), $this->coverLetter(170));
        $job = $this->job(['job_type' => 'fixed', 'hourly_min' => null, 'hourly_max' => null, 'fixed_budget' => 300, 'client_country' => 'Australia']);

        app(UpworkFitService::class)->evaluate($job);
        $job->refresh();

        $this->assertSame(UpworkJobStatus::Review, $job->status);
        $this->assertStringContainsString('Below minimum — focus country', $job->latestDecision->reason);

        // Robert says yes: the proposal has no fixed bid until he sets one.
        $job->update(['status' => UpworkJobStatus::Accepted]);
        $proposal = app(UpworkProposalService::class)->generate($job, humanApproved: true)['proposal'];
        $this->assertNull($proposal->bid_amount);
        $this->assertTrue(collect($proposal->quality_flags)->contains(fn (string $flag) => str_contains($flag, 'Below minimum — focus country')));

        $this->expectException(ValidationException::class);
        app(UpworkProposalService::class)->approve($proposal, $this->superAdmin());
    }

    public function test_the_focus_exception_needs_the_option_and_a_focus_country(): void
    {
        $rules = app(UpworkHardRules::class);
        $settings = app(UpworkSettingsService::class)->settings();
        $fit = $settings['fit'];
        $small = ['job_type' => 'fixed', 'hourly_min' => null, 'hourly_max' => null, 'fixed_budget' => 300];

        $this->assertTrue($rules->evaluate($this->job([...$small, 'client_country' => 'United States']), $fit, $settings['search'])->skips());
        $this->assertTrue($rules->evaluate($this->job([...$small, 'client_country' => null]), $fit, $settings['search'])->skips());
        $this->assertTrue($rules->evaluate($this->job([...$small, 'client_country' => 'Australia']), $fit, [...$settings['search'], 'focus_any_budget' => false])->skips());
        $this->assertFalse($rules->evaluate($this->job([...$small, 'client_country' => 'australia']), $fit, $settings['search'])->skips());
        // No budget shown is never skipped by the budget rule.
        $this->assertFalse($rules->evaluate($this->job([...$small, 'fixed_budget' => null]), $fit, $settings['search'])->skips());
    }

    public function test_the_hourly_floor_applies_to_focus_countries_too(): void
    {
        $settings = app(UpworkSettingsService::class)->settings();
        $result = app(UpworkHardRules::class)->evaluate($this->job(['hourly_min' => 10, 'hourly_max' => 18, 'client_country' => 'Australia']), $settings['fit'], $settings['search']);

        $this->assertTrue($result->skips());
        // One hourly floor: the search minimum ($25 by default).
        $this->assertStringContainsString('$25', $result->skipReason);
    }

    public function test_the_client_rating_rule_needs_a_low_rating_and_enough_reviews(): void
    {
        $rules = app(UpworkHardRules::class);
        $fit = app(UpworkSettingsService::class)->settings()['fit'];

        $this->assertTrue($rules->evaluate($this->job(['client_rating' => 3.9, 'client_reviews_count' => 5]), $fit)->skips());
        $this->assertFalse($rules->evaluate($this->job(['client_rating' => 3.9, 'client_reviews_count' => 4]), $fit)->skips(), 'fewer reviews');
        $this->assertFalse($rules->evaluate($this->job(['client_rating' => null, 'client_reviews_count' => 12]), $fit)->skips(), 'no rating');
        $this->assertFalse($rules->evaluate($this->job(['client_rating' => 3.9, 'client_reviews_count' => null]), $fit)->skips(), 'unknown reviews');
        $this->assertFalse($rules->evaluate($this->job(['client_rating' => 4.0, 'client_reviews_count' => 50]), $fit)->skips(), 'exactly 4.0');
        $this->assertFalse($rules->evaluate($this->job(['client_rating' => 2.0, 'client_reviews_count' => 50]), [...$fit, 'client_rating_rule' => false])->skips(), 'rule off');
        $this->assertTrue($rules->evaluate($this->job(['client_rating' => 4.4, 'client_reviews_count' => 10]), [...$fit, 'min_client_rating' => 4.5, 'min_client_reviews' => 10])->skips(), 'edited numbers');
    }

    // --- Jobs page filters -------------------------------------------------------

    public function test_the_jobs_list_filters_by_category_payment_type_country_and_fit_score(): void
    {
        $content = $this->job(['title' => 'Content AU', 'client_country' => 'Australia']);
        $website = $this->job(['title' => 'Website US', 'client_country' => 'United States', 'job_type' => 'fixed', 'hourly_min' => null, 'hourly_max' => null, 'fixed_budget' => 2000, 'upwork_category_id' => $this->category('website')->id, 'track' => 'website']);
        $none = $this->job(['title' => 'Uncategorised', 'upwork_category_id' => null, 'track' => 'other']);
        foreach ([[$content, 80], [$website, 40]] as [$job, $score]) {
            $job->decisions()->create(['stage' => 'fit', 'outcome' => 'accept', 'fit_score' => $score, 'reason' => 'x', 'decided_at' => now()]);
        }
        $admin = $this->superAdmin();
        $titles = fn (string $query) => collect($this->actingAs($admin)->getJson('/admin/api/upwork/jobs?'.$query)->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        $this->assertSame(['Content AU'], $titles('category=content'));
        $this->assertSame(['Uncategorised'], $titles('category=none'));
        $this->assertSame(['Website US'], $titles('job_type=fixed'));
        $this->assertSame(['Content AU'], $titles('country=australia'));
        $this->assertSame(['Content AU'], $titles('fit_min=50&fit_max=100'));
        $this->assertSame(['Website US'], $titles('fit_max=50'));
        $this->actingAs($admin)->getJson('/admin/api/upwork/jobs?fit_min=60&fit_max=10')->assertUnprocessable();

        $response = $this->actingAs($admin)->getJson('/admin/api/upwork/jobs?category=website')->assertOk();
        $response->assertJsonPath('data.0.category.slug', 'website')->assertJsonPath('data.0.client.country', 'United States');
        $this->assertContains('Australia', $response->json('filters.countries'));
        $this->assertNotNull($none->id);
    }
}
