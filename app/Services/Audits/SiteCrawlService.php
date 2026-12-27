<?php

namespace App\Services\Audits;

use App\Enums\ActivityEvent;
use App\Jobs\Reporting\ReadSiteCrawl;
use App\Models\Client;
use App\Models\CrawlPage;
use App\Models\SiteCrawl;
use App\Models\Task;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Tasks\TaskService;
use App\Services\Workspaces\WorkspaceStorageService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Website crawls from Screaming Frog: read in the background, checked with
 * fixed rules and compared with the crawl before it and with competitors.
 * Everything shown is counted from the file; nothing is estimated.
 */
class SiteCrawlService
{
    /** After this long a crawl that never reported back counts as lost. */
    private const LOST_AFTER_MINUTES = 20;

    private const CHUNK = 500;

    private const TASK_URLS = 50;

    public function __construct(private WorkspaceStorageService $storage, private ActivityLogger $activity, private TaskService $tasks) {}

    public function upload(Client $client, User $user, UploadedFile $file, string $date, ?int $competitorId = null): SiteCrawl
    {
        $this->authorize($client, $user, 'update');
        if ($competitorId && ! $client->competitors()->whereKey($competitorId)->exists()) {
            throw ValidationException::withMessages(['competitor_id' => 'Choose a competitor of this client.']);
        }
        $stored = $this->storage->storeClientDocument($client, $file);
        try {
            $crawl = SiteCrawl::query()->create([
                'workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'client_competitor_id' => $competitorId, 'file_name' => Str::limit(basename($file->getClientOriginalName()), 195, ''), 'crawled_on' => $date,
                'status' => 'queued', 'storage_disk' => $stored['disk'], 'storage_path' => $stored['path'], 'created_by' => $user->id,
            ]);
        } catch (\Throwable $exception) {
            $this->storage->delete($stored['disk'], $stored['path']);

            throw $exception;
        }
        $this->activity->log(ActivityEvent::CrawlUploaded, $client->workspace, $user, $crawl, ['name' => $client->name, 'file' => $crawl->file_name]);
        ReadSiteCrawl::dispatch($client->workspace_id, $crawl->id);

        return $crawl;
    }

    /** @return Collection<int, SiteCrawl> the newest first */
    public function list(Client $client, User $user): Collection
    {
        $this->authorize($client, $user);
        SiteCrawl::query()->whereBelongsTo($client)->whereIn('status', ['queued', 'running'])->where('updated_at', '<', now()->subMinutes(self::LOST_AFTER_MINUTES))->pluck('id')->each(fn (int $id) => $this->fail($id, 'Reading took too long and was stopped. Upload the file again.'));

        return SiteCrawl::query()->whereBelongsTo($client)->with('competitor:id,competitor_name')->orderByDesc('crawled_on')->orderByDesc('id')->limit(100)->get();
    }

    public function find(Client $client, User $user, int $id): SiteCrawl
    {
        $this->authorize($client, $user);

        return SiteCrawl::query()->whereBelongsTo($client)->with('competitor:id,competitor_name')->findOrFail($id);
    }

    /** The last crawl of the client's own website that was read. */
    public function latest(Client $client): ?SiteCrawl
    {
        return SiteCrawl::query()->whereBelongsTo($client)->whereNull('client_competitor_id')->where('status', 'done')->orderByDesc('crawled_on')->orderByDesc('id')->first();
    }

    /** Claimed once, so a job that is delivered twice changes nothing. */
    public function run(int $id): void
    {
        if (! SiteCrawl::query()->whereKey($id)->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()])) {
            return;
        }
        $crawl = SiteCrawl::query()->with('client')->findOrFail($id);
        try {
            DB::transaction(fn () => $this->read($crawl));
        } catch (ValidationException $exception) {
            $this->fail($id, $exception->getMessage());

            return;
        }
        $this->forget($crawl);
    }

    public function fail(int $id, string $message): void
    {
        $crawl = SiteCrawl::query()->whereKey($id)->whereIn('status', ['queued', 'running'])->first();
        if ($crawl) {
            $crawl->update(['status' => 'failed', 'message' => Str::limit($message, 480), 'finished_at' => now()]);
            $this->forget($crawl);
        }
    }

    private function read(SiteCrawl $crawl): void
    {
        $stream = $this->storage->disk($crawl->storage_disk)->readStream($crawl->storage_path) ?? throw new RuntimeException('The uploaded crawl is missing.');
        $reader = new CrawlReader;
        $hosts = $batch = [];
        try {
            foreach ($reader->rows($stream) as $row) {
                $result = CrawlRules::check($row);
                $host = mb_strtolower((string) parse_url($row['url'], PHP_URL_HOST));
                $hosts[$host] = ($hosts[$host] ?? 0) + 1;
                $words = $row['words'] ?? null;
                // The same address twice is one page; the first line counts.
                $batch[md5($row['url'])] ??= [
                    'workspace_id' => $crawl->workspace_id, 'site_crawl_id' => $crawl->id, 'url' => $row['url'], 'status_code' => is_numeric($row['status']) ? min(999, max(0, (int) $row['status'])) : null, 'is_checked' => $result['checked'], 'title' => $this->cut($row['title'] ?? null, 500), 'description' => $this->cut($row['description'] ?? null, 1000),
                    'content_hash' => $this->cut($row['hash'] ?? null, 64), 'words' => is_numeric($words) ? min(2_000_000_000, max(0, (int) $words)) : null, 'issues' => json_encode($result['issues']),
                ];
                if (count($batch) >= self::CHUNK) {
                    CrawlPage::query()->insertOrIgnore(array_values($batch));
                    $batch = [];
                }
            }
            CrawlPage::query()->insertOrIgnore(array_values($batch));
        } finally {
            fclose($stream);
        }
        $this->duplicates($crawl, $reader->fields);
        $known = array_filter(CrawlRules::all(), fn (array $rule) => ! array_diff($rule['needs'], $reader->fields));
        $found = $this->counts($crawl->id);
        arsort($hosts);
        $crawl->update([
            'status' => 'done', 'finished_at' => now(), 'site' => mb_substr((string) array_key_first($hosts), 0, 255), 'pages' => $crawl->crawlPages()->count(),
            // Only rules this file could answer. A missing key means "not checked".
            'issues' => array_map(fn (string $key) => $found[$key] ?? 0, array_combine(array_keys($known), array_keys($known))),
            'totals' => [
                'checked' => $crawl->crawlPages()->where('is_checked', true)->count(), 'average_words' => ($average = $crawl->crawlPages()->where('is_checked', true)->avg('words')) === null ? null : (int) round((float) $average),
                'statuses' => $crawl->crawlPages()->toBase()->selectRaw("case when status_code is null then 'unknown' when status_code = 0 then 'none' else (status_code / 100) || 'xx' end as status, count(*) as total")->groupBy('status')->pluck('total', 'status')->all(),
            ],
        ]);
    }

    /** @param list<string> $fields */
    private function duplicates(SiteCrawl $crawl, array $fields): void
    {
        foreach (['title' => 'title_duplicate', 'description' => 'description_duplicate', 'hash' => 'content_duplicate'] as $field => $issue) {
            if (in_array($field, $fields, true)) {
                $column = $field === 'hash' ? 'content_hash' : "lower(btrim($field))";
                DB::update("update crawl_pages set issues = issues || ?::jsonb where site_crawl_id = ? and is_checked and $column <> '' and $column in (select $column from crawl_pages where site_crawl_id = ? and is_checked and $column <> '' group by 1 having count(*) > 1)", [json_encode([$issue]), $crawl->id, $crawl->id]);
            }
        }
    }

    /** @return array<string, int> issue => pages */
    private function counts(int $crawlId): array
    {
        return collect(DB::select('select issue, count(*) as total from crawl_pages, jsonb_array_elements_text(issues) as issue where site_crawl_id = ? group by issue', [$crawlId]))->mapWithKeys(fn ($row) => [$row->issue => (int) $row->total])->all();
    }

    /** What a crawl found, next to the crawl before it and the last crawl of each competitor. */
    public function show(SiteCrawl $crawl): array
    {
        $previous = $this->previous($crawl);
        $changes = $previous ? $this->changes($crawl, $previous) : null;
        $issues = $crawl->issues ?? [];
        $tasks = Task::query()->whereIn('id', array_values($crawl->tasks ?? []))->pluck('status', 'id');

        return [
            ...$this->row($crawl), 'totals' => $crawl->totals, 'limits' => ['task_urls' => self::TASK_URLS],
            'issues' => collect(CrawlRules::all())->map(fn (array $rule, string $key) => [
                'key' => $key, ...array_diff_key($rule, ['needs' => 1]), 'severity_label' => CrawlRules::SEVERITIES[$rule['severity']], 'count' => $issues[$key] ?? null, 'before' => $previous?->issues[$key] ?? null,
                'fixed' => $changes['fixed'][$key] ?? null, 'added' => $changes['added'][$key] ?? null, 'task_id' => $tasks->has($crawl->tasks[$key] ?? 0) ? $crawl->tasks[$key] : null,
            ])->values()->all(),
            'previous' => $previous ? [...$this->row($previous), 'new_pages' => $changes['new_pages'], 'gone_pages' => $changes['gone_pages']] : null,
            'competitors' => $crawl->client_competitor_id ? [] : $this->competitors($crawl),
        ];
    }

    public function row(SiteCrawl $crawl): array
    {
        return [...$crawl->only(['id', 'file_name', 'status', 'message', 'site', 'pages']), 'crawled_on' => $crawl->crawled_on->toDateString(), 'competitor' => $crawl->competitor?->competitor_name, 'checked' => $crawl->totals['checked'] ?? null, 'average_words' => $crawl->totals['average_words'] ?? null, 'high' => $crawl->issues === null ? null : $this->total($crawl, 'high'), 'found' => $crawl->issues === null ? null : array_sum($crawl->issues)];
    }

    private function total(SiteCrawl $crawl, string $severity): int
    {
        return array_sum(array_intersect_key($crawl->issues ?? [], array_filter(CrawlRules::all(), fn (array $rule) => $rule['severity'] === $severity)));
    }

    private function previous(SiteCrawl $crawl): ?SiteCrawl
    {
        return SiteCrawl::query()->where('client_id', $crawl->client_id)->where('client_competitor_id', $crawl->client_competitor_id)->where('status', 'done')
            ->where(fn ($query) => $query->where('crawled_on', '<', $crawl->crawled_on->toDateString())->orWhere(fn ($same) => $same->where('crawled_on', $crawl->crawled_on->toDateString())->where('id', '<', $crawl->id)))
            ->orderByDesc('crawled_on')->orderByDesc('id')->first();
    }

    /** Page by page, by address. Rules that one of the two files could not answer are left out. */
    private function changes(SiteCrawl $now, SiteCrawl $before): array
    {
        $both = array_intersect_key($now->issues ?? [], $before->issues ?? []);
        $only = fn (int $in, int $notIn) => array_replace(array_map(fn () => 0, $both), array_intersect_key(collect(DB::select('select issue, count(*) as total from crawl_pages p, jsonb_array_elements_text(p.issues) as issue where p.site_crawl_id = ? and not exists (select 1 from crawl_pages o where o.site_crawl_id = ? and md5(o.url) = md5(p.url) and o.issues @> to_jsonb(issue)) group by issue', [$in, $notIn]))->mapWithKeys(fn ($row) => [$row->issue => (int) $row->total])->all(), $both));
        $pages = fn (int $in, int $notIn) => (int) DB::scalar('select count(*) from crawl_pages p where p.site_crawl_id = ? and not exists (select 1 from crawl_pages o where o.site_crawl_id = ? and md5(o.url) = md5(p.url))', [$in, $notIn]);

        return ['added' => $only($now->id, $before->id), 'fixed' => $only($before->id, $now->id), 'new_pages' => $pages($now->id, $before->id), 'gone_pages' => $pages($before->id, $now->id)];
    }

    /** Sites differ in size, so shares are compared and not counts. */
    private function competitors(SiteCrawl $crawl): array
    {
        $crawls = SiteCrawl::query()->where('client_id', $crawl->client_id)->whereNotNull('client_competitor_id')->where('status', 'done')->with('competitor:id,competitor_name')->orderByDesc('crawled_on')->orderByDesc('id')->get()->unique('client_competitor_id')->values();
        $share = fn (SiteCrawl $row, string $key) => isset($row->issues[$key]) && $row->pages ? round($row->issues[$key] / $row->pages * 100, 1) : null;

        return $crawls->map(fn (SiteCrawl $other) => [
            ...$this->row($other), 'shares' => collect(CrawlRules::all())->map(fn (array $rule, string $key) => ['key' => $key, 'label' => $rule['label'], 'ours' => $share($crawl, $key), 'theirs' => $share($other, $key)])->filter(fn (array $row) => $row['ours'] !== null && $row['theirs'] !== null && ($row['ours'] > 0 || $row['theirs'] > 0))->values()->all(),
        ])->all();
    }

    /** The pages with one problem. */
    public function pages(SiteCrawl $crawl, string $issue, array $filters = []): LengthAwarePaginator
    {
        return $crawl->crawlPages()->whereJsonContains('issues', $issue)->orderBy('id')->paginate(50, ['id', 'url', 'status_code', 'title', 'words'], page: max(1, (int) ($filters['page'] ?? 1)));
    }

    /** @return list<string> some addresses with one problem */
    public function examples(SiteCrawl $crawl, string $issue, int $limit): array
    {
        return $crawl->crawlPages()->whereJsonContains('issues', $issue)->orderBy('id')->limit($limit)->pluck('url')->all();
    }

    /**
     * One task for each chosen problem, with the addresses in it.
     *
     * @param  list<string>  $issues
     */
    public function createTasks(SiteCrawl $crawl, User $user, array $issues, array $data): int
    {
        $this->authorize($crawl->client, $user);

        return DB::transaction(function () use ($crawl, $user, $issues, $data) {
            $crawl = SiteCrawl::query()->with('client.workspace')->lockForUpdate()->findOrFail($crawl->id);
            $rules = CrawlRules::all();
            $made = $crawl->tasks ?? [];
            $open = Task::query()->whereIn('id', array_values($made))->pluck('id')->all();
            foreach (array_unique($issues) as $key) {
                if (! ($crawl->issues[$key] ?? 0)) {
                    throw ValidationException::withMessages(['issues' => "This crawl has no \"{$rules[$key]['label']}\"."]);
                }
                if (in_array($made[$key] ?? 0, $open, true)) {
                    throw ValidationException::withMessages(['issues' => "There is already a task for \"{$rules[$key]['label']}\"."]);
                }
                $urls = $this->examples($crawl, $key, self::TASK_URLS);
                $more = $crawl->issues[$key] - count($urls);
                $made[$key] = $this->tasks->create($crawl->client->workspace, $user, [
                    'title' => "{$rules[$key]['label']} ({$crawl->issues[$key]})", 'client_id' => $crawl->client_id, 'task_type' => Task::AUDIT_FIX, 'priority' => ['high' => 'high', 'medium' => 'normal', 'low' => 'low'][$rules[$key]['severity']],
                    'assigned_to' => $data['assigned_to'] ?? null, 'due_date' => $data['due_date'] ?? null,
                    'description' => Str::limit("{$rules[$key]['why']}\n{$rules[$key]['fix']}\n\nFrom the crawl of {$crawl->crawled_on->format('j F Y')}".($crawl->site ? " ($crawl->site)" : '').":\n".implode("\n", $urls), 9800, '')
                        .($more > 0 ? "\nAnd $more more under Website audit." : ''),
                ])->id;
            }
            $crawl->update(['tasks' => $made]);

            return count(array_unique($issues));
        });
    }

    public function delete(SiteCrawl $crawl, User $user): void
    {
        $this->authorize($crawl->client, $user, 'update');
        $this->activity->log(ActivityEvent::CrawlDeleted, $crawl->client->workspace, $user, $crawl, ['name' => $crawl->client->name, 'file' => $crawl->file_name]);
        $this->forget($crawl);
        $crawl->delete();
    }

    /** The upload is not needed once it was read. */
    private function forget(SiteCrawl $crawl): void
    {
        $this->storage->delete($crawl->storage_disk, $crawl->storage_path);
        SiteCrawl::query()->whereKey($crawl->id)->update(['storage_disk' => null, 'storage_path' => null]);
    }

    private function cut(?string $text, int $length): ?string
    {
        // PostgreSQL cannot store a zero byte.
        return $text === null ? null : mb_substr(str_replace("\0", '', $text), 0, $length);
    }

    private function authorize(Client $client, User $user, string $action = 'view'): void
    {
        abort_unless($user->hasPermission("reporting.performance.$action", $client->workspace_id) && $user->can('view', $client), 403);
    }
}
