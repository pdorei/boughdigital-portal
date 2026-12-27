<?php

namespace App\Services\Clients;

use App\Enums\ActivityEvent;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Documents\DocumentService;
use App\Services\Notifications\PortalNotifier;
use App\Support\DocumentBlocks;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The questions of our content immersion document. Staff or the client answer
 * them; the answers are the document and the background for every brief.
 * They share clients.background with the internal notes, which never leave it.
 */
class ImmersionService
{
    public const DOCUMENT = 'Content immersion document';

    /** Section => key => question, as in the template. */
    public const QUESTIONS = [
        'Company' => [
            'company' => 'Can you quickly explain the company, how it formed, results to date, and what is perceived expectations in the next 12 to 24 months?',
            'objectives_short' => 'What are your short-term objectives for the company?', 'objectives_medium' => 'What are your medium-term objectives?', 'objectives_long' => 'What are your long-term objectives?',
            'industry' => 'What industry sector do you perceive yourselves to be in, and what have been the main developments over the last 12 months and how do you perceive these to change in the future?',
            'audience' => 'Who, specifically, is the target audience for what I will write?', 'problems' => 'How, specifically, does your product or service help solve their problems?',
            'website_audience' => 'Who is your website targeted at? What identifies them as your ideal customer?', 'country' => 'Which country is your website aimed at?',
            'conversion' => 'How does your target market generally interact and convert on your website? What is the normal process and funnelling path?',
        ],
        'Brand' => [
            'guidelines' => 'Do you have any brand guidelines?', 'value_proposition' => 'What is your primary value proposition? What makes you THE choice in your niche?',
            'brand_image' => 'What sort of tone and brand image do you wish to project? What sound of voice would you like for your website?', 'portrayal' => 'How would you like the content to be portrayed (in terms of tone of voice)?',
            'english' => 'Do you want US or British English language?', 'tones' => "What's your tone? Please select all that apply.",
        ],
        'Competitors' => ['usp' => "What's different about what you offer to your competitors? What do you feel is your most unique selling proposition (USP)?"],
        'Delivery' => ['format' => 'What format would you like the content delivered? Word? Straight on website?', 'success' => 'How will you know this project has been successful, and how will you judge the results?'],
    ];

    /** Under this key: the answers as the client gave them. */
    private const FROM_CLIENT = 'from_client';

    public const ENGLISH = ['Australian English', 'British English', 'US English'];

    public const TONES = ['Edgy', 'Enthusiastic', 'Formal', 'Frank', 'Friendly', 'Fun', 'Funny', 'Humorous', 'Informative', 'Irreverent', 'Matter of fact', 'Nostalgic', 'Passionate', 'Playful', 'Professional', 'Provocative', 'Quirky'];

    public function __construct(private ActivityLogger $activity, private DocumentService $documents, private TeamLeaderService $leaders, private PortalNotifier $notifier) {}

    /** @return array<string, array> */
    public static function rules(): array
    {
        return [...array_fill_keys(self::keys(), ['nullable', 'string', 'max:5000']), 'english' => ['nullable', Rule::in(self::ENGLISH)], 'tones' => ['nullable', 'array', 'list'], 'tones.*' => [Rule::in(self::TONES)]];
    }

    /**
     * The questions with their answers. Internal notes about the client are never part of it.
     * The client only sees what they answered themselves: words of our team are not released to them here.
     */
    public function show(Client $client, bool $forClient = false): array
    {
        $answers = $forClient ? $client->background[self::FROM_CLIENT] ?? [] : $client->background ?? [];

        return array_map(fn (string $section, array $questions) => ['section' => $section, 'questions' => array_map(fn (string $key, string $question) => [
            'key' => $key, 'question' => $question, 'answer' => $answers[$key] ?? null, 'options' => match ($key) {
                'english' => self::ENGLISH, 'tones' => self::TONES, default => null,
            },
        ], array_keys($questions), $questions)], array_keys(self::QUESTIONS), self::QUESTIONS);
    }

    public function save(Client $client, User $user, array $data): void
    {
        abort_unless($user->can('view', $client) && ClientProfileService::runsAccount($client, $user), 403);
        $this->store($client, $data);
        $this->activity->log(ActivityEvent::ClientUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => ['questionnaire']]);
    }

    /** The client answers in the portal, with the same switch that allows files. */
    public function saveAsClient(Client $client, User $user, array $data): void
    {
        abort_unless($user->hasPermission('portal.documents.upload', $client->workspace_id) && $user->grantedClients($client->workspace_id)->whereKey($client->id)->exists() && $client->allow_uploads, 403);
        DatabaseContext::forWorkspace($client->workspace_id, fn () => $this->store($client, $data, true));
        $this->activity->log(ActivityEvent::ClientUpdated, $client->workspace, $user, $client, ['name' => $client->name, 'fields' => ['questionnaire']]);
        $leader = $this->leaders->for($client);
        $this->notifier->send($client->workspace_id, $leader ? [$leader] : $this->notifier->managers($client->workspace_id), 'client.questionnaire', "{$client->name} answered questions about their business.", "clients/$client->slug?tab=Profile", $client->id.':'.now()->toDateString());
    }

    /** Only questions that were sent change, so two people do not undo each other's answers. */
    private function store(Client $client, array $data, bool $fromClient = false): void
    {
        $answers = Arr::only($data, self::keys());
        DB::transaction(function () use ($client, $answers, $fromClient): void {
            $locked = Client::query()->lockForUpdate()->findOrFail($client->id);
            $background = [...$locked->background ?? [], ...$answers];
            if ($fromClient) {
                $background[self::FROM_CLIENT] = array_filter([...$background[self::FROM_CLIENT] ?? [], ...$answers], filled(...));
            }
            $locked->update(['background' => array_filter($background, filled(...)) ?: null]);
        });
        $client->refresh();
    }

    /** What was answered, as background for a prompt; null when nothing was. */
    public function asText(Client $client): ?string
    {
        $lines = [];
        foreach (array_merge(...array_values(self::QUESTIONS)) as $key => $question) {
            if (filled($answer = $client->background[$key] ?? null)) {
                $lines[] = "$question\n".(is_array($answer) ? implode(', ', $answer) : $answer);
            }
        }

        return $lines ? implode("\n\n", $lines) : null;
    }

    /** The answers as our Word document. Questions without an answer say so. */
    public function document(Client $client, User $user): ClientDocument
    {
        abort_unless(ClientProfileService::runsAccount($client, $user), 403);
        if ($this->asText($client) === null) {
            throw ValidationException::withMessages(['questionnaire' => 'Answer at least one question first.']);
        }
        $blocks = new DocumentBlocks;
        foreach ($this->show($client) as $section) {
            $blocks->heading($section['section']);
            foreach ($section['questions'] as $row) {
                $blocks->heading($row['question'], 3)->text(is_array($row['answer']) ? implode(', ', $row['answer']) : ($row['answer'] ?? 'Not answered yet.'));
            }
        }
        $type = DocumentType::query()->firstOrCreate(['workspace_id' => $client->workspace_id, 'name' => self::DOCUMENT], ['method' => ClientProfileService::DOCUMENT_TYPES[self::DOCUMENT]]);

        return $this->documents->make($client, $user, $blocks, self::DOCUMENT.": $client->name", 'word', $client->folderOr('immersion'), $type);
    }

    /** @return list<string> */
    private static function keys(): array
    {
        return array_keys(array_merge(...array_values(self::QUESTIONS)));
    }
}
