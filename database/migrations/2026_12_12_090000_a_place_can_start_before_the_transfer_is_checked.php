<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator, 2026-12-12 — تاج محل: «عايزين نلغي تاكيد العميل بعد الدفع». On a transfer
 * (InstaPay / Vodafone Cash) the place accepted, read «لا تبدأ التحضير», and the same order
 * came back a few minutes later once the office had checked the receipt — the kitchen
 * took it for a second order and waited on the customer twice.
 *
 * `starts_without_waiting` — a single-place transfer order is confirmed the moment the
 * place accepts it, like cash: the kitchen starts, and the customer's transfer window
 * opens at the same time. A transfer that never comes turns the order into cash on
 * delivery instead of cancelling food that is already cooking. Off by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('restaurants', 'starts_without_waiting')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->boolean('starts_without_waiting')->default(false)->after('amendments_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('restaurants', 'starts_without_waiting')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->dropColumn('starts_without_waiting');
            });
        }
    }
};
