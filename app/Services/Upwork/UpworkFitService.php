<?php

namespace App\Services\Upwork;

use App\Enums\UpworkDecisionOutcome;
use App\Enums\UpworkDecisionStage;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Models\UpworkJobDecision;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Anthropic\ClaudeException;
use Illuminate\Support\Collection;

/**
 * Decides whether a new job is worth a proposal: hard rules in code first,
 * then a Claude fit check whose JSON is validated here. Anything Claude cannot
 * answer cleanly (not connected, over budget, invalid JSON) goes to review.
 *
 * Claude only sees the ENABLED categories and picks one (category_slug) or
 * "none". "none", or a slug that is not an enabled category, skips the job.
 * The chosen category is stored on the job, so the proposal uses that
 * category's guidance. Without any enabled category every job is skipped.
 */
class UpworkFitService
{
    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'category_slug' => ['type' => 'string', 'description' => 'The slug of the one category this job belongs to, or "none".'],
            'score' => ['type' => 'integer', 'description' => 'Fit from 0 (no fit) to 100 (ideal).'],
            'outcome' => ['type' => 'string', 'enum' => ['accept', 'review', 'skip']],
            'reason' => ['type' => 'string', 'description' => 'One or two sentences explaining the score.'],
            'sector' => ['type' => 'string', 'description' => "The client's industry or sector."],
            'deliverables' => ['type' => 'array', 'items' => ['type' => 'string']],
            'ongoing' => ['type' => 'boolean', 'description' => 'Whether the work is likely to be ongoing.'],
            'red_flags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['category_slug', 'score', 'outcome', 'reason', 'sector', 'deliverables', 'ongoing', 'red_flags'],
        'additionalProperties' => false,
    ];

    private const OUTCOME_ORDER = ['skip' => 0, 'review' => 1, 'accept' => 2];

    public function __construct(
        private UpworkSettingsService $settings,
        private ClaudeClient $claude,
        private UpworkPromptBuilder $prompts,
        private UpworkPrompts $versions,
        private UpworkHardRules $rules,
    ) {}

    /**
     * Scores a job that is still "new". Returns the decision, plus the Claude
     * tokens used so the run can record them.
     *
     * @return array{decision: UpworkJobDecision, tokens: int}
     */
    public function evaluate(UpworkJob $job): array
    {
        $settings = $this->settings->settings();
        $rules = $this->rules->evaluate($job, $settings['fit'], UpworkSearchFilters::effective($settings, $job->category));

        if ($rules->skips()) {
            return ['decision' => $this->decide($job, UpworkDecisionStage::Rules, UpworkDecisionOutcome::Skip, $rules->skipReason, ruleResult: 'fail'), 'tokens' => 0];
        }

        $categories = UpworkCategory::query()->enabled()->ordered()->get();

        if ($categories->isEmpty()) {
            return ['decision' => $this->decide($job, UpworkDecisionStage::System, UpworkDecisionOutcome::Skip, 'No Upwork category is enabled.'), 'tokens' => 0];
        }

        $ruleResult = $rules->needsReview() ? 'review' : 'pass';
        $ruleNote = $rules->needsReview() ? ' '.implode(' ', $rules->reviewReasons) : '';

        $version = $this->versions->current('fit_check');

        try {
            $response = $this->claude->message(
                model: $this->versions->model($version, 'fit_check'),
                system: $version->system,
                prompt: $this->prompt($version->template, $job, $categories),
                schema: $this->schema($categories),
                maxTokens: 4000,
                purpose: 'upwork.fit_check',
                context: $this->versions->context($version, $job),
            );
        } catch (ClaudeException $exception) {
            return ['decision' => $this->decide($job, UpworkDecisionStage::Fit, UpworkDecisionOutcome::Review, 'Fit check unavailable: '.$exception->getMessage().$ruleNote, ruleResult: $ruleResult), 'tokens' => 0];
        }

        $fit = $this->validate($response->json());

        if ($fit === null) {
            return ['decision' => $this->decide($job, UpworkDecisionStage::Fit, UpworkDecisionOutcome::Review, 'The fit check returned invalid JSON, so the job needs a manual decision.'.$ruleNote, ruleResult: $ruleResult, analysis: ['model' => $response->model]), 'tokens' => $response->totalTokens()];
        }

        $category = $this->chosenCategory($fit['category_slug'], $job, $categories);

        if ($category === null) {
            $reason = $fit['category_slug'] === 'none' || $fit['category_slug'] === null
                ? 'Not in any enabled category. '.$fit['reason']
                : 'Claude chose "'.mb_substr((string) $fit['category_slug'], 0, 60).'", which is not an enabled category. '.$fit['reason'];

            return ['decision' => $this->decide($job, UpworkDecisionStage::Fit, UpworkDecisionOutcome::Skip, $reason.$ruleNote, ruleResult: $ruleResult, score: $fit['score'], redFlags: $fit['red_flags'], analysis: [
                'category_slug' => $fit['category_slug'], 'claude_outcome' => $fit['outcome'], 'model' => $response->model,
            ]), 'tokens' => $response->totalTokens()];
        }

        if ($job->upwork_category_id !== $category->id) {
            $job->forceFill(['upwork_category_id' => $category->id, 'track' => $category->slug])->save();
            $job->setRelation('category', $category);
        }

        $outcome = $this->outcome($fit['score'], $fit['outcome'], $settings['fit']);

        // An unknown or unverified payment status may lower an accept to review, never to skip.
        if ($rules->needsReview() && $outcome === UpworkDecisionOutcome::Accept) {
            $outcome = UpworkDecisionOutcome::Review;
        }

        $decision = $this->decide(
            $job,
            UpworkDecisionStage::Fit,
            $outcome,
            $fit['reason'].$ruleNote,
            ruleResult: $ruleResult,
            score: $fit['score'],
            redFlags: $fit['red_flags'],
            analysis: [
                'category_slug' => $category->slug,
                'claude_outcome' => $fit['outcome'],
                'sector' => $fit['sector'],
                'deliverables' => $fit['deliverables'],
                'ongoing' => $fit['ongoing'],
                'model' => $response->model,
            ],
        );

        return ['decision' => $decision, 'tokens' => $response->totalTokens()];
    }

    /** The check broke off (a time limit, a restart): a person decides, so the job is not lost. */
    public function brokeOff(UpworkJob $job): UpworkJobDecision
    {
        return $this->decide($job, UpworkDecisionStage::Fit, UpworkDecisionOutcome::Review, 'The fit check stopped before it was finished, so the job needs a manual decision.');
    }

    /**
     * Returns the normalised fit result, or null if Claude's answer does not
     * match the expected shape.
     *
     * @param  array<string, mixed>|null  $data
     * @return array{category_slug: ?string, score: int, outcome: string, reason: string, sector: ?string, deliverables: list<string>, ongoing: bool, red_flags: list<string>}|null
     */
    public function validate(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        $score = $data['score'] ?? null;
        $valid = is_int($score) && $score >= 0 && $score <= 100
            && in_array($data['outcome'] ?? null, array_keys(self::OUTCOME_ORDER), true)
            && is_string($data['reason'] ?? null) && trim($data['reason']) !== ''
            && (! isset($data['sector']) || is_string($data['sector']))
            && is_array($data['deliverables'] ?? null) && array_is_list($data['deliverables'])
            && is_bool($data['ongoing'] ?? null)
            && is_array($data['red_flags'] ?? null) && array_is_list($data['red_flags']);

        if (! $valid) {
            return null;
        }

        $strings = fn (array $items) => array_values(array_map(fn ($item) => mb_substr(trim((string) $item), 0, 300), array_filter($items, 'is_string')));

        $slug = isset($data['category_slug']) && is_string($data['category_slug']) ? strtolower(trim($data['category_slug'])) : null;

        return [
            'category_slug' => $slug === '' ? null : $slug,
            'score' => $score,
            'outcome' => $data['outcome'],
            'reason' => mb_substr(trim($data['reason']), 0, 1000),
            'sector' => isset($data['sector']) ? mb_substr($data['sector'], 0, 120) : null,
            'deliverables' => $strings($data['deliverables']),
            'ongoing' => $data['ongoing'],
            'red_flags' => $strings($data['red_flags']),
        ];
    }

    /**
     * The enabled category Claude chose. A missing answer keeps the job's
     * current category when it is enabled; "none" or anything else is null.
     *
     * @param  Collection<int, UpworkCategory>  $categories
     */
    private function chosenCategory(?string $slug, UpworkJob $job, Collection $categories): ?UpworkCategory
    {
        if ($slug === null) {
            return $categories->firstWhere('id', $job->upwork_category_id);
        }

        return $slug === 'none' ? null : $categories->firstWhere('slug', $slug);
    }

    /**
     * @param  Collection<int, UpworkCategory>  $categories
     * @return array<string, mixed>
     */
    public function schema(Collection $categories): array
    {
        $schema = self::SCHEMA;
        $schema['properties']['category_slug']['enum'] = [...$categories->pluck('slug')->all(), 'none'];

        return $schema;
    }

    /**
     * The fit prompt with the enabled categories. Templates saved before
     * categories existed have no {{categories}}: the list is appended.
     *
     * @param  Collection<int, UpworkCategory>  $categories
     */
    public function prompt(string $template, UpworkJob $job, Collection $categories): string
    {
        $list = $categories->map(fn (UpworkCategory $category) => collect([
            "- {$category->name} (category_slug: {$category->slug})".($category->description ? ': '.$category->description : ''),
            $category->good_fit ? '  Good fit: '.implode('; ', $category->good_fit) : null,
            $category->not_a_fit ? '  Not a fit: '.implode('; ', $category->not_a_fit) : null,
        ])->filter()->implode("\n"))->implode("\n");

        $prompt = $this->prompts->render($template, [
            'categories' => $list,
            'track' => $job->category?->name ?? (string) $job->track,
            'job' => $this->prompts->jobSummary($job),
        ]);

        return str_contains($template, '{{categories}}')
            ? $prompt
            : $prompt."\n\nCategories (answer category_slug with one of these slugs, or \"none\"):\n".$list;
    }

    /**
     * The score sets the outcome through the cut-offs; Claude's own outcome
     * can only make it more cautious, never less.
     *
     * @param  array<string, mixed>  $fit
     */
    public function outcome(int $score, string $claudeOutcome, array $fit): UpworkDecisionOutcome
    {
        $byScore = match (true) {
            $score >= (int) $fit['auto_accept_score'] => 'accept',
            $score >= (int) $fit['review_score'] => 'review',
            default => 'skip',
        };

        $final = self::OUTCOME_ORDER[$claudeOutcome] < self::OUTCOME_ORDER[$byScore] ? $claudeOutcome : $byScore;

        return UpworkDecisionOutcome::from($final);
    }

    /**
     * @param  list<string>  $redFlags
     * @param  array<string, mixed>  $analysis
     */
    private function decide(
        UpworkJob $job,
        UpworkDecisionStage $stage,
        UpworkDecisionOutcome $outcome,
        string $reason,
        ?string $ruleResult = null,
        ?int $score = null,
        array $redFlags = [],
        array $analysis = [],
    ): UpworkJobDecision {
        $decision = $job->decisions()->create([
            'stage' => $stage,
            'rule_result' => $ruleResult,
            'fit_score' => $score,
            'outcome' => $outcome,
            'reason' => $reason,
            'red_flags' => $redFlags ?: null,
            'analysis' => $analysis ?: null,
            'decided_at' => now(),
        ]);

        $job->forceFill(['status' => $outcome->jobStatus()])->save();

        return $decision;
    }
}
