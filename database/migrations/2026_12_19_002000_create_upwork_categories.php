<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable Upwork categories (replacing the fixed Content / WordPress
 * tracks), the category on each job, and the manual-check fields on runs.
 *
 * Additive only. Content and Website are seeded from the stored track
 * keywords (or the defaults), insert only. Existing jobs keep their `track`
 * value and get upwork_category_id from it: content -> content,
 * wordpress -> website.
 */
return new class extends Migration
{
    private const DEFAULT_KEYWORDS = [
        'content' => ['content writer', 'SEO content writing', 'blog writer', 'copywriting'],
        'wordpress' => ['wordpress developer', 'wordpress website', 'elementor', 'woocommerce'],
    ];

    public function up(): void
    {
        Schema::create('upwork_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            // Immutable once created: jobs and history refer to it.
            $table->string('slug', 60)->unique();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->jsonb('keywords')->nullable();
            $table->text('description')->nullable();
            $table->jsonb('good_fit')->nullable();
            $table->jsonb('not_a_fit')->nullable();
            $table->text('proposal_guidance')->nullable();
            $table->jsonb('sample_tags')->nullable();
            // Per-category overrides of the global search filters (null = use global).
            $table->jsonb('filters')->nullable();
            // One search per category with searchTerm_eq.orTerms_any instead of one per keyword.
            $table->boolean('combined_search')->default(true);
            $table->timestamps();
        });

        Schema::table('upwork_jobs', function (Blueprint $table): void {
            $table->foreignId('upwork_category_id')->nullable()->after('track')->constrained('upwork_categories')->restrictOnDelete();
            // Which search-filter rule let the job in: "filters" or "focus_country".
            $table->string('match_rule', 30)->nullable()->after('search_key');
            $table->index(['upwork_category_id', 'status']);
            $table->index('client_country');
        });

        Schema::table('upwork_runs', function (Blueprint $table): void {
            $table->foreignId('upwork_category_id')->nullable()->after('trigger')->constrained('upwork_categories')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->after('upwork_category_id')->constrained('users')->nullOnDelete();
            $table->timestamp('queued_at')->nullable()->after('requested_by');
            $table->boolean('compare_modes')->default(false)->after('queued_at');
        });

        $keywords = $this->storedKeywords();
        $now = now();

        $categories = [
            'content' => [
                'name' => 'Content', 'sort_order' => 1, 'keywords' => $keywords['content'],
                'description' => 'Writing work: SEO articles, blog posts, website copy and other long-form content.',
                'good_fit' => ['SEO articles and blog posts', 'Website and landing page copy', 'Ongoing content for a business'],
                'not_a_fit' => ['Academic or homework writing', 'Fake reviews', 'Unpaid test articles'],
                'proposal_guidance' => 'Mention relevant writing experience, how I research topics and keywords, and offer a short plan for the first pieces.',
                'sample_tags' => ['SEO', 'Blog', 'Copywriting'],
            ],
            'website' => [
                'name' => 'Website', 'sort_order' => 2, 'keywords' => $keywords['wordpress'],
                'description' => 'Website work: WordPress builds, fixes, Elementor and WooCommerce.',
                'good_fit' => ['WordPress sites and theme changes', 'Elementor page builds', 'WooCommerce stores and fixes'],
                'not_a_fit' => ['Large custom web apps that need a team', 'Non-WordPress platforms I do not work with'],
                'proposal_guidance' => 'Mention relevant WordPress work, ask one useful question about the site, and outline the first step.',
                'sample_tags' => ['WordPress', 'Elementor', 'WooCommerce'],
            ],
        ];

        foreach ($categories as $slug => $category) {
            DB::table('upwork_categories')->insertOrIgnore([
                'slug' => $slug,
                'enabled' => true,
                // Content and Website keep today's one-search-per-keyword behaviour.
                'combined_search' => false,
                'filters' => null,
                ...$category,
                'keywords' => json_encode($category['keywords']),
                'good_fit' => json_encode($category['good_fit']),
                'not_a_fit' => json_encode($category['not_a_fit']),
                'sample_tags' => json_encode($category['sample_tags']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $ids = DB::table('upwork_categories')->pluck('id', 'slug');

        foreach (['content' => 'content', 'wordpress' => 'website'] as $track => $slug) {
            DB::table('upwork_jobs')->where('track', $track)->whereNull('upwork_category_id')->update(['upwork_category_id' => $ids[$slug]]);
        }
    }

    public function down(): void
    {
        Schema::table('upwork_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('upwork_category_id');
            $table->dropConstrainedForeignId('requested_by');
            $table->dropColumn(['queued_at', 'compare_modes']);
        });

        Schema::table('upwork_jobs', function (Blueprint $table): void {
            $table->dropIndex(['upwork_category_id', 'status']);
            $table->dropIndex(['client_country']);
            $table->dropConstrainedForeignId('upwork_category_id');
            $table->dropColumn('match_rule');
        });

        Schema::dropIfExists('upwork_categories');
    }

    /**
     * The track keywords saved in the Upwork settings, or the defaults.
     *
     * @return array{content: list<string>, wordpress: list<string>}
     */
    private function storedKeywords(): array
    {
        $keywords = self::DEFAULT_KEYWORDS;

        try {
            $encrypted = Schema::hasTable('application_settings')
                ? DB::table('application_settings')->where('key', 'upwork')->value('encrypted_value')
                : null;
            $stored = $encrypted ? json_decode(Crypt::decryptString($encrypted), true) : [];
        } catch (Throwable) {
            $stored = [];
        }

        foreach (array_keys($keywords) as $track) {
            $list = $stored['tracks'][$track]['keywords'] ?? null;
            if (is_array($list) && $list !== []) {
                $keywords[$track] = array_values(array_filter(array_map('strval', $list)));
            }
        }

        return $keywords;
    }
};
