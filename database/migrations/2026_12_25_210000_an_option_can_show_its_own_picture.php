<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ahmed Raouf, 2026-12-25 — a dish or an item whose choices are different things at different
 * prices: «العميل يشوف الصورة عشان يختار منها».
 *
 * `product_options.image` — one of the product's **own** pictures (its cover or a gallery
 * entry), by URL. Null = the option has no picture of its own, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_options', 'image')) {
            Schema::table('product_options', function (Blueprint $table) {
                $table->string('image', 500)->nullable()->after('name_en');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_options', 'image')) {
            Schema::table('product_options', function (Blueprint $table) {
                $table->dropColumn('image');
            });
        }
    }
};
