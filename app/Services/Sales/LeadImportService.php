<?php

namespace App\Services\Sales;

use App\Enums\ActivityEvent;
use App\Enums\LeadStatus;
use App\Jobs\Sales\PrepareProposals;
use App\Models\Lead;
use App\Models\LeadImportProfile;
use App\Models\SalesType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Semrush\SemrushClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Preview first, then import. Rows that already exist are skipped, never overwritten. */
class LeadImportService
{
    private const COLUMNS = [
        'company' => ['company', 'company name', 'business', 'business name', 'agency', 'name', 'organisation', 'organization'],
        'website' => ['website', 'site', 'url', 'domain', 'web'],
        'country' => ['country'],
        'city' => ['city', 'suburb', 'town', 'location'],
        // The agency list has no category: its largest service is used (see category()).
        'industry' => ['industry', 'niche', 'sector', 'category', 'services provided'],
        'contact_name' => ['contact', 'contact name', 'person', 'full name', 'owner'],
        'email' => ['email', 'e-mail', 'email address', 'contact email'],
        'contact_form_url' => ['contact form', 'contact page', 'contact form url', 'contact url'],
        'monthly_value' => ['value', 'monthly value', 'est value', 'est. value', 'estimated value'],
        'phone' => ['phone', 'telephone', 'mobile', 'phone number'],
        'organic_traffic' => ['traffic', 'organic traffic', 'visits', 'monthly traffic'],
        'organic_keywords' => ['keywords', 'organic keywords', 'ranking keywords'],
        'keyword_gap' => ['gap', 'keyword gap', 'missing keywords'],
        'priority_score' => ['priority score', 'priority', 'score'],
    ];

    public function __construct(private ActivityLogger $activity) {}

    /** Without chosen columns, a saved choice is used when this file has all of its headings. */
    public function preview(Workspace $workspace, UploadedFile $file, ?array $mapping = null, ?int $profileId = null): array
    {
        $rows = SpreadsheetReader::rows($file->getRealPath(), $file->getClientOriginalExtension());
        $headers = array_shift($rows) ?? throw ValidationException::withMessages(['file' => 'This file is empty.']);
        $profiles = LeadImportProfile::query()->whereBelongsTo($workspace)->orderBy('name')->get();
        $profile = $profileId ? $profiles->find($profileId) : ($mapping === null ? $profiles->first(fn (LeadImportProfile $row) => $row->columns && ! array_diff($row->columns, $headers)) : null);
        $mapping = $this->mapping($headers, $profile ? array_map(fn (string $heading) => ($index = array_search($heading, $headers, true)) === false ? null : $index, $profile->columns) : $mapping, strict: ! $profile);
        $result = $this->evaluate($workspace, $rows, $headers, $mapping);

        return [
            'profiles' => $profiles->map->only(['id', 'name'])->values(), 'profile_id' => $profile?->id,
            'headers' => $headers, 'mapping' => $mapping, 'fields' => array_keys(self::COLUMNS), 'total' => count($rows),
            'new' => count($result['new']), 'duplicates' => $result['duplicates'], 'invalid' => array_slice($result['invalid'], 0, 20), 'invalid_total' => count($result['invalid']),
            'sample' => array_slice(array_map(fn ($lead) => array_diff_key($lead, ['identity' => 1, 'extra' => 1]), $result['new']), 0, 8),
        ];
    }

    public function import(Workspace $workspace, User $user, UploadedFile $file, int $salesTypeId, ?array $mapping = null, bool $prepare = false, ?string $remember = null, bool $semrush = false, array $source = []): array
    {
        abort_unless($user->hasPermission('sales.leads.import', $workspace), 403);
        $type = SalesType::query()->whereBelongsTo($workspace)->find($salesTypeId) ?? throw ValidationException::withMessages(['sales_type_id' => 'Choose a sales type.']);
        $rows = SpreadsheetReader::rows($file->getRealPath(), $file->getClientOriginalExtension());
        $headers = array_shift($rows) ?? [];
        $mapping = $this->mapping($headers, $mapping);
        // Asked once for the whole file, and only when it has addresses.
        [$origin, $note] = $mapping['email'] === null ? [null, null] : LeadService::sourceOfFile($source, $file->getClientOriginalName());

        if (filled($remember)) {
            LeadImportProfile::query()->updateOrCreate(['workspace_id' => $workspace->id, 'name' => trim($remember)], [
                'columns' => array_map(fn (int $index) => $headers[$index], array_filter($mapping, fn ($index) => $index !== null)), 'created_by' => $user->id,
            ]);
        }

        $prepare = $prepare && $user->hasPermission('sales.proposals.create', $workspace);

        return DB::transaction(function () use ($workspace, $user, $type, $rows, $headers, $mapping, $prepare, $semrush, $origin, $note) {
            $result = $this->evaluate($workspace, $rows, $headers, $mapping);
            $created = 0;
            $last = (int) Lead::query()->whereBelongsTo($workspace)->max('id');
            foreach (array_chunk($result['new'], 500) as $chunk) {
                $created += Lead::query()->insertOrIgnore(array_map(fn ($lead) => [
                    // An export of Semrush: its figures are removed in time, and columns without a field are not kept at all.
                    ...$lead, 'extra' => $lead['extra'] && ! $semrush ? json_encode($lead['extra']) : null, 'semrush_at' => $semrush ? now() : null, 'semrush_fields' => $semrush ? json_encode(Lead::SEARCH_FIGURES) : null, 'workspace_id' => $workspace->id, 'sales_type_id' => $type->id,
                    ...$lead['email'] ? ['email_source' => $origin->value, 'email_source_note' => $note, 'email_source_at' => now(), 'email_source_by' => $user->id] : ['email_source' => null, 'email_source_note' => null, 'email_source_at' => null, 'email_source_by' => null],
                    'owner_id' => $user->isSuperAdmin() ? null : $user->id, 'created_by' => $user->id, 'status' => LeadStatus::Queued->value, 'created_at' => now(), 'updated_at' => now(),
                ], $chunk));
            }
            $this->activity->log(ActivityEvent::LeadsImported, $workspace, $user, null, ['created' => $created, 'duplicates' => $result['duplicates'], 'invalid' => count($result['invalid']), 'sales_type' => $type->name, ...$origin ? ['email_source' => $origin->value] : []]);

            if ($prepare && $created) {
                Lead::query()->whereBelongsTo($workspace)->where('id', '>', $last)->where('created_by', $user->id)->whereIn('identity', array_column($result['new'], 'identity'))->orderBy('id')->pluck('id')
                    ->chunk(100)->each(fn ($ids) => PrepareProposals::dispatch($workspace->id, $user->id, $ids->values()->all()));
            }

            return ['prepared' => $prepare ? $created : 0, 'created' => $created, 'duplicates' => $result['duplicates'] + count($result['new']) - $created, 'invalid' => count($result['invalid'])];
        });
    }

    public function deleteProfile(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->hasPermission('sales.leads.import', $workspace), 403);
        LeadImportProfile::query()->whereBelongsTo($workspace)->findOrFail($id)->delete();
    }

    /** "20% SEO, 60% Content Marketing" becomes "Content Marketing"; any other text stays as it is. */
    public static function category(string $text): string
    {
        if (! preg_match_all('/(\d{1,3})\s*%\s*([^,;|]+)/', $text, $found, PREG_SET_ORDER)) {
            return $text;
        }

        return trim(collect($found)->sortByDesc(fn (array $part) => (int) $part[1])->first()[2]);
    }

    /** @return array<string, ?int> field => column index */
    private function mapping(array $headers, ?array $chosen, bool $strict = true): array
    {
        $mapping = [];
        foreach (self::COLUMNS as $field => $names) {
            if ($chosen !== null) {
                $index = $chosen[$field] ?? null;
                $mapping[$field] = is_numeric($index) && isset($headers[(int) $index]) ? (int) $index : null;

                continue;
            }
            $match = null;
            foreach ($names as $name) {
                $match ??= array_find_key($headers, fn ($header) => Str::squish(str_replace('_', ' ', mb_strtolower($header))) === $name);
            }
            $mapping[$field] = $match;
        }
        if ($mapping['company'] === null) {
            // The preview still opens so the person can choose the column.
            $mapping['company'] = $chosen === null || ! $strict ? null : throw ValidationException::withMessages(['mapping' => 'Choose the column that holds the company name.']);
        }

        return $mapping;
    }

    private function evaluate(Workspace $workspace, array $rows, array $headers, array $mapping): array
    {
        $seen = array_flip(Lead::query()->whereBelongsTo($workspace)->pluck('identity')->all());
        $new = $invalid = [];
        $duplicates = 0;
        $used = array_filter($mapping, fn ($index) => $index !== null);

        foreach ($rows as $number => $row) {
            $value = fn (string $field) => $mapping[$field] === null ? null : (($row[$mapping[$field]] ?? '') !== '' ? mb_substr($row[$mapping[$field]], 0, 200) : null);
            $line = $number + 2;
            $company = $value('company');
            if (! $company) {
                $invalid[] = ['row' => $line, 'reason' => 'No company name'];

                continue;
            }
            $email = $value('email');
            if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $invalid[] = ['row' => $line, 'reason' => "Not an email address: $email"];

                continue;
            }
            [$city, $country] = [$value('city'), $value('country')];
            // "Hawthorn, Australia" in one column: the country also chooses the Semrush database.
            if ($city && ! $country && ($comma = mb_strrpos($city, ',')) && SemrushClient::knowsCountry($last = trim(mb_substr($city, $comma + 1)))) {
                [$city, $country] = [trim(mb_substr($city, 0, $comma)), $last];
            }
            $website = LeadService::normaliseWebsite($value('website'));
            $identity = LeadService::identity($company, $website);
            if (isset($seen[$identity])) {
                $duplicates++;

                continue;
            }
            $seen[$identity] = true;
            $extra = [];
            foreach ($headers as $index => $header) {
                if (! in_array($index, $used, true) && $header !== '' && ($row[$index] ?? '') !== '') {
                    $extra[mb_substr($header, 0, 80)] = mb_substr($row[$index], 0, 500);
                }
            }
            $industry = ($text = $mapping['industry'] === null ? '' : trim((string) ($row[$mapping['industry']] ?? ''))) === '' ? null : self::category($text);
            if ($industry !== null && $industry !== $text) {
                $extra[mb_substr($headers[$mapping['industry']], 0, 80)] = mb_substr($text, 0, 500);
            }
            $integer = fn (string $field) => ($number = preg_replace('/[^\d]/', '', (string) $value($field))) !== '' ? min((int) $number, 2_000_000_000) : null;
            $new[] = [
                'company' => $company, 'website' => $website, 'identity' => $identity, 'country' => $country ? mb_substr($country, 0, 80) : null, 'city' => $city ? mb_substr($city, 0, 120) : null,
                'industry' => $industry ? mb_substr($industry, 0, 120) : null, 'contact_name' => $value('contact_name') ? mb_substr($value('contact_name'), 0, 160) : null, 'email' => $email ? mb_strtolower($email) : null, 'phone' => $value('phone') ? mb_substr($value('phone'), 0, 40) : null, 'contact_form_url' => LeadService::normaliseWebsite($value('contact_form_url')), 'monthly_value' => is_numeric($money = str_replace([',', '$', ' '], '', (string) $value('monthly_value'))) ? min(9999999, max(0, round((float) $money, 2))) : null,
                'organic_traffic' => $integer('organic_traffic'), 'organic_keywords' => $integer('organic_keywords'), 'keyword_gap' => $integer('keyword_gap'), 'priority_score' => is_numeric($value('priority_score')) ? (int) min(1000, max(0, round((float) $value('priority_score')))) : null, 'extra' => $extra ?: null,
            ];
        }

        return compact('new', 'invalid', 'duplicates');
    }
}
