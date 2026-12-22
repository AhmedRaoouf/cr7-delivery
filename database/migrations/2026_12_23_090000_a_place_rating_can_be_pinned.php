<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator, 2026-12-23 — تاج محل: «ترفع تقييم تاج محل لـ 5، ميقلش يفضل ثابت».
 *
 * `rating_pinned` — when set, it is the place's `rating_avg` whatever the customers send:
 * a new rating is still stored and still counted in `rating_count`, but the average the
 * app, the browse sorts and the dishes show stays at the pinned value. Null = the real
 * average, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('restaurants', 'rating_pinned')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->decimal('rating_pinned', 3, 2)->nullable()->after('rating_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('restaurants', 'rating_pinned')) {
            Schema::table('restaurants', function (Blueprint $table) {
                $table->dropColumn('rating_pinned');
            });
        }
    }
};
