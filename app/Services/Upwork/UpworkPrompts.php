<?php

namespace App\Services\Upwork;

use App\Models\PromptVersion;
use App\Models\UpworkJob;
use App\Models\User;
use App\Services\Ai\AiContext;
use App\Services\Ai\AiService;

/**
 * The three Upwork prompts. They live in the prompts table like every other
 * prompt: versioned, editable by a Super Admin and marked when verified.
 */
class UpworkPrompts
{
    public const NAMES = ['fit_check', 'cover_letter', 'screening_answers'];

    public function __construct(private AiService $ai) {}

    public function current(string $name): PromptVersion
    {
        return $this->ai->current("upwork.$name");
    }

    public function model(PromptVersion $version, string $name): string
    {
        return $this->ai->model($version, "upwork.$name");
    }

    /** Which prompt version a call used, and for which job. Upwork belongs to no workspace. */
    public function context(PromptVersion $version, UpworkJob $job): AiContext
    {
        return new AiContext(promptVersionId: $version->id, job: "upwork_job:{$job->id}");
    }

    /** @return array<string, string> */
    public function templates(): array
    {
        return collect(self::NAMES)->mapWithKeys(fn (string $name) => [$name => $this->current($name)->template])->all();
    }

    /**
     * A changed text becomes a new version; the instructions and model stay.
     *
     * @param  array<string, string>  $templates
     */
    public function save(array $templates, User $user): void
    {
        foreach (array_intersect(self::NAMES, array_keys($templates)) as $name) {
            $prompt = $this->ai->find("upwork.$name");

            if ($prompt->currentVersion->template !== $templates[$name]) {
                $this->ai->saveVersion($user, $prompt, [...$prompt->currentVersion->only(['system', 'model']), 'template' => $templates[$name]]);
            }
        }
    }
}
