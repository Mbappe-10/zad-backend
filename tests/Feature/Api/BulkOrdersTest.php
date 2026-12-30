<?php

namespace Tests\Feature\Api;

use App\Models\AppGuestSession;
use App\Models\AppProfile;
use App\Models\CashierBulkOrder;
use App\Models\CustomRequest;
use App\Models\FamilyCashierGrant;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FeatureRollout;
use App\Services\App\GuestSessionAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «طلبات الكميات»: a deposit is not a sale until delivery; online it ends as a normal paid order. */
final class BulkOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private User $owner;

    private Product $cake;

    protected function setUp(): void
    {
        parent::setUp();
        $family = ProductiveFamily::query()->create(['code' => 'PF-BLK', 'owner_name' => 'محل', 'phone' => '0551114441', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'محل الكميات', 'slug' => 'blk', 'status' => 'active', 'is_open' => true,
            'pickup_address' => 'مكة', 'pickup_latitude' => 21.43, 'pickup_longitude' => 39.83]);
        $this->owner = User::factory()->create();
        AppProfile::query()->create(['user_id' => $this->owner->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);
        $this->cake = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'معمول', 'price' => 10, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        app(FeatureRollout::class)->save('bulk_orders', 'pilot', [$this->store->id], null);
        Sanctum::actingAs($this->owner);
    }

    private function book(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/bulk-orders', $extra + ['customer_name' => 'كافيه الركن', 'customer_phone' => '0559998877',
            'items' => [['product_id' => $this->cake->id, 'quantity' => 100, 'unit_price' => 7]], 'deliver_at' => now()->addDays(3)->toIso8601String(),
            'deposit' => 200, 'method' => 'cash']);
    }

    public function test_the_deposit_is_the_days_money_and_the_sale_comes_with_the_delivery(): void
    {
        $id = $this->book()->assertCreated()->assertJsonPath('data.total', 700)->assertJsonPath('data.paid', 200)->assertJsonPath('data.left', 500)->json('data.id');
        $day = $this->getJson(self::URL.'/day')->assertOk()->json('data');
        $this->assertSame([], $day['methods']);
        $this->assertEquals([['method' => 'cash', 'label' => 'كاش', 'count' => 1, 'total' => 200]], $day['bulk_collected']);
        $this->assertSame(0, SaleReceipt::query()->count());

        $this->postJson(self::URL."/bulk-orders/{$id}/payments", ['amount' => 501, 'method' => 'cash'])->assertStatus(422);
        $this->postJson(self::URL."/bulk-orders/{$id}/payments", ['amount' => 100, 'method' => 'transfer'])->assertCreated()->assertJsonPath('data.left', 400);
        $this->postJson(self::URL."/bulk-orders/{$id}/deliver")->assertStatus(422);
        $this->assertSame(0, SaleReceipt::query()->count());
        $this->postJson(self::URL."/bulk-orders/{$id}/deliver", ['method' => 'cash'])->assertOk()
            ->assertJsonPath('data.status', 'delivered')->assertJsonPath('receipt.payment_method_label', 'مدفوع على دفعات')->assertJsonPath('receipt.total', 700);
        $this->postJson(self::URL."/bulk-orders/{$id}/deliver", ['method' => 'cash'])->assertStatus(422);
        $this->assertSame(1, SaleReceipt::query()->count());
        $this->assertSame(700.0, (float) CashierBulkOrder::query()->findOrFail($id)->payments()->sum('amount'));
    }

    public function test_a_cancelled_order_gives_back_no_more_than_was_paid(): void
    {
        $id = $this->book()->json('data.id');
        $this->postJson(self::URL."/bulk-orders/{$id}/cancel", ['reason' => 'العميل اعتذر', 'refund' => 201, 'method' => 'cash'])->assertStatus(422);
        $this->postJson(self::URL."/bulk-orders/{$id}/cancel", ['reason' => 'العميل اعتذر', 'refund' => 150, 'method' => 'cash'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.paid', 50);
        $this->postJson(self::URL."/bulk-orders/{$id}/payments", ['amount' => 10, 'method' => 'cash'])->assertStatus(422);
        $this->getJson(self::URL.'/bulk-orders?status=done')->assertOk()->assertJsonCount(1, 'data.orders')->assertJsonCount(2, 'data.orders.0.payments');
    }

    public function test_a_closed_feature_takes_nothing_new_but_finishes_what_was_taken(): void
    {
        $id = $this->book()->json('data.id');
        app(FeatureRollout::class)->save('bulk_orders', 'off', [], null);
        $this->book()->assertForbidden();
        $this->getJson(self::URL)->assertJsonPath('data.bulk_book', true)->assertJsonPath('data.new_features', []);
        $this->postJson(self::URL."/bulk-orders/{$id}/deliver", ['method' => 'cash'])->assertOk();
    }

    public function test_a_wholesale_request_inside_the_app_ends_as_a_normal_order(): void
    {
        $this->getJson('/api/v1/app/stores/'.$this->store->id.'/products')->assertOk()->assertJsonFragment(['bulk_orders_enabled' => true]);
        auth()->forgetGuards();
        $guest = AppGuestSession::query()->create(['device_id' => 'blk-device', 'last_seen_at' => now()]);
        [$token] = app(GuestSessionAuthenticator::class)->issue($guest);
        $headers = ['X-Guest-Session' => (string) $guest->id, GuestSessionAuthenticator::HEADER => $token, 'X-Device-ID' => 'blk-device'];
        $ask = ['store_id' => $this->store->id, 'bulk_items' => [['product_id' => $this->cake->id, 'quantity' => 60]], 'description' => 'لزواج، كلمني 0551234567',
            'delivery_at' => now()->addDays(10)->toIso8601String(), 'contact_phone' => '0559998877', 'latitude' => 21.4225, 'longitude' => 39.8262, 'address' => ['label' => 'العزيزية']];
        $this->withHeaders($headers)->postJson('/api/v1/app/custom-requests', ['delivery_at' => now()->addHours(5)->toIso8601String()] + $ask)->assertStatus(422);
        $made = $this->withHeaders($headers)->postJson('/api/v1/app/custom-requests', $ask)->assertCreated()
            ->assertJsonPath('data.bulk_items.0.quantity', 60)->assertJsonPath('data.budget_max', 600);
        $this->assertStringNotContainsString('0551234567', $made->json('data.description'));
        $id = $made->json('data.id');

        Sanctum::actingAs($this->owner);
        $this->travel(20)->hours();
        $offer = $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 480])->assertOk()->json('data.offer.id');
        $this->travel(5)->hours();
        auth()->forgetGuards();
        $orderId = $this->withHeaders($headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$offer}/accept")->assertOk()->json('data.id');
        $order = Order::query()->findOrFail($orderId);
        $this->assertSame(480.0, (float) $order->subtotal);
        $this->assertSame(Order::PAYMENT_UNPAID, $order->payment_status);
        $this->assertSame('agreed', CustomRequest::query()->findOrFail($id)->status);
    }
}
