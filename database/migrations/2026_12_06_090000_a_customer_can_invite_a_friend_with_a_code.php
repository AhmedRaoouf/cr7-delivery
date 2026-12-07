<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
    /**
     * Each step is guarded, so a run that stopped half-way (MySQL commits every DDL statement
     * on its own, and a column, its index and its foreign key are separate statements) can be
     * run again and finishes the steps it did not reach.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'referral_code')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('referral_code', 12)->nullable()->after('phone');
            });
        }

        if (! Schema::hasIndex('users', ['referral_code'], 'unique')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unique('referral_code');
            });
        }

        if (! Schema::hasColumn('users', 'referred_by_user_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('referred_by_user_id')->nullable()->after('referral_code');
            });
        }

        if (! self::hasForeignKey('users', 'referred_by_user_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreign('referred_by_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('promo_codes', 'owner_user_id')) {
            Schema::table('promo_codes', function (Blueprint $table) {
                $table->foreignId('owner_user_id')->nullable()->after('cost_bearer');
            });
        }

        if (! self::hasForeignKey('promo_codes', 'owner_user_id')) {
            Schema::table('promo_codes', function (Blueprint $table) {
                $table->foreign('owner_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }

        // A table left by a stopped run may lack its keys; while it is still empty it is
        // simply made again.
        if (Schema::hasTable('referrals') && ! DB::table('referrals')->exists()
            && count(Schema::getForeignKeys('referrals')) < 4) {
            Schema::drop('referrals');
        }

        if (! Schema::hasTable('referrals')) {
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
    }

    private static function hasForeignKey(string $table, string $column): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(fn (array $key) => $key['columns'] === [$column]);
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');

        if (Schema::hasColumn('promo_codes', 'owner_user_id')) {
            // An inviter's reward code loses its owner with the column, and an ownerless code
            // is anyone's — so it is switched off and removed first.
            DB::table('promo_codes')->whereNotNull('owner_user_id')
                ->update(['is_active' => false, 'deleted_at' => now(), 'updated_at' => now()]);

            Schema::table('promo_codes', function (Blueprint $table) {
                if (self::hasForeignKey('promo_codes', 'owner_user_id')) {
                    $table->dropForeign(['owner_user_id']);
                }
                $table->dropColumn('owner_user_id');
            });
        }

        if (Schema::hasColumn('users', 'referred_by_user_id')) {
            Schema::table('users', function (Blueprint $table) {
                if (self::hasForeignKey('users', 'referred_by_user_id')) {
                    $table->dropForeign(['referred_by_user_id']);
                }
                $table->dropColumn('referred_by_user_id');
            });
        }

        if (Schema::hasColumn('users', 'referral_code')) {
            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasIndex('users', ['referral_code'], 'unique')) {
                    $table->dropUnique(['referral_code']);
                }
                $table->dropColumn('referral_code');
            });
        }
    }
};
