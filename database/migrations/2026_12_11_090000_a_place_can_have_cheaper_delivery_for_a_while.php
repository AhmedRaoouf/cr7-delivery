<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator, 2026-12-11 — «عايزين يعملوا الدليفري نص السعر» on تاج هايبر for a week.
 *
 * A delivery discount is a percentage off the delivery fee (never off the food), for
 * some places or every place, between two moments. No code is typed: an active one
 * applies by itself. `captain_full_pay` keeps the captain's earning on the fee before
 * the discount — the platform carries the difference.
 *
 * `order_groups.delivery_discount_amount` is what the customer did not pay; each sub-order's
 * `delivery_discount_share` is the part of it its captain is still paid on (0 when the
 * captain shares the discount).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('delivery_discounts')) {
            Schema::create('delivery_discounts', function (Blueprint $table) {
                $table->id();
                $table->string('title_ar', 120)->nullable();
                $table->unsignedTinyInteger('percent');
                $table->json('restaurant_ids')->nullable();
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('captain_full_pay')->default(true);
                $table->foreignId('created_by')->nullable();
                $table->timestamps();
                $table->index(['is_active', 'starts_at', 'ends_at']);
            });
        }

        if (! Schema::hasColumn('order_groups', 'delivery_discount_id')) {
            Schema::table('order_groups', function (Blueprint $table) {
                $table->unsignedBigInteger('delivery_discount_id')->nullable();
            });
        }

        if (! Schema::hasColumn('order_groups', 'delivery_discount_amount')) {
            Schema::table('order_groups', function (Blueprint $table) {
                $table->decimal('delivery_discount_amount', 10, 2)->default(0);
            });
        }

        if (! Schema::hasColumn('orders', 'delivery_discount_share')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('delivery_discount_share', 10, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'delivery_discount_share')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('delivery_discount_share'));
        }
        if (Schema::hasColumn('order_groups', 'delivery_discount_amount')) {
            Schema::table('order_groups', fn (Blueprint $table) => $table->dropColumn('delivery_discount_amount'));
        }
        if (Schema::hasColumn('order_groups', 'delivery_discount_id')) {
            Schema::table('order_groups', fn (Blueprint $table) => $table->dropColumn('delivery_discount_id'));
        }
        Schema::dropIfExists('delivery_discounts');
    }
};
