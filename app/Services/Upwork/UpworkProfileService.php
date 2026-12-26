<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Models\UpworkJob;
use App\Models\UpworkSample;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Str;

/**
 * The freelancer profile used when writing proposals (Upwork > Profile):
 * a summary of skills and experience, and up to 5 proposals that won work.
 * Stored in the Upwork settings under "profile". The work samples library
 * is UpworkSampleService.
 *
 * context() is what the cover-letter and screening prompts receive:
 * {{profile}}, {{won_proposals}} (up to 2, the job's category first) and
 * {{samples}} (up to 3 client-safe samples matched by the category's
 * sample_tags). Each is "none" when there is nothing to give.
 */
class UpworkProfileService
{
    public const MAX_WON_PROPOSALS = 5;

    public const PROMPT_WON_PROPOSALS = 2;

    /** Each won proposal is cut to this length in a prompt. */
    private const WON_PROPOSAL_PROMPT_CHARS = 3000;

    public function __construct(
        private UpworkSettingsService $settings,
        private UpworkSampleService $samples,
        private ActivityLogger $activity,
    ) {}

    /**
     * @return array{summary: string, won_proposals: list<array{title: string, category: ?string, text: string}>}
     */
    public function get(): array
    {
        $profile = (array) $this->settings->get('profile', []);

        return [
            'summary' => (string) ($profile['summary'] ?? ''),
            'won_proposals' => array_values(array_map(fn (array $item) => [
                'title' => (string) ($item['title'] ?? ''),
                'category' => filled($item['category'] ?? null) ? (string) $item['category'] : null,
                'text' => (string) ($item['text'] ?? ''),
            ], array_filter((array) ($profile['won_proposals'] ?? []), 'is_array'))),
        ];
    }

    /**
     * @param  array{summary?: ?string, won_proposals?: list<array{title?: ?string, category?: ?string, text: string}>}  $data  validated
     * @return array{summary: string, won_proposals: list<array{title: string, category: ?string, text: string}>}
     */
    public function update(array $data, User $user): array
    {
        $current = $this->get();
        $profile = [
            'summary' => array_key_exists('summary', $data) ? trim((string) $data['summary']) : $current['summary'],
            'won_proposals' => array_key_exists('won_proposals', $data)
                ? array_values(array_map(fn (array $item) => [
                    'title' => trim((string) ($item['title'] ?? '')),
                    'category' => filled($item['category'] ?? null) ? (string) $item['category'] : null,
                    'text' => trim((string) $item['text']),
                ], $data['won_proposals'] ?? []))
                : $current['won_proposals'],
        ];

        $this->settings->replaceSection('profile', $profile);

        // Counts only: profile and proposal text are not copied into the activity log.
        $this->activity->log(ActivityEvent::UpworkProfileUpdated, null, $user, null, [
            'summary_set' => $profile['summary'] !== '',
            'won_proposals' => count($profile['won_proposals']),
        ]);

        return $this->get();
    }

    /**
     * @return array{profile: string, won_proposals: string, samples: string, sample_ids: list<int>}
     */
    public function context(UpworkJob $job): array
    {
        $profile = $this->get();
        $slug = $job->category?->slug ?? $job->track;

        $won = collect($profile['won_proposals'])
            ->filter(fn (array $item) => $item['text'] !== '')
            ->sortBy(fn (array $item) => $item['category'] !== null && $item['category'] === $slug ? 0 : ($item['category'] === null ? 1 : 2))
            ->take(self::PROMPT_WON_PROPOSALS)
            ->values();

        $samples = $this->samples->forCategory($job->category);

        return [
            'profile' => $profile['summary'] !== '' ? $profile['summary'] : 'none',
            'won_proposals' => $won->isEmpty() ? 'none' : $won->map(fn (array $item, int $index) => sprintf(
                "--- Won proposal %d%s ---\n%s",
                $index + 1,
                $item['title'] !== '' ? ': '.$item['title'] : '',
                Str::limit($item['text'], self::WON_PROPOSAL_PROMPT_CHARS),
            ))->implode("\n\n"),
            'samples' => $samples->isEmpty() ? 'none' : $samples->map(fn (UpworkSample $sample) => '- '.$sample->title.' ('.$sample->format->label().')'.($sample->result ? ': '.$sample->result : ''))->implode("\n"),
            'sample_ids' => $samples->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }
}
