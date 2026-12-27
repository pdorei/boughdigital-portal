<?php

namespace App\Console\Commands;

use App\Enums\UpworkJobType;
use App\Models\PromptVersion;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Services\Ai\AiContext;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Anthropic\ClaudeException;
use App\Services\Upwork\ContactDetailsSanitizer;
use App\Services\Upwork\UpworkFitService;
use App\Services\Upwork\UpworkPrompts;
use App\Services\Upwork\UpworkProposalService;
use App\Services\Upwork\UpworkSettingsService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * One test of scoring and one letter with Claude, with an invented job and an invented profile. Nothing of Upwork and
 * nothing of our own profile is used, and no job or proposal is saved. Without --live it only shows what would be sent.
 */
#[Signature('upwork:try-claude {--live : Really ask Claude. This costs money and needs a key on Connections}')]
#[Description('Test Upwork scoring and one letter with an invented job and profile')]
class TryUpworkClaude extends Command
{
    private const SCORE_TOKENS = 4000;

    private const LETTER_TOKENS = 8000;

    private const PROFILE = [
        'profile' => 'Sam Example, an invented freelance writer. Writes long articles for garden and home companies. Works alone, about 20 hours a week.',
        'won_proposals' => 'none',
        'samples' => '- How to choose a garden fence (article): invented sample',
    ];

    public function handle(ClaudeClient $claude, UpworkPrompts $prompts, UpworkFitService $fit, UpworkProposalService $proposals, UpworkSettingsService $settings, ContactDetailsSanitizer $sanitizer): int
    {
        return DatabaseContext::forPlatform(function () use ($claude, $prompts, $fit, $proposals, $settings, $sanitizer): int {
            $job = $this->job();
            $categories = collect([$job->category]);
            [$score, $letter] = [$prompts->current('fit_check'), $prompts->current('cover_letter')];
            [$scoreModel, $letterModel] = [$prompts->model($score, 'fit_check'), $prompts->model($letter, 'cover_letter')];
            $scorePrompt = $fit->prompt($score->template, $job, $categories);
            $letterPrompt = fn (string $reason): string => $proposals->letterPrompt($letter->template, $job, self::PROFILE, '$40.00 per hour', $reason);

            // About three characters for a token is on the safe side.
            $most = $claude->estimateCost($scoreModel, intdiv(mb_strlen($score->system.$scorePrompt), 3), self::SCORE_TOKENS)
                + $claude->estimateCost($letterModel, intdiv(mb_strlen($letter->system.$letterPrompt('')), 3), self::LETTER_TOKENS);
            $cost = '$'.number_format($most, 2);

            if (! $this->option('live')) {
                $this->line("1. Scoring, with $scoreModel:\n\n$scorePrompt\n");
                $this->line("2. Letter, with $letterModel:\n\n{$letterPrompt('(the reason from step 1)')}\n");
                $this->info("Nothing was sent. With --live this makes 2 calls and costs at most about $cost.");

                return self::SUCCESS;
            }
            if (! $this->confirm("This asks Claude 2 questions about an invented job and costs at most about $cost. Go on?")) {
                return self::SUCCESS;
            }

            try {
                $answer = $claude->message($scoreModel, $score->system, $scorePrompt, $fit->schema($categories), self::SCORE_TOKENS, 'upwork.trial', $this->record($score));
                $result = $fit->validate($answer->json());
                if ($result === null) {
                    $this->error('FAIL. Claude answered, but not in the expected form. In the portal this job would go to Review.');

                    return self::FAILURE;
                }
                $outcome = $fit->outcome($result['score'], $result['outcome'], $settings->settings()['fit']);
                $this->info("PASS. Score {$result['score']}, the portal would decide: {$outcome->value}. {$result['reason']}");

                $text = $claude->message($letterModel, $letter->system, $letterPrompt($result['reason']), maxTokens: self::LETTER_TOKENS, purpose: 'upwork.trial', context: $this->record($letter));
            } catch (ClaudeException $exception) {
                $this->error('FAIL. '.$exception->getMessage());

                return self::FAILURE;
            }

            $clean = $sanitizer->sanitize($proposals->clean($text->text));
            $flags = [...array_filter([ContactDetailsSanitizer::flag('cover letter', $clean['removed'])]), ...$proposals->qualityFlags($clean['text'])];
            $this->line("\n{$clean['text']}\n");
            $flags === [] ? $this->info('PASS. The letter has the right length and no contact details or promises.') : $this->warn('LOOK AT THIS. '.implode(' ', $flags));
            $this->line('Compare the letter with the invented profile: it may not claim anything that is not there.');
            $this->line('Cost: $'.number_format($answer->costUsd + $text->costUsd, 4).'. No job or proposal was saved.');

            return self::SUCCESS;
        });
    }

    private function record(PromptVersion $version): AiContext
    {
        return new AiContext(promptVersionId: $version->id, job: 'upwork_trial');
    }

    /** Lives in memory only. */
    private function job(): UpworkJob
    {
        $job = new UpworkJob([
            'title' => 'Writer for a garden company blog (invented test job)',
            'description' => Str::squish('We are an invented company that sells garden fences. We need two articles of 1,200 words a month about fences, gates and
                garden privacy. We send the topics. Please tell us how you would start and show one similar article. Long-term work if the first month goes well.'),
            'job_type' => UpworkJobType::Hourly, 'hourly_min' => 30, 'hourly_max' => 50, 'experience_level' => 'expert', 'duration' => '3 to 6 months',
            'skills' => ['Article writing', 'SEO writing'], 'proposals_count' => 8, 'client_country' => 'Australia', 'client_payment_verified' => true,
            'client_total_spent' => 12000, 'client_rating' => 4.9, 'client_reviews_count' => 11,
        ]);

        return $job->setRelation('category', new UpworkCategory(['name' => 'Content writing', 'slug' => 'content', 'description' => 'Articles and blog posts.', 'good_fit' => ['Regular articles'], 'not_a_fit' => ['Academic work'], 'proposal_guidance' => 'Name one idea for the first article.']));
    }
}
