<?php

namespace App\Services\Connectors;

use App\Models\ClientIntegration;
use App\Models\ContentCalendarEntry;
use App\Services\Content\ContentCalendarService;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a client's Google Sheet and their content calendar the same. Titles,
 * keywords and dates can be changed on both sides; type,
 * writer, words, status and live address come from the portal only. What each side looked like after the last sync is
 * kept, so it is known who changed something. If both did, the portal wins.
 * Nothing is ever deleted, on either side.
 */
class TrackerSheetService
{
    /** field => [usual column name, may be changed in the sheet] */
    public const COLUMNS = ['id' => ['Portal ID', false], 'title' => ['Title', true], 'keyword' => ['Keyword', true], 'due' => ['Due date', true], 'publish' => ['Publish date', true], 'type' => ['Type', false], 'words' => ['Words', false], 'writer' => ['Writer', false], 'status' => ['Status', false], 'url' => ['Live URL', false]];

    /** Clients may read the sheet, so the writer is only filled in where somebody added the column. */
    private const ON_REQUEST = ['writer'];

    private const ATTRIBUTES = ['title' => 'title', 'keyword' => 'target_keyword', 'due' => 'due_date', 'publish' => 'publish_date'];

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    private const LINK = '~/spreadsheets/d/([\w-]{20,})~';

    public function __construct(private GoogleApi $google, private ContentCalendarService $calendar) {}

    public static function sheetId(string $link): string
    {
        return preg_match(self::LINK, $link, $match) ? $match[1] : throw new ConnectorException('Enter the link of the Google Sheet as the browser shows it.');
    }

    /** @return array{added: int, updated: int, written: int, problems: list<string>} */
    public function sync(ClientIntegration $integration): array
    {
        return Cache::lock("tracker:$integration->id", 300)->block(5, fn () => $this->run($integration->refresh()));
    }

    private function run(ClientIntegration $integration): array
    {
        $client = $integration->client;
        $setup = $integration->credentials ?? [];
        if (! preg_match(self::LINK, (string) ($setup['reference'] ?? ''), $match)) {
            throw new ConnectorException('The link does not point to a Google Sheet.');
        }
        $sheet = self::API.$match[1];
        $tab = filled($setup['tab'] ?? null) ? "'".str_replace("'", "''", $setup['tab'])."'!" : '';
        $rows = $this->google->call($client->workspace_id, 'spreadsheets', 'GET', "$sheet/values/".rawurlencode($tab.'A1:AZ5000'))['values'] ?? [];
        $headers = array_map(fn ($header) => mb_strtolower(trim((string) $header)), $rows[0] ?? []);
        $at = $cells = [];
        foreach (self::COLUMNS as $field => [$name]) {
            $wanted = trim((string) ($setup["column_$field"] ?? '')) ?: $name;
            $found = array_search(mb_strtolower($wanted), $headers, true);
            // An empty sheet gets every column; a filled one only the ID, which the sync cannot do without.
            if ($found === false && (($rows === [] && ! in_array($field, self::ON_REQUEST, true)) || $field === 'id')) {
                $found = max(count($headers), $at ? max($at) + 1 : 0);
                $headers[$found] = mb_strtolower($wanted);
                $cells[] = [0, $found, $wanted];
            }
            if ($found !== false) {
                $at[$field] = $found;
            }
        }
        if (! isset($at['title'])) {
            throw new ConnectorException('The sheet has no title column. Name it in the settings of this connection.');
        }

        $entries = $client->calendarEntries()->with(['article:id,stage,published_url,word_count', 'writer:id,name'])->orderBy('id')->limit(4000)->get()->keyBy('id');
        $before = $integration->settings['snapshot'] ?? [];
        $after = [];
        $result = ['added' => 0, 'updated' => 0, 'written' => 0, 'problems' => []];
        $listed = [];
        foreach ($rows as $row) {
            $listed[(int) ($row[$at['id']] ?? 0)] = true;
        }
        $done = [];
        foreach (array_slice($rows, 1, null, true) as $number => $row) {
            $cell = fn (string $field) => isset($at[$field]) ? trim((string) ($row[$at[$field]] ?? '')) : null;
            $line = $number + 1;
            $id = $cell('id');
            if ($id === '' && $cell('title') === '') {
                continue;
            }
            if ($id !== '' && (! ctype_digit($id) || ! isset($entries[(int) $id]) || isset($done[(int) $id]))) {
                $result['problems'][] = ! ctype_digit($id) || ! isset($entries[(int) $id]) ? "Row $line belongs to no entry in the portal." : "Row $line repeats the ID of another row.";

                continue;
            }
            $sheetValues = [];
            foreach (array_keys(self::ATTRIBUTES) as $field) {
                if (! isset($at[$field])) {
                    continue;
                }
                $value = in_array($field, ['due', 'publish'], true) ? $this->day($cell($field)) : mb_substr($cell($field), 0, 255);
                if ($value === null || ($field === 'title' && $value === '')) {
                    $result['problems'][] = $field === 'title' ? "Row $line has no title." : "Row $line has a date that cannot be read.";

                    continue;
                }
                $sheetValues[$field] = $value;
            }
            if ($id === '') {
                if (! isset($sheetValues['title'])) {
                    continue;
                }
                // Also finds an entry whose ID could not be written the last time.
                $entry = $entries->first(fn (ContentCalendarEntry $entry) => ! isset($listed[$entry->id]) && ! isset($done[$entry->id]) && $entry->title === $sheetValues['title']);
                if (! $entry) {
                    $entry = $this->calendar->create($client, null, $this->attributes($sheetValues), 'google_sheet');
                    $entries[$entry->id] = $entry;
                    $result['added']++;
                }
                $cells[] = [$number, $at['id'], (string) $entry->id];
                $base = $sheetValues;
            } else {
                $entry = $entries[(int) $id];
                $base = $before[$entry->id] ?? null;
            }
            $done[$entry->id] = true;

            $portal = $this->values($entry);
            $take = [];
            foreach ($sheetValues as $field => $value) {
                if ($value === $portal[$field]) {
                    continue;
                }
                $known = $base[$field] ?? null;
                $changedHere = $known !== null ? $portal[$field] !== $known : $portal[$field] !== '';
                if (! $changedHere && $value !== $known) {
                    $take[$field] = $value;
                }
            }
            if ($take) {
                $entry = $this->calendar->update($entry->setRelation('client', $client), null, $this->attributes($take), 'google_sheet');
                $portal = $this->values($entry);
                $result['updated']++;
            }
            foreach ($portal as $field => $value) {
                // A date that cannot be read stays as the person typed it.
                if (isset($at[$field]) && (isset($sheetValues[$field]) || ! isset(self::ATTRIBUTES[$field])) && ($sheetValues[$field] ?? $cell($field)) !== $value) {
                    $cells[] = [$number, $at[$field], $value];
                }
            }
            $after[$entry->id] = array_intersect_key($portal, self::ATTRIBUTES);
        }

        $new = [];
        foreach ($entries as $entry) {
            if (isset($done[$entry->id])) {
                continue;
            }
            if (isset($before[$entry->id]) || isset($listed[$entry->id])) {
                // Its row was removed from the sheet on purpose. The entry stays in the portal.
                $after[$entry->id] = $before[$entry->id] ?? [];

                continue;
            }
            $row = array_fill(0, max($at) + 1, '');
            foreach (['id' => (string) $entry->id, ...$this->values($entry)] as $field => $value) {
                if (isset($at[$field])) {
                    $row[$at[$field]] = $value;
                }
            }
            $new[] = $row;
            $after[$entry->id] = array_intersect_key($this->values($entry), self::ATTRIBUTES);
        }
        if ($cells) {
            // RAW: text that looks like a formula stays text.
            $this->google->call($client->workspace_id, 'spreadsheets', 'POST', "$sheet/values:batchUpdate", ['json' => ['valueInputOption' => 'RAW', 'data' => array_map(fn (array $cell) => ['range' => $tab.$this->letters($cell[1]).($cell[0] + 1), 'values' => [[$cell[2]]]], $cells)]], writes: true);
        }
        if ($new) {
            $this->google->call($client->workspace_id, 'spreadsheets', 'POST', "$sheet/values/".rawurlencode($tab.'A1').':append', ['query' => ['valueInputOption' => 'RAW', 'insertDataOption' => 'INSERT_ROWS'], 'json' => ['values' => $new]], writes: true);
        }
        $result['written'] = count($cells) + count($new);
        $result['problems'] = array_slice($result['problems'], 0, 10);
        $integration->forceFill(['settings' => [...$integration->settings ?? [], 'snapshot' => $after, 'result' => $result]])->save();

        return $result;
    }

    /** @return array<string, string> */
    private function values(ContentCalendarEntry $entry): array
    {
        return [
            'title' => (string) $entry->title, 'keyword' => (string) $entry->target_keyword, 'due' => (string) $entry->due_date?->toDateString(), 'publish' => (string) $entry->publish_date?->toDateString(),
            'type' => (string) $entry->content_type?->label(), 'words' => (string) ($entry->article?->word_count ?: ''), 'writer' => (string) $entry->writer?->name,
            'status' => $entry->article?->stage?->clientLabel() ?? $entry->status->label(), 'url' => (string) $entry->article?->published_url,
        ];
    }

    private function attributes(array $values): array
    {
        return array_combine(array_map(fn ($field) => self::ATTRIBUTES[$field], array_keys($values)), array_map(fn ($value) => $value === '' ? null : $value, $values));
    }

    /** '' for no date, null for something that is not a date. Day before month, as in the portal. */
    private function day(string $value): ?string
    {
        if ($value === '') {
            return '';
        }
        foreach (['Y-m-d', 'd/m/Y', 'j/n/Y', 'j M Y', 'j F Y', 'd-m-Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat("!$format", $value);
            if ($date && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function letters(int $column): string
    {
        return ($column >= 26 ? chr(64 + intdiv($column, 26)) : '').chr(65 + $column % 26);
    }
}
