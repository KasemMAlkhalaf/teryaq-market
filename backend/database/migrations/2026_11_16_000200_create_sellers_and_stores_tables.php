<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A seller is the business (person or company) that applies, gets verified
 * and is paid. It runs one or more stores, which are what customers see.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sellers', function (Blueprint $table) {
            $table->id();
            // The account that applied and owns the business.
            $table->foreignId('owner_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('type', 20); // individual | company
            $table->string('legal_name', 200);
            $table->string('commercial_register_no', 50)->nullable();
            $table->string('tax_number', 50)->nullable();
            $table->string('contact_phone', 20);
            $table->string('contact_email')->nullable();
            $table->string('city', 100);
            $table->string('address', 300);
            // pending -> approved | rejected; approved <-> suspended
            $table->string('status', 20)->default('pending')->index();
            // Per-seller override in basis points (800 = 8%); null = default.
            $table->unsignedSmallInteger('commission_rate_bp')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Verification files live on the PRIVATE disk; only paths are stored.
        Schema::create('seller_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40); // commercial_register | id_card | tax_certificate | other
            $table->string('disk', 30);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->string('status', 20)->default('pending'); // pending | accepted | rejected
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('slug', 170)->unique();
            $table->text('description')->nullable();
            $table->string('logo_path', 500)->nullable();
            $table->string('banner_path', 500)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('city', 100);
            $table->string('address', 300)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->text('return_policy')->nullable();
            $table->string('status', 20)->default('inactive')->index(); // inactive | active | suspended
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('rating_count')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        // Who may work in a store, and as what.
        Schema::create('store_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20); // owner | manager | staff
            // Extra fine-grained rights for staff, e.g. ["orders.process"].
            $table->jsonb('permissions')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'user_id']);
            $table->index('user_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE sellers ADD CONSTRAINT sellers_type_check CHECK (type IN ('individual','company'))");
            DB::statement("ALTER TABLE sellers ADD CONSTRAINT sellers_status_check CHECK (status IN ('pending','approved','rejected','suspended'))");
            DB::statement('ALTER TABLE sellers ADD CONSTRAINT sellers_commission_check CHECK (commission_rate_bp IS NULL OR commission_rate_bp <= 10000)');
            DB::statement("ALTER TABLE stores ADD CONSTRAINT stores_status_check CHECK (status IN ('inactive','active','suspended'))");
            DB::statement("ALTER TABLE store_users ADD CONSTRAINT store_users_role_check CHECK (role IN ('owner','manager','staff'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('store_users');
        Schema::dropIfExists('stores');
        Schema::dropIfExists('seller_documents');
        Schema::dropIfExists('sellers');
    }
};
