<?php

namespace App\Services\Content;

use App\Enums\ActivityEvent;
use App\Enums\ContentCalendarStatus;
use App\Enums\DocumentFolder;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ContentCalendarEntry;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GoogleApi;
use App\Services\Documents\DocumentService;
use App\Support\ExcelFile;
use Illuminate\Validation\ValidationException;

/** The content calendar as a spreadsheet, with the columns the agency already uses for its clients. */
class CalendarExportService
{
    /** Layout => its name. The columns are in row(). */
    public const LAYOUTS = ['strategy' => 'Strategy calendar', 'keywords' => 'Keyword calendar', 'production' => 'Production tracker'];

    private const LIMIT = 5000;

    public function __construct(private ContentCalendarService $calendar, private ContentTypeService $types, private GoogleApi $google, private DocumentService $documents, private ActivityLogger $activity) {}

    public function file(Client $client, User $user, string $layout, array $filters = []): ExcelFile
    {
        return new ExcelFile($this->rows($client, $user, $layout, $filters), 'Content calendar');
    }

    /** A new sheet in the Google account of the workspace. Its link is kept with the client's documents. */
    public function sheet(Client $client, User $user, string $layout, array $filters = []): ClientDocument
    {
        abort_unless($user->can('link', [ClientDocument::class, $client]), 403);
        $rows = $this->rows($client, $user, $layout, $filters);
        $title = "Content calendar: $client->name, ".now()->format('j F Y');
        $cell = fn ($value) => ['userEnteredValue' => is_int($value) || is_float($value) ? ['numberValue' => $value] : ['stringValue' => (string) $value]];
        try {
            $sheet = $this->google->call($client->workspace_id, 'spreadsheets', 'POST', 'https://sheets.googleapis.com/v4/spreadsheets', [
                'query' => ['fields' => 'spreadsheetId,spreadsheetUrl'],
                'json' => ['properties' => ['title' => $title], 'sheets' => [[
                    'properties' => ['title' => 'Content calendar', 'gridProperties' => ['frozenRowCount' => 1]],
                    'data' => [['startRow' => 0, 'startColumn' => 0, 'rowData' => array_map(fn (array $row) => ['values' => array_map($cell, $row)], $rows)]],
                ]]],
            ], writes: true);
        } catch (ConnectorException $exception) {
            throw ValidationException::withMessages(['google' => $exception->getMessage()]);
        }

        return $this->documents->link($client, $user, ['title' => $title, 'external_url' => $sheet['spreadsheetUrl'], 'folder' => DocumentFolder::Content, 'document_type' => 'Content calendar']);
    }

    /** @return list<list<string|int|null>> the first row is the heading */
    public function rows(Client $client, User $user, string $layout, array $filters = []): array
    {
        abort_unless($user->can('viewAny', [ContentCalendarEntry::class, $client]), 403);
        $entries = $this->calendar->forExport($client, $user, $filters, self::LIMIT);
        $figures = $client->trackedKeywords()->whereIn('keyword', $entries->pluck('target_keyword')->filter()->map(fn ($keyword) => mb_strtolower(trim($keyword)))->unique())->get(['keyword', 'volume', 'difficulty'])->keyBy('keyword');
        // Links and texts of a piece only for people who may open pieces; pillars likewise.
        $articles = $user->hasPermission('delivery.articles.view', $client->workspace_id);
        $pillars = $user->hasPermission('delivery.pillars.view', $client->workspace_id);
        $rows = $entries->map(function (ContentCalendarEntry $entry) use ($layout, $figures, $articles, $pillars) {
            $known = $figures[mb_strtolower(trim((string) $entry->target_keyword))] ?? null;

            return $this->row($layout, $entry, [
                'volume' => $entry->search_volume ?? $known?->volume, 'difficulty' => $entry->keyword_difficulty ?? $known?->difficulty,
                'article' => $articles ? $entry->article : null, 'pillar' => $pillars ? $entry->pillar?->name : null,
                'type' => $this->types->label($entry->workspace_id, $entry->content_type->value),
            ]);
        });
        $this->activity->log(ActivityEvent::CalendarExported, $client->workspace, $user, $client, ['name' => $client->name, 'layout' => self::LAYOUTS[$layout], 'rows' => $rows->count()]);

        return [array_keys($this->row($layout, new ContentCalendarEntry(['status' => ContentCalendarStatus::Planned]), ['volume' => null, 'difficulty' => null, 'article' => null, 'pillar' => null, 'type' => null])), ...$rows->map(fn (array $row) => array_values($row))->all()];
    }

    /** @return list<array{value: string, label: string}> */
    public static function layouts(): array
    {
        return array_map(fn (string $value, string $label) => compact('value', 'label'), array_keys(self::LAYOUTS), self::LAYOUTS);
    }

    /** @return array<string, string|int|null> heading => value */
    private function row(string $layout, ContentCalendarEntry $entry, array $more): array
    {
        $day = fn ($date) => $date?->format('d/m/Y');
        $article = $more['article'];
        $title = $entry->meta_title ?: $article?->meta_title;
        $description = $entry->meta_description ?: $article?->meta_description;
        $words = $article?->word_count ?: null;
        $keywords = implode(', ', $entry->secondary_keywords ?? []);

        return match ($layout) {
            'production' => [
                'Status' => $entry->status->label(), 'Primary Category' => $more['pillar'], 'Secondary Category' => $entry->topic, 'Page Title' => $entry->title, 'Primary Keyword' => $entry->target_keyword,
                'Search Volume' => $more['volume'], 'Keyword Difficulty' => $more['difficulty'], 'Surfer/Semrush Link' => $entry->optimisation_url, 'Actual Word Count' => $words, 'Google Doc' => $article?->draft_doc_url,
                'Publish Date' => $day($entry->publish_date), 'Live url' => $article?->published_url,
            ],
            'keywords' => [
                'Status' => $entry->status->label(), 'Month' => ($entry->publish_date ?? $entry->due_date)?->format('F Y'), 'Focus Keyword' => $entry->target_keyword, 'MV' => $more['volume'], 'KD' => $more['difficulty'],
                'Related Keywords' => $keywords, 'Content Title' => $entry->title, 'Notes' => $entry->notes, 'Meta Title' => $title, 'Character Count (60)' => $title ? mb_strlen($title) : null,
                'Meta Description' => $description, 'Character count (160)' => $description ? mb_strlen($description) : null, 'Google Doc Link' => $article?->draft_doc_url, 'URL' => $article?->published_url,
                'SurferSEO' => $entry->optimisation_url, 'Published Date' => $day($article?->published_at ?? $entry->publish_date), 'Deliverable / Format' => $more['type'],
                // Filled in by hand in the sheet: links to the posts.
                'FB' => null, 'LI' => null, 'BD' => null,
            ],
            default => [
                'Status' => $entry->status->label(), 'Title' => $entry->title, 'Content Format' => $more['type'], 'Content Pillar' => $more['pillar'], 'Target Persona' => $entry->persona,
                'Target Keywords' => implode(', ', array_filter([$entry->target_keyword, $keywords])), 'Search Volume' => $more['volume'], 'Keyword Difficulty' => $more['difficulty'], 'Business Goal' => $entry->business_goal,
                'Funnel Stage' => $entry->funnel_stage?->label(), 'Publication Date' => $day($entry->publish_date), 'Assigned To' => $entry->writer?->name, 'Word Count Target' => $entry->word_target ?? $article?->word_target,
                'Internal Links To' => $entry->internal_links, 'FAQ Required' => $entry->faq, 'Schema Markup' => $entry->schema_markup, 'Notes' => $entry->notes,
            ],
        };
    }
}
