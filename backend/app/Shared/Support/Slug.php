<?php

namespace App\Shared\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * URL-safe, unique slugs. Arabic is transliterated ("هاتف نوفا" -> "hatf-nofa");
 * a taken slug gets a short random suffix. Slugs never change afterwards, so
 * shared links keep working.
 */
final class Slug
{
    /** @param class-string<Model> $model */
    public static function unique(string $source, string $model, string $fallback = 'item', int $max = 80): string
    {
        $base = Str::limit(Str::slug($source), $max, '') ?: $fallback;
        $query = fn (string $slug) => (in_array(SoftDeletes::class, class_uses_recursive($model), true)
            ? $model::withTrashed()
            : $model::query())->where('slug', $slug)->exists();

        $slug = $base;
        while ($query($slug)) {
            $slug = $base.'-'.Str::lower(Str::random(5));
        }

        return $slug;
    }
}
