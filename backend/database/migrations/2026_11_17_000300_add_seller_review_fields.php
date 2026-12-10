<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: why a seller or store was suspended, and database-level limits on
 * seller document types and statuses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sellers', function (Blueprint $table) {
            $table->text('suspension_reason')->nullable()->after('rejection_reason');
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->text('suspension_reason')->nullable()->after('status');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE seller_documents ADD CONSTRAINT seller_documents_type_check CHECK (type IN ('commercial_register','id_card','tax_certificate','other'))");
            DB::statement("ALTER TABLE seller_documents ADD CONSTRAINT seller_documents_status_check CHECK (status IN ('pending','accepted','rejected'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE seller_documents DROP CONSTRAINT IF EXISTS seller_documents_type_check');
            DB::statement('ALTER TABLE seller_documents DROP CONSTRAINT IF EXISTS seller_documents_status_check');
        }
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('suspension_reason'));
        Schema::table('sellers', fn (Blueprint $table) => $table->dropColumn('suspension_reason'));
    }
};
