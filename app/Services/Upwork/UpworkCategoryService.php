<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Models\UpworkCategory;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Upwork categories (Upwork > Categories). The slug is set once when the
 * category is created and never changes. A category that jobs use cannot be
 * deleted; it is disabled instead, so job history keeps its category.
 */
class UpworkCategoryService
{
    public function __construct(private ActivityLogger $activity) {}

    /**
     * @return Collection<int, UpworkCategory>
     */
    public function list(): Collection
    {
        return UpworkCategory::query()->withCount('jobs')->ordered()->get();
    }

    /**
     * @param  array<string, mixed>  $data  validated
     */
    public function create(array $data, User $user): UpworkCategory
    {
        $slug = Str::slug($data['slug'] ?? '' ?: $data['name']);

        if ($slug === '' || UpworkCategory::query()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages(['slug' => 'Choose another name or slug: "'.$slug.'" is already used.']);
        }

        $category = UpworkCategory::query()->create([
            'combined_search' => true,
            'enabled' => true,
            'sort_order' => (int) UpworkCategory::query()->max('sort_order') + 1,
            ...$this->clean($data),
            'slug' => $slug,
        ]);

        $this->activity->log(ActivityEvent::UpworkCategoryCreated, null, $user, $category, ['slug' => $slug, 'name' => $category->name]);

        return $category->loadCount('jobs');
    }

    /**
     * @param  array<string, mixed>  $data  validated (slug is ignored)
     */
    public function update(UpworkCategory $category, array $data, User $user): UpworkCategory
    {
        $category->fill($this->clean($data));
        $changed = array_keys($category->getDirty());
        $category->save();

        if ($changed !== []) {
            $this->activity->log(ActivityEvent::UpworkCategoryUpdated, null, $user, $category, ['slug' => $category->slug, 'fields' => $changed]);
        }

        return $category->loadCount('jobs');
    }

    public function delete(UpworkCategory $category, User $user): void
    {
        DB::transaction(function () use ($category, $user): void {
            $locked = UpworkCategory::query()->lockForUpdate()->findOrFail($category->id);

            if ($locked->jobs()->exists()) {
                throw ValidationException::withMessages(['category' => "Jobs use \"{$locked->name}\", so it cannot be deleted. Disable it instead."]);
            }

            $locked->delete();
            $this->activity->log(ActivityEvent::UpworkCategoryDeleted, null, $user, null, ['slug' => $locked->slug, 'name' => $locked->name]);
        });
    }

    /**
     * Trims lists and drops blanks; never touches the slug.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        unset($data['slug']);

        foreach (['keywords', 'good_fit', 'not_a_fit', 'sample_tags'] as $list) {
            if (array_key_exists($list, $data)) {
                $data[$list] = array_values(array_unique(array_filter(array_map(fn ($item) => trim((string) $item), $data[$list] ?? []), 'strlen')));
            }
        }

        if (array_key_exists('filters', $data)) {
            $filters = array_filter(
                array_intersect_key($data['filters'] ?? [], array_flip(UpworkSearchFilters::KEYS)),
                fn ($value) => $value !== null && $value !== '',
            );
            $data['filters'] = $filters === [] ? null : $filters;
        }

        return $data;
    }
}
