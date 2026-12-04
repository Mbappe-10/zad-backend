<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P1.5 (ONLINE-0xx): the partner's families' products in its online store: publishing, one stock for
 * the cashier and the store, reservations, expiry, per-family online invoices, 80/6/14, the wallet record.
 */
class PartnerOnlineStoreTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private const SIG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggiVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

    private User $partnerUser;

    private string $familyToken;

    private int $familyId;

    protected function setUp(): void
    {
        parent::setUp();
        // Throttles share one counter per IP for the family portal; these flows are tested, not their rate limits.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'store_name' => 'بيت عبير', 'owner_name' => 'عبير',
            'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partnerUser = User::query()->where('email', 'p1@example.com')->firstOrFail();
        PartnerAccount::query()->firstOrFail()->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $invite = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->familyToken = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم محمد', 'store_name' => 'مطبخ أم محمد', 'phone' => '0559998877',
            'national_id' => '1098765432', 'pin' => '1357', 'pin_confirmation' => '1357', 'consent' => true,
        ])->assertCreated()->json('token');
        $this->familyId = PartnerFamily::query()->value('id');
        Sanctum::actingAs($this->partnerUser);
        $this->postJson("/api/v1/app/partner/families/{$this->familyId}/approve")->assertOk();
        $this->fam()->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])->assertOk();
    }

    private function fam(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->familyToken);
    }

    private function par(): self
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        Sanctum::actingAs($this->partnerUser);

        return $this;
    }

    private function product(string $name, float $price, int $qty, ?string $expires = null): int
    {
        $pid = $this->fam()->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $s = $this->fam()->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty, 'expires_on' => $expires]]])->json('data');
        $this->par()->postJson("/api/v1/app/partner/supply/{$s['id']}/receive", ['items' => [
            ['id' => $s['items'][0]['id'], 'accepted' => $qty, 'rejected' => 0],
        ]])->assertOk();

        return $pid;
    }

    private function sell(int $pid, int $qty): void
    {
        $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $pid, 'qty' => $qty]], 'payment_method' => 'cash',
        ])->assertCreated();
    }

    /** Statement → family approval → payout approval → cash payout, so the family can sign its receipt. */
    private function payOut(int $sid): void
    {
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/approve", ['pin' => '4821'])->assertOk();
        $due = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid)['families'][0]['due'];
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => $due])->assertOk();
    }


    /** A second approved family with a signed contract; returns [familyId, token]. */
    private function secondFamily(): array
    {
        $invite = $this->par()->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        $token = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم خالد', 'store_name' => 'حلويات أم خالد', 'phone' => '0559998866',
            'national_id' => '1098765433', 'pin' => '2468', 'pin_confirmation' => '2468', 'consent' => true,
        ])->assertCreated()->json('token');
        $id = (int) PartnerFamily::query()->latest('id')->value('id');
        $this->par()->postJson("/api/v1/app/partner/families/{$id}/approve")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])->assertOk();

        return [$id, $token];
    }

    private function productFor(string $token, string $name, float $price, int $qty, ?string $expires = null): int
    {
        $this->app['auth']->forgetGuards();
        $pid = $this->withToken($token)->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $s = $this->withToken($token)->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty, 'expires_on' => $expires]]])->json('data');
        $this->par()->postJson("/api/v1/app/partner/supply/{$s['id']}/receive", ['items' => [['id' => $s['items'][0]['id'], 'accepted' => $qty, 'rejected' => 0]]])->assertOk();

        return $pid;
    }

    private function publish(array $ids)
    {
        return $this->par()->postJson('/api/v1/app/partner/online-products/publish', ['ids' => $ids]);
    }

    private function window(int $familyProductId): Product
    {
        return Product::query()->where('partner_family_product_id', $familyProductId)->firstOrFail();
    }

    private function store(): Store
    {
        return Store::query()->where('productive_family_id', PartnerAccount::query()->value('productive_family_id'))->firstOrFail();
    }

    /** The customer's checkout, as the order controller does it: order + lines in one transaction. */
    private function order(array $lines): Order
    {
        return DB::transaction(function () use ($lines) {
            $total = collect($lines)->sum(fn ($l) => (float) $l[0]->price * $l[1]);
            $order = Order::query()->create([
                'number' => 'O-'.strtoupper(bin2hex(random_bytes(4))), 'store_id' => $this->store()->id,
                'status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_UNPAID,
                'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'tax' => 0, 'total' => $total,
            ]);
            foreach ($lines as [$product, $qty]) {
                OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name_ar,
                    'quantity' => $qty, 'unit_price' => $product->price, 'total' => round((float) $product->price * $qty, 2)]);
            }

            return $order;
        });
    }

    private function fp(int $id): object
    {
        return DB::table('partner_family_products')->where('id', $id)->first();
    }

    // ONLINE-006 / 007 / 009 / 010 / 039
    public function test_partner_chooses_what_appears_online_under_its_own_store(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $bread = $this->product('خبز', 5, 5);
        $list = collect($this->par()->getJson('/api/v1/app/partner/online-products')->assertOk()->json('data'));
        $this->assertSame('hidden', $list->firstWhere('id', $cake)['online_status']);
        $this->assertSame(0, Product::query()->whereNotNull('partner_family_product_id')->count()); // nothing published by itself

        $this->publish([$cake])->assertOk();
        $w = $this->window($cake);
        $this->assertSame($this->store()->id, $w->store_id);            // the partner's single store, not a family store
        $this->assertSame('active', $w->status);
        $this->assertTrue((bool) $w->is_available);
        $this->assertSame(0, Product::query()->where('partner_family_product_id', $bread)->count());
        $this->assertSame($this->familyId, (int) $this->fp($cake)->partner_family_id); // the real seller stays on record

        // Hide: the window goes, stock and cashier untouched.
        $this->par()->postJson('/api/v1/app/partner/online-products/hide', ['ids' => [$cake]])->assertOk();
        $this->assertSame('draft', $this->window($cake)->fresh()->status);
        $this->assertSame(5, (int) $this->fp($cake)->stock);
        $this->sell($cake, 1);
        // Another partner cannot touch these products.
        $this->assertSame(1, DB::table('partner_finance_audits')->where('action', 'online.published')->count());
    }

    // ONLINE-008: bulk, and refusal of what cannot be sold.
    public function test_bulk_publish_refuses_unavailable_or_expired_products(): void
    {
        $a = $this->product('كيكة', 10, 2);
        $b = $this->product('معمول', 10, 2, now('Asia/Riyadh')->addDay()->toDateString());
        $this->travel(2)->days(); // the معمول batch is now expired
        $out = $this->publish([$a, $b])->assertOk()->json('data');
        $this->assertSame([$a], $out['published']);
        $this->assertArrayHasKey((string) $b, $out['refused']);
        $this->par()->postJson('/api/v1/app/partner/online-products/publish-all')->assertOk();
        $this->assertSame(0, Product::query()->where('partner_family_product_id', $b)->count());
    }

    // ONLINE-013: expired units never sell at the cashier either (FEFO).
    public function test_cashier_cannot_sell_expired_units(): void
    {
        $b = $this->product('معمول', 10, 3, now('Asia/Riyadh')->addDay()->toDateString());
        $this->travel(2)->days();
        $this->par()->postJson('/api/v1/app/partner/sales', ['family_id' => $this->familyId, 'items' => [['product_id' => $b, 'qty' => 1]], 'payment_method' => 'cash'])
            ->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'منتهية الصلاحية'));
    }

    // ONLINE-011 / 012 / 015: one stock; the last piece is sold once.
    public function test_one_stock_and_the_last_piece_sells_once(): void
    {
        $cake = $this->product('كيكة', 100, 2);
        $this->publish([$cake])->assertOk();
        $this->sell($cake, 1);                                       // cashier sells one
        $order = $this->order([[$this->window($cake), 1]]);           // online takes the last one
        $this->assertSame(1, (int) $this->fp($cake)->reserved);
        $this->assertFalse((bool) $this->window($cake)->fresh()->is_available);
        // The cashier cannot sell the reserved piece…
        $this->par()->postJson('/api/v1/app/partner/sales', ['family_id' => $this->familyId, 'items' => [['product_id' => $cake, 'qty' => 1]], 'payment_method' => 'cash'])
            ->assertStatus(409);
        // …and another online order cannot either.
        try {
            $this->order([[$this->window($cake), 1]]);
            $this->fail('the last piece was sold twice');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('نفذت', json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(1, DB::table('partner_online_reservations')->count());
        $this->assertSame(1, (int) $this->fp($cake)->stock);
        $this->assertNotNull($order->id);
    }

    // ONLINE-014: an expired product can't be ordered online even if its window is still published.
    public function test_expired_stock_cannot_be_ordered_online(): void
    {
        $cake = $this->product('كيكة', 10, 2, now('Asia/Riyadh')->addDay()->toDateString());
        $this->publish([$cake])->assertOk();
        $this->travel(3)->days();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->order([[$this->window($cake), 1]]);
    }

    // ONLINE-016 / 017: failed payment and cancellation release the units.
    public function test_failed_payment_or_cancellation_releases_the_units(): void
    {
        $cake = $this->product('كيكة', 10, 3);
        $this->publish([$cake])->assertOk();
        $a = $this->order([[$this->window($cake), 2]]);
        $this->assertSame(2, (int) $this->fp($cake)->reserved);
        $a->update(['payment_status' => Order::PAYMENT_FAILED]);
        $this->assertSame(0, (int) $this->fp($cake)->reserved);
        $b = $this->order([[$this->window($cake), 3]]);
        $b->update(['status' => Order::STATUS_CANCELLED]);
        $this->assertSame(0, (int) $this->fp($cake)->reserved);
        $this->assertSame(3, (int) $this->fp($cake)->stock);
        $this->assertSame(['released'], DB::table('partner_online_reservations')->pluck('status')->unique()->values()->all());
        $this->assertSame(0, DB::table('partner_sales')->count());
    }

    // ONLINE-018 / 019 / 022 / 032 / 033: one basket, two families → one invoice each; 80/6/14 per line.
    public function test_one_order_two_families_two_invoices_and_the_80_6_14_split(): void
    {
        [$f2, $t2] = $this->secondFamily();
        $cake = $this->product('كيكة', 100, 3);
        $sweet = $this->productFor($t2, 'بسبوسة', 50, 4);
        $this->publish([$cake, $sweet])->assertOk();
        $order = $this->order([[$this->window($cake), 1], [$this->window($sweet), 2]]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);

        $sales = DB::table('partner_sales')->where('order_id', $order->id)->orderBy('partner_family_id')->get();
        $this->assertCount(2, $sales);
        $this->assertSame(['online'], $sales->pluck('channel')->unique()->values()->all());
        $this->assertSame([$this->familyId, $f2], $sales->pluck('partner_family_id')->map(fn ($v) => (int) $v)->all());
        $this->assertEqualsWithDelta(200, $sales->sum('total'), 0.001);  // the documents add up to the order
        $line = DB::table('partner_sale_items')->where('partner_sale_id', $sales[0]->id)->first();
        $this->assertEqualsWithDelta(80, $line->family_amount, 0.001);
        $this->assertEqualsWithDelta(20, $line->commission_amount, 0.001);
        $this->assertEqualsWithDelta(6, $line->zad_commission, 0.001);
        $this->assertSame(0, (int) $this->fp($cake)->reserved);
        $this->assertSame(2, (int) $this->fp($cake)->stock);

        // Paying twice (a replayed callback) never issues twice.
        $order->update(['payment_status' => Order::PAYMENT_PENDING]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $this->assertSame(2, DB::table('partner_sales')->where('order_id', $order->id)->count());

        // Not delivered yet: in the books, not in a statement.
        $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertStatus(409);
        $t = $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals');
        $this->assertEqualsWithDelta(200, $t['online_sales'], 0.001);
        $this->assertEqualsWithDelta(12, $t['zad_commission'], 0.001);      // 6% of 200, on the partner
        $this->assertEqualsWithDelta(40 - 12, $t['partner_net_after_zad'], 0.001);
        $this->sell($cake, 1);                                               // a cashier sale: zad 0
        $t = $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals');
        $this->assertEqualsWithDelta(100, $t['pos_sales'], 0.001);
        $this->assertEqualsWithDelta(12, $t['zad_commission'], 0.001);

        $order->update(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()]);
        $sid = $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()->json('data.id');
        $s = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid);
        $this->assertEqualsWithDelta(160, $s['due'], 0.001);                  // 80 online + 80 cashier, once each
    }

    // ONLINE-029 / 030 / 031: the wallet as a record, with the families' share inside it.
    public function test_wallet_record_after_the_order_is_settled_by_zad(): void
    {
        config()->set('settlements.automatic_release_enabled', false);
        $cake = $this->product('كيكة', 100, 3);
        $this->publish([$cake])->assertOk();
        $order = $this->order([[$this->window($cake), 1]]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $order->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()])->save();
        $svc = app(\App\Services\OrderSettlementService::class);
        $svc->prepare($order->fresh());
        $svc->prepare($order->fresh());
        $w = $this->par()->getJson('/api/v1/app/partner/finance/wallet')->assertOk()->json('data');
        $this->assertEqualsWithDelta(100, $w['online_sales'], 0.001);
        $this->assertEqualsWithDelta(6, $w['zad_commission'], 0.001);
        $this->assertEqualsWithDelta(94, $w['credited_to_wallet'], 0.001);
        $this->assertEqualsWithDelta(80, $w['families_due_inside'], 0.001);
        $this->assertEqualsWithDelta(14, $w['partner_net_after_zad'], 0.001);
        $this->assertSame(1, $w['settled_orders']);
        $this->assertEqualsWithDelta(94, $w['wallet']['pending'] + $w['wallet']['available'], 0.001);
    }

    // ONLINE-035: cancelled after payment, before pickup → credit note, units back on sale.
    public function test_paid_order_cancelled_before_pickup_gets_a_credit_note(): void
    {
        $cake = $this->product('كيكة', 100, 3);
        $this->publish([$cake])->assertOk();
        $order = $this->order([[$this->window($cake), 2]]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $this->assertSame(1, (int) $this->fp($cake)->stock);
        $order->update(['status' => Order::STATUS_CANCELLED]);
        $this->assertSame(1, DB::table('partner_returns')->count());
        $this->assertSame(3, (int) $this->fp($cake)->stock);
        $this->assertEqualsWithDelta(0, $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals.due'), 0.001);
        $order->update(['payment_status' => Order::PAYMENT_REFUNDED]);
        $this->assertSame(1, DB::table('partner_returns')->count()); // never twice
    }

    public function test_hidden_product_cannot_be_ordered_and_cashier_list_excludes_windows(): void
    {
        $cake = $this->product('كيكة', 10, 3);
        $this->publish([$cake])->assertOk();
        $this->par()->postJson('/api/v1/app/partner/online-products/hide', ['ids' => [$cake]])->assertOk();
        try {
            $this->order([[$this->window($cake), 1]]);
            $this->fail('a hidden product was ordered');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->addToAssertionCount(1);
        }
        $names = collect($this->par()->getJson('/api/v1/app/family/cashier/products')->json('data'))->pluck('name_ar')->all();
        $this->assertNotContains('كيكة', $names);
    }

    public function test_published_image_is_public_and_hidden_one_is_not(): void
    {
        $pid = $this->fam()->post('/api/v1/app/partner-family/products', ['name' => 'كيكة', 'price' => 10,
            'image' => \Illuminate\Http\UploadedFile::fake()->image('c.png', 20, 20)], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->get("/api/v1/app/partner-products/{$pid}/image")->assertNotFound();
        DB::table('partner_family_products')->where('id', $pid)->update(['online_status' => 'published']);
        $this->get("/api/v1/app/partner-products/{$pid}/image")->assertOk()->assertHeader('Content-Type', 'image/png');
    }
}
