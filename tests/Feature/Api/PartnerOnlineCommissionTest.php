<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\PartnerAccount;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Services\OrderSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P1.5 urgent fix: an order from a partner's store in the ZAD market is settled with the partner's own
 * ZAD Sync rate (6% by default, set per partner by admins), frozen when the order is placed — never with the
 * direct families' commission rules. Direct families are unchanged.
 */
final class PartnerOnlineCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('settlements.automatic_release_enabled', false);
        // Direct families pay 15% through an active store rule; partners must never get it.
        DB::table('commission_rules')->insert([
            'name' => 'Direct families 15%', 'beneficiary_type' => 'store', 'calculation_type' => 'percentage',
            'value' => 15, 'priority' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // The partner plan's default ZAD Sync rate (seeded by the partner migration) is 6%.
    }

    private function store(bool $partner, ?float $rate = null): Store
    {
        $tag = bin2hex(random_bytes(4));
        $family = ProductiveFamily::query()->create(['code' => 'F-'.$tag, 'owner_name' => 'x', 'phone' => '05'.random_int(10000000, 99999999), 'status' => 'active']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'متجر '.$tag, 'slug' => 's-'.$tag, 'status' => 'active', 'is_open' => true]);
        if ($partner) {
            PartnerAccount::query()->create(['productive_family_id' => $family->id, 'legal_name' => 'بيت عبير', 'status' => 'active', 'zad_commission_rate' => $rate]);
        }

        return $store;
    }

    private function order(Store $store, float $subtotal = 100): Order
    {
        return Order::query()->create([
            'number' => 'O-'.strtoupper(bin2hex(random_bytes(4))), 'store_id' => $store->id,
            'status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_UNPAID,
            'subtotal' => $subtotal, 'delivery_fee' => 0, 'discount' => 0, 'tax' => 0, 'total' => $subtotal,
        ]);
    }

    private function settle(Order $order)
    {
        $order->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()])->save();

        return app(OrderSettlementService::class)->prepare($order->fresh());
    }

    // ONLINE-001
    public function test_direct_family_commission_is_unchanged(): void
    {
        $s = $this->settle($this->order($this->store(false)));
        $this->assertEqualsWithDelta(15, $s->family_commission, 0.001);
        $this->assertEqualsWithDelta(85, $s->family_net, 0.001);
        $this->assertSame(0, DB::table('partner_order_terms')->count());
        $this->assertArrayNotHasKey('partner_terms', (array) $s->calculation_snapshot);
    }

    // ONLINE-002 / 003 / 024: 100 SAR from the partner's store → ZAD 6, partner 94; the 15% family rule is ignored.
    public function test_partner_store_order_uses_the_partner_rate_not_family_rules(): void
    {
        $order = $this->order($this->store(true));
        $terms = DB::table('partner_order_terms')->where('order_id', $order->id)->first();
        $this->assertNotNull($terms, 'terms are frozen when the order is placed');
        $this->assertEqualsWithDelta(6, (float) $terms->zad_rate, 0.001);

        $s = $this->settle($order);
        $this->assertEqualsWithDelta(6, $s->family_commission, 0.001);
        $this->assertEqualsWithDelta(94, $s->family_net, 0.001);
        $snap = (array) $s->calculation_snapshot;
        $this->assertSame('partner_store', $snap['partner_terms']['model']);
        $this->assertNull($snap['family_rule_id']);
    }

    public function test_admin_rate_for_one_partner_is_used(): void
    {
        $s = $this->settle($this->order($this->store(true, 7)));
        $this->assertEqualsWithDelta(7, $s->family_commission, 0.001);
    }

    // ONLINE-037: the rate in force when the order was placed is the one that counts.
    public function test_rate_changes_after_the_order_do_not_touch_it(): void
    {
        $store = $this->store(true);
        $order = $this->order($store, 250);
        PartnerAccount::query()->update(['zad_commission_rate' => 9]);
        $s = $this->settle($order);
        $this->assertEqualsWithDelta(15, $s->family_commission, 0.001); // 6% of 250
        $this->assertEqualsWithDelta(22.5, $this->settle($this->order($store, 250))->family_commission, 0.001); // new order: 9%
    }

    // ONLINE-028 / 029: settling twice never charges or credits twice.
    public function test_commission_and_wallet_credit_happen_once(): void
    {
        $order = $this->order($this->store(true));
        $a = $this->settle($order);
        $b = app(OrderSettlementService::class)->prepare($order->fresh());
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, DB::table('order_settlements')->where('order_id', $order->id)->count());
        $this->assertSame(1, DB::table('wallet_transactions')->where('reference', "SET-{$order->id}-FAMILY")->count());
        $this->assertSame(1, DB::table('partner_order_terms')->where('order_id', $order->id)->count());
    }

    // ONLINE-040: report the partner orders settled the old way, change nothing.
    public function test_dry_run_reports_old_partner_orders_without_changing_anything(): void
    {
        $order = $this->order($this->store(true));
        DB::table('partner_order_terms')->where('order_id', $order->id)->delete(); // as if placed before the fix
        $s = $this->settle($order);
        $this->assertEqualsWithDelta(15, $s->family_commission, 0.001);

        $tables = ['order_settlements', 'wallet_transactions', 'wallets', 'order_commissions', 'partner_order_terms', 'financial_ledger_entries'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => md5(json_encode(DB::table($t)->orderBy('id')->get()))])->all();
        Artisan::call('partners:online-commission-dry-run', ['--json' => true]);
        $rows = json_decode(Artisan::output(), true);
        $after = collect($tables)->mapWithKeys(fn ($t) => [$t => md5(json_encode(DB::table($t)->orderBy('id')->get()))])->all();
        $this->assertSame($before, $after, 'the dry run wrote to the database');

        $this->assertCount(1, $rows['orders']);
        $row = $rows['orders'][0];
        $this->assertSame($order->id, $row['order_id']);
        $this->assertEqualsWithDelta(15, $row['commission_applied'], 0.001);
        $this->assertEqualsWithDelta(15, $row['rate_applied'], 0.001);
        $this->assertEqualsWithDelta(6, $row['partner_rate_today'], 0.001);
        $this->assertEqualsWithDelta(9, $row['difference_if_today_rate'], 0.001);
        $this->assertTrue($row['needs_agreement_check']);
        $this->assertFalse($rows['applied']);
    }
}
