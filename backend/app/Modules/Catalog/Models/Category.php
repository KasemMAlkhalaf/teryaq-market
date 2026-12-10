<?php

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Nested to any depth. `path` holds the ids from the root ("/1/4/9/") and
 * `depth` the level; both are kept in sync here when a category is saved,
 * so subtree queries are one indexed LIKE.
 */
class Category extends Model
{
    protected $fillable = ['parent_id', 'name_ar', 'name_en', 'slug', 'icon', 'image_path', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'depth' => 'integer', 'sort_order' => 'integer'];
    }

    protected static function booted(): void
    {
        // No cycles: a category can't move under itself or its own subtree.
        static::updating(function (Category $category) {
            if ($category->isDirty('parent_id') && $category->parent_id !== null) {
                $parentPath = (string) self::whereKey($category->parent_id)->value('path');
                if (str_contains($parentPath, '/'.$category->id.'/')) {
                    throw new \InvalidArgumentException('A category cannot be moved under its own subtree.');
                }
            }
        });
        static::created(fn (Category $category) => $category->refreshPath());
        static::updated(function (Category $category) {
            if ($category->wasChanged('parent_id')) {
                $category->refreshPath();
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return list<int> ids from the root down to this category */
    public function lineageIds(): array
    {
        return array_map('intval', array_values(array_filter(explode('/', (string) $this->path))));
    }

    /** Root first, this category last: the breadcrumb. */
    public function lineage(): Collection
    {
        $ids = $this->lineageIds();

        return self::whereIn('id', $ids)->get()->sortBy(fn (Category $c) => array_search($c->id, $ids, true))->values();
    }

    /** This category and everything below it. */
    public function scopeSubtreeOf(Builder $query, Category $root): void
    {
        $query->where('path', 'like', $root->path.'%');
    }

    /** Recompute path/depth for this node, then re-root its descendants. */
    public function refreshPath(): void
    {
        $parent = $this->parent_id ? self::findOrFail($this->parent_id) : null;
        $oldPath = $this->path;
        $newPath = ($parent?->path ?? '/').$this->id.'/';

        $this->forceFill(['path' => $newPath, 'depth' => $parent ? $parent->depth + 1 : 0])->saveQuietly();

        // Only an existing node that moved has descendants to update.
        if ($oldPath && $oldPath !== '/' && $oldPath !== $newPath) {
            self::where('path', 'like', $oldPath.'%')->whereKeyNot($this->id)->get()
                ->each(function (Category $child) use ($oldPath, $newPath) {
                    $path = $newPath.substr($child->path, strlen($oldPath));
                    // "/1/" is depth 0, "/1/4/" depth 1.
                    $child->forceFill(['path' => $path, 'depth' => substr_count($path, '/') - 2])->saveQuietly();
                });
        }
    }
}
