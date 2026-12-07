<?php

namespace Tests\Feature\Doc111;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * doc 111 D-182 — the invite migration may be run again after it stopped half-way, and
 * rolling it back switches the inviters' reward codes off before their owner column goes.
 *
 * DDL commits on its own in MySQL, so this test runs outside the usual wrapping transaction
 * and puts the schema and its rows back itself.
 */
class InviteMigrationRerunsTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'database/migrations/2026_12_06_090000_a_customer_can_invite_a_friend_with_a_code.php';

    /** No wrapping transaction: the DDL below would commit it. */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    private function migration(): Migration
    {
        return require base_path(self::FILE);
    }

    public function test_a_partial_run_can_be_run_again_and_down_switches_reward_codes_off_first(): void
    {
        $this->assertSame('cr7_delivery_test', DB::connection()->getDatabaseName(), 'only ever on the test database');

        $userId = null;
        $promoId = null;

        try {
            $userId = DB::table('users')->insertGetId([
                'name' => 'migration-test', 'phone' => '01099990001', 'type' => 'customer', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $promoId = DB::table('promo_codes')->insertGetId([
                'code' => 'GIFTMIGRATE', 'title_ar' => 'مكافأة دعوة صديق', 'title_en' => 'Invite reward', 'type' => 'fixed',
                'value' => 25, 'min_order_value' => 0, 'is_active' => true, 'owner_user_id' => $userId,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // Fully applied already: running it again changes nothing.
            $this->migration()->up();
            $this->assertTrue(Schema::hasTable('referrals'));

            // Rolled back: the reward code is off and removed before its owner column goes.
            $this->migration()->down();
            $this->assertFalse(Schema::hasTable('referrals'));
            $this->assertFalse(Schema::hasColumn('promo_codes', 'owner_user_id'));
            $this->assertFalse(Schema::hasColumn('users', 'referral_code'));
            $row = DB::table('promo_codes')->where('id', $promoId)->first();
            $this->assertSame(0, (int) $row->is_active);
            $this->assertNotNull($row->deleted_at);

            // A run that stopped after its first statements: the column without its index,
            // and the promo owner column without its key.
            DB::statement('ALTER TABLE users ADD COLUMN referral_code VARCHAR(12) NULL AFTER phone');
            DB::statement('ALTER TABLE promo_codes ADD COLUMN owner_user_id BIGINT UNSIGNED NULL AFTER cost_bearer');

            $this->migration()->up();
            $this->migration()->up();

            $this->assertTrue(Schema::hasIndex('users', ['referral_code'], 'unique'));
            $this->assertTrue(Schema::hasColumn('users', 'referred_by_user_id'));
            $this->assertTrue(collect(Schema::getForeignKeys('promo_codes'))->contains(fn ($k) => $k['columns'] === ['owner_user_id']));
            $this->assertTrue(collect(Schema::getForeignKeys('users'))->contains(fn ($k) => $k['columns'] === ['referred_by_user_id']));
            $this->assertCount(4, Schema::getForeignKeys('referrals'));
        } finally {
            // Whatever happened above, the schema is whole again and the rows are gone.
            $this->migration()->up();
            if ($promoId !== null) {
                DB::table('promo_codes')->where('id', $promoId)->delete();
            }
            if ($userId !== null) {
                DB::table('users')->where('id', $userId)->delete();
            }
        }
    }
}
