<?php

namespace Database\Seeders;

use App\Modules\Search\ProductIndexer;
use Illuminate\Database\Seeder;
use Throwable;

class DatabaseSeeder extends Seeder
{
    /**
     * `php artisan db:seed` — roles/permissions everywhere; the fictional
     * demo marketplace only outside production, then the search index.
     */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        if (! app()->isProduction()) {
            $this->call(DemoMarketplaceSeeder::class);
        }

        try {
            $count = app(ProductIndexer::class)->rebuild();
            $this->command?->info("Search index rebuilt: {$count} products.");
        } catch (Throwable $e) {
            $this->command?->warn('Search index not rebuilt (Meilisearch unreachable?). Run `php artisan search:reindex` later. '.$e->getMessage());
        }
    }
}
