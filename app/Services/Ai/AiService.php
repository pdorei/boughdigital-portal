<?php

namespace App\Services\Ai;

use App\Enums\ActivityEvent;
use App\Models\Client;
use App\Models\Prompt;
use App\Models\PromptVersion;
use App\Models\User;
use App\Services\Anthropic\ClaudeClient;
use App\Services\Anthropic\ClaudeException;
use App\Services\Audit\ActivityLogger;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Facades\DB;

/** Runs a stored prompt through Claude and records which version was used and for whom. */
class AiService
{
    private ?int $usedVersionId = null;

    public function __construct(private ClaudeClient $claude, private ActivityLogger $activity) {}

    /** The prompt version behind the last answer, for the record it leads to. */
    public function usedVersionId(): ?int
    {
        return $this->usedVersionId;
    }

    public function isAvailable(): bool
    {
        return $this->claude->isConfigured() && $this->claude->budgetRemaining() > 0;
    }

    /** @throws ClaudeException */
    public function text(string $key, array $variables, int $workspaceId, ?Client $client = null, ?User $user = null, ?string $job = null, int $maxTokens = 4000, ?int $articleId = null): string
    {
        return $this->run($key, $variables, null, $workspaceId, $client, $user, $job, $maxTokens, $articleId);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     *
     * @throws ClaudeException
     */
    public function json(string $key, array $variables, array $schema, int $workspaceId, ?Client $client = null, ?User $user = null, ?string $job = null, int $maxTokens = 4000, ?int $articleId = null): array
    {
        $decoded = json_decode($this->run($key, $variables, $schema, $workspaceId, $client, $user, $job, $maxTokens, $articleId), true);

        if (! is_array($decoded)) {
            throw new ClaudeException(ClaudeException::REQUEST_FAILED, 'Claude returned an answer that could not be read.');
        }

        return $decoded;
    }

    private function run(string $key, array $variables, ?array $schema, int $workspaceId, ?Client $client, ?User $user, ?string $job, int $maxTokens, ?int $articleId): string
    {
        $version = $this->current($key);
        $this->usedVersionId = $version->id;

        return $this->claude->message(
            $this->model($version, $key),
            $version->system."\n\n".DefaultPrompts::HOUSE_STYLE,
            self::render($version->template, $variables),
            $schema,
            $maxTokens,
            $key,
            new AiContext($workspaceId, $client?->id, $user?->id, $version->id, $job, $articleId),
            // Long texts take minutes; they are only written by background jobs.
            $maxTokens > 5000 ? 270 : null,
        )->text;
    }

    /** The model somebody chose for this prompt; otherwise the strong one for strategy and audits, and the writing model for the rest. */
    public function model(PromptVersion $version, string $key): string
    {
        return $version->model ?: match (true) {
            in_array($key, DefaultPrompts::STRONG, true) => $this->claude->strongModel(),
            $key === 'upwork.fit_check' => $this->claude->fitModel(),
            default => $this->claude->proposalModel(),
        };
    }

    public function modelLabel(PromptVersion $version, string $key): string
    {
        $model = $this->model($version, $key);

        return config("services.anthropic.models.$model.label", $model);
    }

    /** Values cannot close the data block they are placed in. */
    public static function render(string $template, array $variables): string
    {
        return strtr($template, collect($variables)->mapWithKeys(fn ($value, $name) => [
            '{{'.$name.'}}' => str_ireplace(['<data>', '</data>'], '', (string) ($value ?? 'not known')),
        ])->all());
    }

    public function current(string $key): PromptVersion
    {
        return $this->find($key)->currentVersion;
    }

    public function find(string $key): Prompt
    {
        $prompt = Prompt::query()->with('currentVersion')->where('key', $key)->first();
        $default = DefaultPrompts::all()[$key] ?? abort(404);
        if ($prompt?->currentVersion && ! $this->isOutdated($prompt, $default)) {
            return $prompt;
        }

        return DatabaseContext::forPlatform(fn () => DB::transaction(function () use ($key, $default) {
            Prompt::query()->insertOrIgnore(['key' => $key, 'name' => $default['name'], 'description' => $default['description'], 'created_at' => now(), 'updated_at' => now()]);
            $prompt = Prompt::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            if (! $prompt->current_version_id || $this->isOutdated($prompt->load('currentVersion'), $default)) {
                $version = $prompt->versions()->create(['version' => (int) $prompt->versions()->max('version') + 1, 'system' => $default['system'], 'template' => $default['template'], 'is_default' => true]);
                $prompt->update(['current_version_id' => $version->id]);
            }

            return $prompt->load('currentVersion');
        }));
    }

    /** The portal's own text follows the portal. A version somebody saved is their choice and stays. */
    private function isOutdated(Prompt $prompt, array $default): bool
    {
        $version = $prompt->currentVersion;

        return $version->is_default && ($version->system !== $default['system'] || $version->template !== $default['template']);
    }

    /** Every prompt, creating the ones that have not been used yet. */
    public function catalogue(): array
    {
        return array_map(fn (string $key) => $this->find($key), array_keys(DefaultPrompts::all()));
    }

    /** Saving always adds a version; the previous text stays available for the runs that used it. */
    public function saveVersion(User $actor, Prompt $prompt, array $data): PromptVersion
    {
        abort_unless($actor->can('manage-platform-settings'), 403);

        return DB::transaction(function () use ($actor, $prompt, $data) {
            $prompt = Prompt::query()->lockForUpdate()->findOrFail($prompt->id);
            $version = $prompt->versions()->create([
                'version' => (int) $prompt->versions()->max('version') + 1,
                'system' => $data['system'], 'template' => $data['template'], 'model' => $data['model'] ?? null,
                'created_by' => $actor->id,
            ]);
            $prompt->update(['current_version_id' => $version->id]);
            $this->activity->log(ActivityEvent::PromptUpdated, null, $actor, $prompt, ['name' => $prompt->name, 'version' => $version->version]);

            return $version;
        });
    }

    /** Puts an earlier text back as a new version, so the history keeps its order. */
    public function restore(User $actor, Prompt $prompt, int $version): PromptVersion
    {
        return $this->saveVersion($actor, $prompt, $prompt->versions()->where('version', $version)->firstOrFail()->only(['system', 'template', 'model']));
    }

    public function verify(User $actor, Prompt $prompt): PromptVersion
    {
        abort_unless($actor->can('manage-platform-settings'), 403);
        $version = $prompt->currentVersion;
        $version->update(['verified_at' => now(), 'verified_by' => $actor->id]);
        $this->activity->log(ActivityEvent::PromptVerified, null, $actor, $prompt, ['name' => $prompt->name, 'version' => $version->version]);

        return $version;
    }
}
