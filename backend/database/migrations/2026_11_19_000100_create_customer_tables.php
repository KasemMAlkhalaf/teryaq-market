<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4, the customer side: favorites, the cart, and what people search
 * for (popular searches; never tied to who searched).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'product_id']);
            $table->index('product_id');
        });

        // One cart per signed-in customer. Items point at a store's offer,
        // so one cart naturally holds products from many sellers.
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_offer_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            // The price when added, to tell the customer if it changed since.
            $table->bigInteger('added_price_minor');
            $table->timestamps();
            $table->unique(['cart_id', 'seller_offer_id']);
        });

        // Aggregated, anonymous: the normalized text and how often it was searched.
        Schema::create('search_queries', function (Blueprint $table) {
            $table->id();
            $table->string('query', 100)->unique();
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedInteger('last_results')->default(0);
            $table->timestamp('last_searched_at')->nullable()->index();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE cart_items ADD CONSTRAINT cart_items_quantity_check CHECK (quantity BETWEEN 1 AND 100)');
            DB::statement('ALTER TABLE cart_items ADD CONSTRAINT cart_items_price_check CHECK (added_price_minor > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('search_queries');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::dropIfExists('favorites');
    }
};
