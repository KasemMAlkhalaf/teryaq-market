<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online payments (Teryaq Bank): what was actually charged and what has
 * been refunded, so partial cancellations refund exactly the difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->bigInteger('paid_minor')->default(0);
            $table->bigInteger('refunded_minor')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->index(['provider', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['provider', 'reference']);
            $table->dropColumn(['paid_minor', 'refunded_minor', 'expires_at']);
        });
    }
};
