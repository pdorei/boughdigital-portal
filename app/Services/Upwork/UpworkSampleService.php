<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Models\UpworkCategory;
use App\Models\UpworkSample;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Workspaces\WorkspaceStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The work samples library (Upwork > Profile). A sample has a link, a private
 * file, or both. Files are stored on the private disk under
 * platform/upwork/samples/ with a random name and only served through the
 * authorized download route.
 *
 * Only client-safe samples are offered to Claude (by title, format and
 * one-line result, never the link) and suggested for attaching.
 */
class UpworkSampleService
{
    public const PROMPT_LIMIT = 3;

    public function __construct(
        private WorkspaceStorageService $storage,
        private ActivityLogger $activity,
    ) {}

    /**
     * @return Collection<int, UpworkSample>
     */
    public function list(): Collection
    {
        return UpworkSample::query()->orderByDesc('client_safe')->orderBy('title')->get();
    }

    /**
     * @param  array<string, mixed>  $data  validated: title, format, tags, url, result, client_safe
     */
    public function create(array $data, ?UploadedFile $file, User $user): UpworkSample
    {
        if ($file === null && blank($data['url'] ?? null)) {
            throw ValidationException::withMessages(['url' => 'Add a link or upload a file.']);
        }

        $stored = $file ? $this->storage->storeUpworkSample($file) : null;

        try {
            $sample = new UpworkSample($this->attributes($data));
            $sample->created_by = $user->id;

            if ($stored) {
                $sample->forceFill($this->fileAttributes($stored, $file));
            }

            $sample->save();
        } catch (Throwable $exception) {
            if ($stored) {
                $this->storage->delete($stored['disk'], $stored['path']);
            }

            throw $exception;
        }

        $this->log(ActivityEvent::UpworkSampleCreated, $sample, $user);

        return $sample;
    }

    /**
     * Updates the details and, when $file is given, replaces the file: the
     * new file is stored and recorded before the old one is deleted.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(UpworkSample $sample, array $data, ?UploadedFile $file, User $user): UpworkSample
    {
        $stored = $file ? $this->storage->storeUpworkSample($file) : null;
        $old = $stored && $sample->hasFile() ? ['disk' => $sample->file_disk, 'path' => $sample->file_path] : null;

        try {
            DB::transaction(function () use ($sample, $data, $stored, $file): void {
                $locked = UpworkSample::query()->lockForUpdate()->findOrFail($sample->id);
                $locked->fill($this->attributes($data));

                if ($stored) {
                    $locked->forceFill($this->fileAttributes($stored, $file));
                }

                if (! $locked->hasFile() && blank($locked->url)) {
                    throw ValidationException::withMessages(['url' => 'A sample needs a link or a file.']);
                }

                $locked->save();
                $sample->setRawAttributes($locked->getAttributes(), true);
            });
        } catch (Throwable $exception) {
            if ($stored) {
                $this->storage->delete($stored['disk'], $stored['path']);
            }

            throw $exception;
        }

        if ($old) {
            $this->storage->delete($old['disk'], $old['path']);
        }

        $this->log(ActivityEvent::UpworkSampleUpdated, $sample, $user, ['file_replaced' => $stored !== null]);

        return $sample;
    }

    /**
     * Deletes the sample, then its file. Proposals keep the sample id in
     * sample_ids; a missing sample is simply not shown there.
     */
    public function delete(UpworkSample $sample, User $user): void
    {
        $file = $sample->hasFile() ? ['disk' => $sample->file_disk, 'path' => $sample->file_path] : null;
        $title = $sample->title;

        $sample->delete();

        if ($file) {
            $this->storage->delete($file['disk'], $file['path']);
        }

        $this->activity->log(ActivityEvent::UpworkSampleDeleted, null, $user, null, ['title' => $title]);
    }

    public function download(UpworkSample $sample): Response
    {
        abort_unless($sample->hasFile(), 404, 'This sample has no file.');

        return $this->storage->downloadFile($sample->file_disk, $sample->file_path, $sample->file_name ?: basename($sample->file_path), 'The file for this sample is missing.');
    }

    /**
     * Up to $limit client-safe samples for a category: those sharing the most
     * tags with the category's sample_tags first. A category without
     * sample_tags matches samples tagged with its name or slug.
     *
     * @return Collection<int, UpworkSample>
     */
    public function forCategory(?UpworkCategory $category, int $limit = self::PROMPT_LIMIT): Collection
    {
        if ($category === null) {
            return collect();
        }

        $wanted = array_values(array_unique(array_filter(array_map(
            fn ($tag) => mb_strtolower(trim((string) $tag)),
            $category->sample_tags ?: [$category->name, $category->slug],
        ))));

        if ($wanted === []) {
            return collect();
        }

        return UpworkSample::query()
            ->where('client_safe', true)
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (UpworkSample $sample) => [$sample, count(array_intersect($sample->normalisedTags(), $wanted))])
            ->filter(fn (array $pair) => $pair[1] > 0)
            ->sortByDesc(fn (array $pair) => $pair[1])
            ->take($limit)
            ->map(fn (array $pair) => $pair[0])
            ->values();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = collect($data)->only(['title', 'format', 'tags', 'url', 'result', 'client_safe'])->all();

        if (array_key_exists('tags', $attributes)) {
            $attributes['tags'] = array_values(array_unique(array_filter(array_map(fn ($tag) => Str::limit(trim((string) $tag), 60, ''), $attributes['tags'] ?? []))));
        }

        return $attributes;
    }

    /**
     * @param  array{disk: string, path: string}  $stored
     * @return array<string, mixed>
     */
    private function fileAttributes(array $stored, UploadedFile $file): array
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename($file->getClientOriginalName())) ?: 'sample';

        return [
            'file_disk' => $stored['disk'],
            'file_path' => $stored['path'],
            'file_name' => Str::limit($name, 200, ''),
            'file_mime' => $file->getMimeType(),
            'file_size' => $file->getSize(),
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function log(ActivityEvent $event, UpworkSample $sample, User $user, array $details = []): void
    {
        $this->activity->log($event, null, $user, $sample, ['title' => $sample->title, 'client_safe' => $sample->client_safe, ...$details]);
    }
}
