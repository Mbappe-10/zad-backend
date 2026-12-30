<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierCreditEntry;
use App\Models\FamilyCashierGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FeatureRollout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «دفتر الآجل»: the debt is written with the sale, paid back in parts, and never mixed with today's money. */
final class CashierCreditTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private User $owner;

    private Product $juice;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->owner, $this->store] = $this->shop('CR1', '0551113331');
        $this->juice = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'كركديه', 'price' => 25, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        app(FeatureRollout::class)->save('credit_book', 'pilot', [$this->store->id], null);
        Sanctum::actingAs($this->owner);
    }

    /** @return array{User, Store} */
    private function shop(string $code, string $phone): array
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-'.$code, 'owner_name' => 'محل', 'phone' => $phone, 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'محل '.$code, 'slug' => strtolower($code), 'status' => 'active', 'is_open' => true]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);

        return [$user, $store];
    }

    private function customer(array $extra = []): int
    {
        return $this->postJson(self::URL.'/credit/customers', $extra + ['name' => 'بقالة النخيل', 'phone' => '0559998877'])
            ->assertCreated()->json('data.customer.id');
    }

    private function sell(int $customer, int $qty = 2, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/sales', $extra + ['items' => [['product_id' => $this->juice->id, 'quantity' => $qty]],
            'payment_method' => 'credit', 'channel' => 'shop', 'credit_customer_id' => $customer]);
    }

    public function test_a_credit_sale_is_owed_paid_in_parts_and_kept_apart_from_the_days_cash(): void
    {
        $id = $this->customer();
        $this->sell($id, 2, ['credit_due_on' => now('Asia/Riyadh')->addDays(5)->toDateString()])->assertCreated()
            ->assertJsonPath('data.payment_method_label', 'آجل')->assertJsonPath('data.status_label', 'آجل')->assertJsonPath('data.customer_name', 'بقالة النخيل');
        $this->getJson(self::URL.'/credit')->assertOk()->assertJsonPath('data.totals.owed', 50)->assertJsonPath('data.totals.overdue', 0);
        $this->postJson(self::URL."/credit/customers/{$id}/payments", ['amount' => 20, 'method' => 'cash'])->assertCreated()->assertJsonPath('data.customer.balance', 30);
        $this->postJson(self::URL."/credit/customers/{$id}/payments", ['amount' => 20, 'method' => 'cash'])->assertStatus(409);
        $this->travel(1)->minutes();
        $this->postJson(self::URL."/credit/customers/{$id}/payments", ['amount' => 30.5, 'method' => 'cash'])->assertStatus(422);

        $day = $this->getJson(self::URL.'/day')->assertOk()->json('data');
        $this->assertSame(['credit'], array_column($day['methods'], 'method'));
        $this->assertEquals([['method' => 'cash', 'label' => 'كاش', 'count' => 1, 'total' => 20]], $day['credit_collected']);

        $this->travel(6)->days();
        $this->getJson(self::URL.'/credit')->assertJsonPath('data.totals.overdue', 30);
        $statement = $this->getJson(self::URL."/credit/customers/{$id}")->assertOk()->json('data');
        $this->assertStringContainsString('30 ر.س حان موعدها', $statement['reminder']['text']);
        $this->assertSame([30.0, 50.0], array_map('floatval', array_column($statement['lines'], 'balance')));
    }

    public function test_the_limit_and_a_stopped_account_leave_no_sale_behind(): void
    {
        $id = $this->customer(['credit_limit' => 60]);
        $this->sell($id)->assertCreated();
        $this->travel(1)->minutes();
        $this->sell($id, 1)->assertStatus(422);
        $this->assertSame(1, SaleReceipt::query()->count());
        $this->assertSame(1, CashierCreditEntry::query()->count());
        $this->patchJson(self::URL."/credit/customers/{$id}", ['credit_limit' => null, 'stopped' => true])->assertOk();
        $this->travel(1)->minutes();
        $this->sell($id, 1)->assertStatus(422);
        $this->assertSame(1, SaleReceipt::query()->count());
        // Paying back still works.
        $this->postJson(self::URL."/credit/customers/{$id}/payments", ['amount' => 50, 'method' => 'transfer'])->assertCreated()->assertJsonPath('data.reminder', null);
    }

    public function test_returned_goods_come_off_the_debt_not_out_of_the_drawer(): void
    {
        $id = $this->customer();
        $receipt = $this->sell($id)->assertCreated()->json('data.id');
        $this->getJson(self::URL."/receipts/{$receipt}/returnable")->assertOk()->assertJsonCount(1, 'data.methods')->assertJsonPath('data.methods.0.key', 'credit');
        $body = ['lines' => [['line' => 0, 'quantity' => 1]], 'reason' => 'خطأ في الطلب'];
        $this->postJson(self::URL."/receipts/{$receipt}/returns", $body + ['refund_method' => 'cash'])->assertStatus(422);
        $this->postJson(self::URL."/receipts/{$receipt}/returns", $body + ['refund_method' => 'credit'])->assertCreated();
        $this->getJson(self::URL."/credit/customers/{$id}")->assertJsonPath('data.customer.balance', 25);

        $cash = $this->postJson(self::URL.'/sales', ['items' => [['product_id' => $this->juice->id, 'quantity' => 1]], 'payment_method' => 'cash', 'channel' => 'shop'])->assertCreated()->json('data.id');
        $this->postJson(self::URL."/receipts/{$cash}/returns", $body + ['refund_method' => 'credit'])->assertStatus(422);
    }

    public function test_the_owner_corrects_with_a_new_line_and_nothing_is_erased(): void
    {
        $id = $this->customer(['opening_balance' => 100]);
        $this->postJson(self::URL."/credit/customers/{$id}/payments", ['amount' => 40, 'method' => 'cash'])->assertCreated();
        $payment = CashierCreditEntry::query()->where('kind', 'payment')->sole();
        $this->postJson(self::URL."/credit/entries/{$payment->id}/reverse", [])->assertStatus(422);
        $this->postJson(self::URL."/credit/entries/{$payment->id}/reverse", ['note' => 'سجلتها على عميل غلط'])->assertCreated()->assertJsonPath('data.customer.balance', 100);
        $this->postJson(self::URL."/credit/entries/{$payment->id}/reverse", ['note' => 'مرة ثانية'])->assertStatus(422);
        $this->postJson(self::URL."/credit/customers/{$id}/adjust", ['amount' => -15, 'note' => 'سامحته'])->assertCreated()->assertJsonPath('data.customer.balance', 85);
        $this->postJson(self::URL."/credit/customers/{$id}/adjust", ['amount' => -90, 'note' => 'أكثر من اللي عليه'])->assertStatus(422);
        $this->assertSame(4, CashierCreditEntry::query()->count());
    }

    public function test_an_employee_collects_into_her_shift_and_needs_the_permission(): void
    {
        $id = $this->customer(['opening_balance' => 100]);
        $noof = $this->postJson(self::URL.'/staff', ['name' => 'نوف', 'role' => 'cashier', 'pin' => '4817'])->assertCreated()->json('data');
        $ownerRow = collect($this->getJson(self::URL.'/staff')->assertOk()->json('data.staff'))->firstWhere('role', 'owner');
        $this->patchJson(self::URL.'/staff/'.$ownerRow['id'], ['pin' => '9253'])->assertOk(); // a device needs the owner's PIN
        $token = $this->postJson(self::URL.'/devices', ['kind' => 'cashier', 'name' => 'آيباد'])->assertCreated()->json('data.token');
        $unlock = function () use ($token, $noof): array {
            $this->app['auth']->forgetGuards();
            $staff = $this->withHeaders(['X-Cashier-Device' => $token])->postJson('/api/v1/cashier-device/unlock', ['staff_id' => $noof['id'], 'pin' => '4817'])->assertOk()->json('data.staff_token');

            return ['X-Cashier-Device' => $token, 'X-Cashier-Staff' => $staff];
        };
        $base = '/api/v1/cashier-device/cashier';
        $this->withHeaders($unlock())->getJson($base.'/credit')->assertForbidden();
        $this->flushHeaders();
        Sanctum::actingAs($this->owner);
        $this->patchJson(self::URL.'/staff/'.$noof['id'], ['permissions' => ['sell', 'credit']])->assertOk();

        $as = $unlock();
        $this->withHeaders($as)->postJson($base."/credit/customers/{$id}/payments", ['amount' => 60, 'method' => 'cash'])->assertStatus(422);
        $this->withHeaders($as)->postJson($base.'/shift/open', ['opening_cash' => 10])->assertCreated();
        $this->withHeaders($as)->postJson($base."/credit/customers/{$id}/payments", ['amount' => 60, 'method' => 'cash'])->assertCreated();
        $this->withHeaders($as)->postJson($base."/credit/customers/{$id}/adjust", ['amount' => -40, 'note' => 'سماح'])->assertForbidden();
        $this->withHeaders($as)->patchJson($base."/credit/customers/{$id}", ['credit_limit' => 9999])->assertForbidden();
        $closed = $this->withHeaders($as)->postJson($base.'/shift/close', ['counted_cash' => 70])->assertOk()->json('data');
        $this->assertEquals(70, $closed['expected_cash']);
    }

    public function test_a_closed_feature_sells_no_new_credit_but_old_debts_are_still_collected(): void
    {
        $id = $this->customer();
        $this->sell($id)->assertCreated();
        app(FeatureRollout::class)->save('credit_book', 'off', [], null);
        $this->travel(1)->minutes();
        $this->sell($id)->assertForbidden();
        $this->postJson(self::URL.'/credit/customers', ['name' => 'جديد', 'phone' => '0551234567'])->assertForbidden();
        $this->postJson(self::URL."/credit/customers/{$id}/payments", ['amount' => 50, 'method' => 'cash'])->assertCreated();

        [$other] = $this->shop('CR2', '0551113332');
        Sanctum::actingAs($other);
        $this->getJson(self::URL.'/credit')->assertForbidden();
        app(FeatureRollout::class)->save('credit_book', 'all', [], null);
        $this->getJson(self::URL.'/credit')->assertOk()->assertJsonCount(0, 'data.customers');
        $this->getJson(self::URL."/credit/customers/{$id}")->assertNotFound();
        $this->getJson(self::URL)->assertJsonPath('data.credit_open', true);
    }
}
