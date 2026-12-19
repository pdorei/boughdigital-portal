<?php

namespace Tests\Concerns;

use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UserRole;
use App\Models\PlatformIntegration;
use App\Models\UpworkCategory;
use App\Models\User;
use App\Services\Upwork\Client\FakeUpworkClient;
use App\Services\Upwork\Client\UpworkClient;
use Illuminate\Support\Facades\Http;

trait UpworkFixtures
{
    protected const CLAUDE_KEY = 'sk-ant-test-SECRET-claude-key-0123456789';

    protected const UPWORK_TOKEN = 'upwork-SECRET-access-token-abcdef';

    protected const UPWORK_REFRESH = 'upwork-SECRET-refresh-token-ghijkl';

    protected const UPWORK_CLIENT_ID = 'test-client-id';

    protected const UPWORK_CLIENT_SECRET = 'test-client-SECRET';

    protected function superAdmin(): User
    {
        return User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    }

    protected function connectUpwork(): PlatformIntegration
    {
        return PlatformIntegration::query()->create([
            'provider' => PlatformIntegrationProvider::Upwork,
            'status' => IntegrationStatus::Connected,
            'credentials' => [
                'client_id' => self::UPWORK_CLIENT_ID,
                'client_secret' => self::UPWORK_CLIENT_SECRET,
                'access_token' => self::UPWORK_TOKEN,
                'refresh_token' => self::UPWORK_REFRESH,
                'expires_at' => now()->addHour()->getTimestamp(),
            ],
            // A passed schema check, so graphql-driver tests make no
            // introspection call unless they clear it on purpose.
            'settings' => ['account_name' => 'Robert Test', 'schema_check' => $this->passedSchemaCheck()],
            'connected_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function passedSchemaCheck(): array
    {
        return [
            'checked_at' => now()->toIso8601String(),
            'error' => null,
            'groups' => ['discovery' => ['ok' => true, 'missing' => []], 'apply' => ['ok' => true, 'missing' => []]],
        ];
    }

    /**
     * Sets the keywords of the seeded Content and Website categories. A
     * category without keywords is disabled.
     *
     * @param  list<string>  $content
     * @param  list<string>  $website
     */
    protected function useKeywords(array $content, array $website = [], bool $combined = false): void
    {
        foreach (['content' => $content, 'website' => $website] as $slug => $keywords) {
            $this->category($slug)->forceFill(['keywords' => $keywords, 'enabled' => $keywords !== [], 'combined_search' => $combined])->save();
        }
    }

    protected function category(string $slug): UpworkCategory
    {
        return UpworkCategory::query()->where('slug', $slug)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeCategory(string $slug, array $keywords, array $attributes = []): UpworkCategory
    {
        return UpworkCategory::query()->create([
            'name' => ucfirst(str_replace('-', ' ', $slug)), 'slug' => $slug, 'enabled' => true, 'sort_order' => 10,
            'keywords' => $keywords, 'combined_search' => true, ...$attributes,
        ]);
    }

    protected function connectClaude(float $cap = 50): PlatformIntegration
    {
        return PlatformIntegration::query()->create([
            'provider' => PlatformIntegrationProvider::Anthropic,
            'status' => IntegrationStatus::Connected,
            'credentials' => ['api_key' => self::CLAUDE_KEY],
            'settings' => ['model' => 'claude-sonnet-5-5', 'fit_model' => 'claude-haiku-5-5', 'monthly_cap_usd' => $cap],
            'connected_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     */
    protected function fakeUpwork(array $nodes, ?int $rateLimitAfter = null): FakeUpworkClient
    {
        $client = new FakeUpworkClient($nodes, $rateLimitAfter);
        $this->app->instance(UpworkClient::class, $client);

        return $client;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function node(string $id, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'ciphertext' => '~01'.$id,
            'title' => 'SEO content writer for SaaS blog',
            'description' => 'Ongoing SEO content writer needed for long-form articles.',
            'posted_minutes_ago' => 10,
            'experienceLevel' => 'EXPERT',
            'amount' => ['rawValue' => '0'],
            'hourlyBudgetMin' => ['rawValue' => '30'],
            'hourlyBudgetMax' => ['rawValue' => '50'],
            'skills' => [['name' => 'seo', 'prettyName' => 'SEO']],
            'totalApplicants' => 5,
            'client' => ['totalHires' => 5, 'totalPostedJobs' => 10, 'totalReviews' => 4, 'totalFeedback' => 4.9, 'verificationStatus' => 'VERIFIED', 'totalSpent' => ['rawValue' => '20000'], 'location' => ['country' => 'United States']],
            // Returned by the job-details call, not by search (see FakeUpworkClient).
            'details' => ['paymentVerified' => true],
        ], $overrides);
    }

    /**
     * A Claude Messages API response whose text is $text.
     *
     * @return array<string, mixed>
     */
    protected function claudeResponse(string $text, string $model = 'claude-haiku-5-5'): array
    {
        return [
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
        ];
    }

    protected function fakeClaude(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push($this->claudeResponse($text));
        }

        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    protected function coverLetter(int $words = 180): string
    {
        return trim(str_repeat('Your content plan needs steady articles that answer real buyer questions. ', (int) ceil($words / 11)));
    }
}
