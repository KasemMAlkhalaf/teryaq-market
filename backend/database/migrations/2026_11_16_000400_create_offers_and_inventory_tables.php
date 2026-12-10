<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A seller offer is one store's commercial terms for one variant: its
 * price, condition, warranty and handling time. Several stores can offer the
 * same variant. Stock is per offer per warehouse.
 *
 * Money is stored as integers in the currency's minor unit (SYP has 2:
 * 149,000.00 SYP = 14900000). Never floats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->string('seller_sku', 64)->nullable();
            $table->bigInteger('price_minor');
            // "Was" price, shown struck through when higher than price.
            $table->bigInteger('compare_at_price_minor')->nullable();
            $table->char('currency', 3)->default('SYP');
            $table->string('condition', 20)->default('new'); // new | used | refurbished
            $table->unsignedSmallInteger('warranty_months')->nullable();
            $table->string('warranty_note', 300)->nullable();
            // Days the seller needs before handing the parcel over.
            $table->unsignedSmallInteger('handling_days')->default(1);
            $table->string('status', 20)->default('active'); // active | paused | blocked
            $table->timestamps();
            $table->softDeletes();
            // One offer per store per variant.
            $table->unique(['store_id', 'product_variant_id']);
            // "Cheapest active offer for this variant".
            $table->index(['product_variant_id', 'status', 'price_minor']);
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            // null = operated by Teryaq (future fulfilment centres).
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->string('city', 100);
            $table->string('address', 300)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // On hand vs reserved: available = quantity - reserved. Checkout
        // reserves (under a row lock); shipping turns a reservation into a
        // deduction. The CHECKs make overselling impossible even if
        // application code is wrong.
        Schema::create('inventory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_offer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->integer('quantity')->default(0);
            $table->integer('reserved')->default(0);
            $table->integer('low_stock_threshold')->default(3);
            $table->timestamps();
            $table->unique(['seller_offer_id', 'warehouse_id']);
            $table->index('warehouse_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE seller_offers ADD CONSTRAINT seller_offers_price_check CHECK (price_minor > 0)');
            DB::statement('ALTER TABLE seller_offers ADD CONSTRAINT seller_offers_compare_check CHECK (compare_at_price_minor IS NULL OR compare_at_price_minor > price_minor)');
            DB::statement("ALTER TABLE seller_offers ADD CONSTRAINT seller_offers_condition_check CHECK (condition IN ('new','used','refurbished'))");
            DB::statement("ALTER TABLE seller_offers ADD CONSTRAINT seller_offers_status_check CHECK (status IN ('active','paused','blocked'))");
            DB::statement('ALTER TABLE inventory ADD CONSTRAINT inventory_quantity_check CHECK (quantity >= 0)');
            DB::statement('ALTER TABLE inventory ADD CONSTRAINT inventory_reserved_check CHECK (reserved >= 0 AND reserved <= quantity)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('seller_offers');
    }
};
