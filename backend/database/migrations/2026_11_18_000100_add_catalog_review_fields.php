<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: product moderation bookkeeping, required specs, image sizes, and
 * database guards for offers and attributes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('rejection_reason');
            $table->foreignId('reviewed_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->timestamp('published_at')->nullable()->after('reviewed_at');
            $table->index(['created_by_seller_id', 'status']);
        });

        Schema::table('product_attributes', function (Blueprint $table) {
            // A product can't be submitted for review without it.
            $table->boolean('is_required')->default(false)->after('is_comparable');
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable()->after('path');
            $table->unsignedInteger('height')->nullable()->after('width');
        });

        Schema::table('brands', function (Blueprint $table) {
            $table->integer('sort_order')->default(0)->after('logo_path');
        });

        if (DB::getDriverName() === 'pgsql') {
            // jsonb re-sorts keys (shortest first), losing the order the seller
            // gave the options in ("storage" then "color"), which is the order
            // pickers are shown in. json keeps the text as sent.
            DB::statement('ALTER TABLE product_variants ALTER COLUMN options DROP DEFAULT');
            DB::statement('ALTER TABLE product_variants ALTER COLUMN options TYPE json USING options::json');
            DB::statement("ALTER TABLE product_variants ALTER COLUMN options SET DEFAULT '{}'::json");
            DB::statement("ALTER TABLE product_attributes ADD CONSTRAINT product_attributes_better_check CHECK (better IS NULL OR better IN ('higher','lower'))");
            DB::statement('ALTER TABLE seller_offers ADD CONSTRAINT seller_offers_handling_check CHECK (handling_days BETWEEN 0 AND 60)');
            DB::statement('ALTER TABLE seller_offers ADD CONSTRAINT seller_offers_warranty_check CHECK (warranty_months IS NULL OR warranty_months <= 120)');
            DB::statement('ALTER TABLE inventory ADD CONSTRAINT inventory_threshold_check CHECK (low_stock_threshold >= 0)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE product_attributes DROP CONSTRAINT IF EXISTS product_attributes_better_check');
            DB::statement('ALTER TABLE seller_offers DROP CONSTRAINT IF EXISTS seller_offers_handling_check');
            DB::statement('ALTER TABLE seller_offers DROP CONSTRAINT IF EXISTS seller_offers_warranty_check');
            DB::statement('ALTER TABLE inventory DROP CONSTRAINT IF EXISTS inventory_threshold_check');
            DB::statement('ALTER TABLE product_variants ALTER COLUMN options DROP DEFAULT');
            DB::statement('ALTER TABLE product_variants ALTER COLUMN options TYPE jsonb USING options::jsonb');
            DB::statement("ALTER TABLE product_variants ALTER COLUMN options SET DEFAULT '{}'::jsonb");
        }
        Schema::table('brands', fn (Blueprint $t) => $t->dropColumn('sort_order'));
        Schema::table('product_images', fn (Blueprint $t) => $t->dropColumn(['width', 'height']));
        Schema::table('product_attributes', fn (Blueprint $t) => $t->dropColumn('is_required'));
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['created_by_seller_id', 'status']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['submitted_at', 'reviewed_at', 'published_at']);
        });
    }
};
