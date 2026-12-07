<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * doc 112, D-184…D-188 — «ابعت الروشتة للصيدلية».
     *
     * Additive only: one table for the request and its quote, and one nullable column on
     * `orders` naming the request an order came from. The order itself is an ordinary
     * `order_groups` + `orders` row; nothing else about the pipeline changes.
     *
     * - `images` — `[{path, mime, bytes, width, height}]` on the private `local` disk. Never a
     *   URL: each audience reads them through its own authorised route.
     * - `expires_at` moves with the state (the pharmacy's answer window, then the quote's).
     * - `city_id` / `service_zone_id` come from the delivery address, so `AdminScope` filters
     *   the requests exactly as it filters orders (D-51).
     */
    public function up(): void
    {
        Schema::create('prescription_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->nullable()->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('restaurant_id')->constrained('restaurants')->cascadeOnDelete();
            $table->foreignId('address_id')->nullable()->constrained('user_addresses')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->foreignId('service_zone_id')->nullable()->constrained('service_zones')->nullOnDelete();
            $table->json('address_snapshot')->nullable();
            $table->string('delivery_address_text', 500)->nullable();
            $table->string('status', 24)->default('pending');
            $table->json('images');
            $table->string('note', 500)->nullable();
            $table->timestamp('expires_at')->nullable();

            $table->decimal('quote_total', 12, 2)->nullable();
            $table->json('quote_items')->nullable();
            $table->string('quote_note', 500)->nullable();
            $table->unsignedSmallInteger('quote_prep_minutes')->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->foreignId('quoted_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('declined_by', 16)->nullable();
            $table->string('decline_reason_code', 32)->nullable();
            $table->string('decline_note', 300)->nullable();

            $table->foreignId('order_group_id')->nullable()->constrained('order_groups')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['restaurant_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('prescription_request_id')->nullable()->after('order_group_id')
                ->constrained('prescription_requests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'prescription_request_id')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('prescription_request_id');
            });
        }

        Schema::dropIfExists('prescription_requests');
    }
};
