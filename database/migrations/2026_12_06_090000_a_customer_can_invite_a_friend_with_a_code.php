<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * doc 111 D-182 — «مشاركة الكود من العميل لحد من اصحابه وياخد خصم».
 *
 * Every customer carries a personal code (`users.referral_code`, written the first time it
 * is read). A friend who types it at checkout is stamped `referred_by_user_id`, and the
 * `referrals` row follows the friend's first basket: `pending` until it is delivered, then
 * `rewarded` with the inviter's personal promo code (`promo_codes.owner_user_id`), or `void`
 * when the basket is cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 12)->nullable()->unique()->after('phone');
            $table->foreignId('referred_by_user_id')->nullable()->after('referral_code')->constrained('users')->nullOnDelete();
        });

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->foreignId('owner_user_id')->nullable()->after('cost_bearer')->constrained('users')->nullOnDelete();
        });

        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('code', 12);
            $table->foreignId('order_group_id')->nullable()->constrained('order_groups')->nullOnDelete();
            // The friend's discount as it was given — a re-price after an amendment keeps it.
            $table->decimal('friend_discount', 10, 2)->default(0);
            $table->string('status', 16)->default('pending');
            $table->foreignId('reward_promo_code_id')->nullable()->constrained('promo_codes')->nullOnDelete();
            $table->timestamp('rewarded_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->index(['referrer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_by_user_id');
            $table->dropUnique(['referral_code']);
            $table->dropColumn('referral_code');
        });
    }
};
