<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The catalog describes WHAT exists (a product, its variants, specs,
 * images), independent of who sells it. Prices, stock and warranties are
 * per seller and live in seller_offers / inventory.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Unlimited nesting through parent_id; `path` ("/1/4/9/") makes
        // "everything under category 4" a single indexed prefix query.
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('name_ar', 120);
            $table->string('name_en', 120);
            $table->string('slug', 140)->unique();
            $table->string('icon', 60)->nullable();
            $table->string('image_path', 500)->nullable();
            $table->unsignedSmallInteger('depth')->default(0);
            $table->string('path', 500)->default('/')->index();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['parent_id', 'sort_order']);
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 120);
            $table->string('name_en', 120);
            $table->string('slug', 140)->unique();
            $table->string('logo_path', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // The canonical product: one page, many sellers.
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name_ar', 255);
            $table->string('name_en', 255)->nullable();
            $table->string('slug', 280)->unique();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            // draft -> pending_review -> active | rejected; active <-> archived
            $table->string('status', 20)->default('draft');
            // Which seller proposed it (moderation and attribution).
            $table->foreignId('created_by_seller_id')->nullable()->constrained('sellers')->nullOnDelete();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['category_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        // What a customer actually picks: "128GB · أسود". Every product has
        // at least one (the default) variant; offers point at variants.
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 64)->unique();
            $table->string('title_ar', 150)->nullable();
            $table->string('title_en', 150)->nullable();
            // {"color": "أسود", "storage": "128GB"}
            $table->jsonb('options')->default('{}');
            $table->string('barcode', 64)->nullable()->index();
            $table->unsignedInteger('weight_grams')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['product_id', 'is_active']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('disk', 30);
            $table->string('path', 500);
            $table->string('alt_ar', 255)->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->index(['product_id', 'sort_order']);
        });

        // Specifications, defined per category (a phone has RAM, a shirt has
        // material). category_id null = applies everywhere. Comparison and
        // filters read these.
        Schema::create('product_attributes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('name_ar', 120);
            $table->string('name_en', 120);
            $table->string('type', 20); // text | number | boolean | option
            $table->string('unit', 20)->nullable(); // GB, mAh, inch
            $table->jsonb('options')->nullable(); // allowed values for type=option
            $table->boolean('is_filterable')->default(false);
            $table->boolean('is_comparable')->default(true);
            // For comparison: is a bigger number better (RAM) or worse (weight)?
            $table->string('better', 10)->nullable(); // higher | lower | null
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['category_id', 'code']);
        });

        Schema::create('product_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_attribute_id')->constrained()->cascadeOnDelete();
            $table->string('value_text', 500)->nullable();
            $table->decimal('value_number', 16, 4)->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->timestamps();
            $table->unique(['product_id', 'product_attribute_id']);
            $table->index(['product_attribute_id', 'value_number']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE products ADD CONSTRAINT products_status_check CHECK (status IN ('draft','pending_review','active','rejected','archived'))");
            DB::statement("ALTER TABLE product_attributes ADD CONSTRAINT product_attributes_type_check CHECK (type IN ('text','number','boolean','option'))");
            // At most one default variant per product.
            DB::statement('CREATE UNIQUE INDEX product_variants_one_default ON product_variants (product_id) WHERE is_default');
            DB::statement('ALTER TABLE categories ADD CONSTRAINT categories_not_own_parent CHECK (parent_id IS NULL OR parent_id <> id)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_attribute_values');
        Schema::dropIfExists('product_attributes');
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
        Schema::dropIfExists('brands');
        Schema::dropIfExists('categories');
    }
};
