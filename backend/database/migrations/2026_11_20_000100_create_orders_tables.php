<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: addresses, coupons, orders (one parent order per checkout, one
 * seller order per store), stock reservations, payments and status history.
 *
 * Orders keep snapshots (address, product names, prices) so later edits to
 * the catalog or the address book never change what was bought.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label', 40)->nullable(); // البيت، الشغل
            $table->string('recipient_name', 100);
            $table->string('phone', 20); // E.164
            $table->string('city', 100);
            $table->string('area', 120);
            $table->string('street', 200)->nullable();
            $table->string('building', 120)->nullable();
            $table->string('details', 300)->nullable(); // floor, landmark
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->index('user_id');
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique(); // stored upper-case
            $table->string('description_ar', 200)->nullable();
            $table->string('type', 10); // percent | fixed
            // percent: 1..90 (whole percent); fixed: minor units.
            $table->bigInteger('value');
            $table->bigInteger('max_discount_minor')->nullable();
            $table->bigInteger('min_subtotal_minor')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('per_user_limit')->default(1);
            $table->unsignedInteger('used_count')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // One checkout = one order, whatever the number of stores.
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique(); // TM-2611-7K3QX9
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // Derived from the seller orders (see Order::refreshStatus()).
            $table->string('status', 20)->default('placed');
            $table->jsonb('address'); // snapshot
            $table->string('delivery_method', 20)->default('standard');
            $table->string('payment_method', 20); // cod
            $table->string('payment_status', 20)->default('pending');
            $table->char('currency', 3);
            $table->bigInteger('subtotal_minor');
            $table->bigInteger('discount_minor')->default(0);
            $table->bigInteger('shipping_minor')->default(0);
            $table->bigInteger('total_minor');
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->string('coupon_code', 40)->nullable();
            $table->string('notes', 500)->nullable();
            // Same key from the same customer = the same order (safe retries).
            $table->string('idempotency_key', 80);
            $table->timestamp('placed_at');
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'placed_at']);
            $table->index(['status', 'placed_at']);
        });

        // What one store has to prepare and deliver.
        Schema::create('seller_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('seller_id')->constrained()->restrictOnDelete();
            $table->string('number', 34)->unique(); // TM-2611-7K3QX9-1
            $table->string('status', 20)->default('pending');
            $table->bigInteger('subtotal_minor');
            // This store's share of the order's coupon (paid by the marketplace).
            $table->bigInteger('discount_minor')->default(0);
            $table->bigInteger('shipping_minor')->default(0);
            $table->bigInteger('total_minor');
            $table->unsignedSmallInteger('commission_bp');
            $table->bigInteger('commission_minor');
            $table->bigInteger('seller_payable_minor');
            $table->date('estimated_delivery_date')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->string('cancelled_by', 20)->nullable(); // customer | seller | admin | system
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status', 'created_at']);
            $table->index('order_id');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_offer_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->string('name_ar', 255); // snapshots
            $table->string('variant_title', 150)->nullable();
            $table->string('sku', 64);
            $table->string('image_path', 500)->nullable();
            $table->bigInteger('unit_price_minor');
            $table->unsignedInteger('quantity');
            // Units the seller couldn't supply (partial fulfilment).
            $table->unsignedInteger('cancelled_quantity')->default(0);
            $table->unsignedSmallInteger('warranty_months')->nullable();
            $table->timestamps();
            $table->index('seller_order_id');
        });

        // Stock held for an order line, per warehouse row.
        Schema::create('inventory_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained('inventory')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            // active -> consumed (shipped) | released (cancelled)
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->index(['order_item_id', 'status']);
            $table->index(['inventory_id', 'status']);
        });

        Schema::create('order_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_type', 20); // customer | seller | admin | system
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['order_id', 'created_at']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('method', 20); // cod
            $table->string('provider', 40); // which PaymentProvider handled it
            $table->string('status', 20)->default('pending'); // pending | paid | failed | cancelled | refunded
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reference', 120)->nullable(); // provider's id; never card data
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index('order_id');
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('discount_minor');
            $table->timestamp('created_at')->useCurrent();
            $table->unique('order_id');
            $table->index(['coupon_id', 'user_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX user_addresses_one_default ON user_addresses (user_id) WHERE is_default');
            DB::statement("ALTER TABLE coupons ADD CONSTRAINT coupons_type_check CHECK (type IN ('percent','fixed'))");
            DB::statement("ALTER TABLE coupons ADD CONSTRAINT coupons_value_check CHECK (value > 0 AND (type <> 'percent' OR value <= 90))");
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('placed','processing','shipped','delivered','completed','cancelled'))");
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_payment_status_check CHECK (payment_status IN ('pending','paid','failed','cancelled','refunded'))");
            DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_totals_check CHECK (subtotal_minor >= 0 AND discount_minor >= 0 AND shipping_minor >= 0 AND total_minor = subtotal_minor - discount_minor + shipping_minor)');
            DB::statement("ALTER TABLE seller_orders ADD CONSTRAINT seller_orders_status_check CHECK (status IN ('pending','confirmed','processing','shipped','delivered','completed','cancelled'))");
            DB::statement('ALTER TABLE seller_orders ADD CONSTRAINT seller_orders_totals_check CHECK (total_minor = subtotal_minor - discount_minor + shipping_minor AND discount_minor <= subtotal_minor)');
            DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_check CHECK (quantity > 0 AND cancelled_quantity <= quantity AND unit_price_minor > 0)');
            DB::statement('ALTER TABLE inventory_reservations ADD CONSTRAINT inventory_reservations_check CHECK (quantity > 0)');
            DB::statement("ALTER TABLE inventory_reservations ADD CONSTRAINT inventory_reservations_status_check CHECK (status IN ('active','consumed','released'))");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_check CHECK (status IN ('pending','paid','failed','cancelled','refunded'))");
        }
    }

    public function down(): void
    {
        foreach (['coupon_redemptions', 'payments', 'order_status_history', 'inventory_reservations', 'order_items', 'seller_orders', 'orders', 'coupons', 'user_addresses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
