<?php

use App\Modules\Orders\Services\OrderService;
use App\Modules\Search\ProductIndexer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Rebuilds the product search index from the database (safe to run any time).
Artisan::command('search:reindex', function (ProductIndexer $indexer) {
    $count = $indexer->rebuild();
    $this->info("Indexed {$count} active products.");
})->purpose('Rebuild the Meilisearch product index from the database');

// Catches anything a failed live sync missed (search down for a while).
Schedule::command('search:reindex')->dailyAt('04:00');

// Orders a store never confirmed are cancelled and their stock released;
// delivered orders complete after a while (config market.orders).
Artisan::command('orders:housekeeping', function (OrderService $orders) {
    $this->info('Expired: '.$orders->expireUnconfirmed().', completed: '.$orders->autoComplete());
})->purpose('Cancel unconfirmed orders and complete old deliveries');

Schedule::command('orders:housekeeping')->hourly()->withoutOverlapping();
