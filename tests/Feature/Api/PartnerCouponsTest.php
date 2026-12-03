<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyStorePurchase;
use App\Models\FamilySubscriptionCoupon;
use App\Models\PartnerAccount;
use App\Models\PartnerCouponAudit;
use App\Models\PartnerStoreCoupon;
use App\Models\PartnerSubscriptionCoupon;
use App\Models\PlatformControl;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\RolePortalRecord;
use App\Models\Store;
use App\Models\User;
use App\Services\Partners\PartnerStoreCouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Acceptance tests for «ZAD SYNC — PARTNER COUPONS UPDATE V2.1». Names carry the spec's TEST numbers. */
class PartnerCouponsTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2_contracts');
        config([
            'zad_family_subscription_payment.enabled' => true,
            'moyasar.non_live_isolated' => true,
            'moyasar.test_publishable_key' => 'pk_test_fake',
            'moyasar.test_secret_key' => 'sk_test_fake',
        ]);
        PlatformControl::query()->create(['section' => 'family_subscriptions', 'value' => ['enabled' => true]]);
        PlatformControl::query()->create(['section' => 'services', 'value' => ['paymentGatewayEnabled' => true, 'paymentMode' => 'sandbox']]);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        RolePortalRecord::query()->where('role', 'partner')->where('module', 'contract')->update(['status' => 'published']);
    }

    /** Registers a partner through the public API, signs the contract, and returns its user. */
    private function partner(string $phone = '0551230001', string $email = 'p1@example.com', bool $sign = true): User
    {
        $this->registerPartnerViaGoogle($email, [
            'legal_name' => 'مؤسسة بيت عبير', 'unified_number' => '7012345673', 'store_name' => 'بيت عبير',
            'owner_name' => 'عبير', 'phone' => $phone, 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated()->assertJsonPath('partner.status', 'pending_contract');
        $user = User::query()->where('email', $email)->firstOrFail();
        if ($sign) {
            Sanctum::actingAs($user);
            $contract = $this->getJson('/api/v1/app/partner/portal/contract')->assertOk()->json('data.contract');
            $this->postJson('/api/v1/app/partner/portal/contract', [
                'contract_id' => $contract['id'], 'accepted' => true, 'signature_base64' => 'data:image/png;base64,AAAA',
            ])->assertOk();
            $this->assertSame('pending_payment', PartnerAccount::query()->latest('id')->value('status'));
        }

        return $user;
    }

    private function account(User $user): PartnerAccount
    {
        return PartnerAccount::query()->where('productive_family_id', AppProfile::query()->where('user_id', $user->id)->value('productive_family_id'))->firstOrFail();
    }

    private function store(User $user): Store
    {
        return Store::query()->where('productive_family_id', $this->account($user)->productive_family_id)->firstOrFail();
    }

    private function moyasarPays(): void
    {
        Http::fake(function () {
            $purchase = FamilyStorePurchase::query()->latest('id')->firstOrFail();

            return Http::response([
                'id' => $purchase->given_id, 'status' => 'paid', 'amount' => $purchase->amount_halalas,
                'currency' => 'SAR', 'live' => false,
                'metadata' => ['family_store_purchase_id' => (string) $purchase->id,
                    'productive_family_id' => (string) $purchase->productive_family_id, 'environment' => 'sandbox'],
            ]);
        });
    }

    private function subscriptionCoupon(array $attrs = []): int
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/admin/partners/subscription-coupons', array_replace([
            'code' => 'PARTNER20', 'name' => 'خصم الشركاء', 'discount_type' => 'fixed', 'discount_value' => 20,
        ], $attrs))->assertCreated()->json('data.id');
    }

    /** A partner with a 20% commission on its families and a product priced 100 SAR. */
    private function sellingPartner(string $phone = '0551230001', string $email = 'p1@example.com'): array
    {
        $user = $this->partner($phone, $email);
        $this->account($user)->update(['partner_commission_rate' => 20]);
        $product = Product::query()->create(['store_id' => $this->store($user)->id, 'name_ar' => 'معمول', 'price' => 100,
            'status' => 'active', 'is_available' => true]);

        return [$user, $product];
    }

    private function storeCoupon(User $user, array $attrs = []): array
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/v1/app/partner/store-coupons', array_replace([
            'code' => 'ABEER10', 'name' => 'خصم 10', 'discount_type' => 'percentage', 'discount_value' => 10,
        ], $attrs))->assertCreated()->json('data');
    }

    private function approve(int $id, array $body = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson("/api/admin/partners/store-coupons/{$id}/approve", $body);
    }

    private function cart(Store $store, string $code, int $qty = 1, string $customer = 'c1'): array
    {
        $product = Product::query()->where('store_id', $store->id)->firstOrFail();

        return app(PartnerStoreCouponService::class)->quoteCart($store, $code, [['product_id' => $product->id, 'quantity' => $qty]], $customer);
    }

    public function test_01_admin_subscription_coupon_prices_the_partner_plan_and_activates_it(): void
    {
        $user = $this->partner();
        $this->subscriptionCoupon();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'partner20'])->assertOk()
            ->assertJsonPath('data.original_halalas', 17900)->assertJsonPath('data.discount_halalas', 2000)
            ->assertJsonPath('data.final_halalas', 15900);

        $purchase = $this->postJson('/api/v1/app/productive-family/storefront/purchases',
            ['plan' => 'partner', 'coupon' => 'PARTNER20', 'expected_final_halalas' => 15900])->assertCreated()->json('data');
        $this->moyasarPays();
        $this->postJson("/api/v1/app/productive-family/storefront/purchases/{$purchase['id']}/verify")->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $account = $this->account($user);
        $this->assertSame('active', $account->status);
        $this->assertTrue($account->subscription_ends_at->isFuture());
        $coupon = PartnerSubscriptionCoupon::query()->where('code', 'PARTNER20')->firstOrFail();
        $this->assertSame(1, $coupon->redeemed_count);
        $this->assertSame(2000, $coupon->discount_total_halalas);
        $row = FamilyStorePurchase::query()->findOrFail($purchase['id']);
        $this->assertSame($coupon->id, $row->partner_coupon_id);
        $this->assertNull($row->coupon_id);
        $this->assertSame('رقم الشريك', $row->receipt_snapshot['account_label']);
        $this->assertSame('مؤسسة بيت عبير', $row->receipt_snapshot['family_name']);
        $this->assertNotNull($row->receipt_snapshot['ends_at']);
    }

    public function test_partner_plan_includes_the_pro_cashier_while_it_runs(): void
    {
        $user = $this->partner();
        $family = ProductiveFamily::query()->findOrFail($this->account($user)->productive_family_id);
        $cashier = app(\App\Services\App\CashierZadService::class);
        $this->assertNotSame('pro', $cashier->entitlement($family)['tier']);
        $this->subscriptionCoupon(['code' => 'ALLFREE', 'discount_type' => 'percentage', 'discount_value' => 100]);
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner', 'coupon' => 'ALLFREE'])->assertSuccessful();
        $e = $cashier->entitlement($family->fresh());
        $this->assertSame('pro', $e['tier']);
        $this->assertSame('partner', $e['source']);
        $this->assertFalse($e['can_buy_pro']);
        $this->account($user)->update(['status' => 'suspended']);
        $this->assertNotSame('pro', $cashier->entitlement($family->fresh())['tier']);
    }

    public function test_price_change_between_screen_and_payment_needs_a_new_approval(): void
    {
        $user = $this->partner();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner', 'expected_final_halalas' => 15000])
            ->assertStatus(409);
    }

    public function test_partner_plan_requires_the_signed_contract_and_a_partner_account(): void
    {
        $user = $this->partner(sign: false);
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner'])->assertStatus(409);

        $family = ProductiveFamily::query()->create(['code' => 'PF-X1', 'owner_name' => 'أسرة', 'phone' => '0559990000', 'status' => 'approved']);
        Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'م', 'slug' => 'x1', 'status' => 'active', 'is_open' => true]);
        $member = User::factory()->create();
        AppProfile::query()->create(['user_id' => $member->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        Sanctum::actingAs($member);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner'])->assertForbidden();
    }

    public function test_02_subscription_coupon_never_discounts_products(): void
    {
        [$user] = $this->sellingPartner();
        $this->subscriptionCoupon(['code' => 'SUBONLY']);
        $this->expectException(ValidationException::class);
        $this->cart($this->store($user), 'SUBONLY');
    }

    public function test_03_store_coupon_never_discounts_the_subscription(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user, ['code' => 'STOREONLY']);
        $this->approve($c['id'])->assertOk();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'STOREONLY'])->assertStatus(422)->assertJsonValidationErrors('coupon');
    }

    public function test_04_partner_coupons_never_work_on_family_or_cashier_plans_and_back(): void
    {
        $this->subscriptionCoupon(['code' => 'PARTNERX']);
        FamilySubscriptionCoupon::query()->create(['code' => 'FAMILYX', 'discount_type' => 'percentage', 'discount_value' => 50, 'per_family_limit' => 1, 'is_active' => true]);
        $family = ProductiveFamily::query()->create(['code' => 'PF-X2', 'owner_name' => 'أسرة', 'phone' => '0559990001', 'status' => 'approved']);
        Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'م', 'slug' => 'x2', 'status' => 'active', 'is_open' => true]);
        $member = User::factory()->create();
        AppProfile::query()->create(['user_id' => $member->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        Sanctum::actingAs($member);
        $this->postJson('/api/v1/app/productive-family/storefront/coupons/quote', ['plan' => 'silver', 'coupon' => 'PARTNERX'])->assertStatus(422);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'silver', 'coupon' => 'PARTNERX'])->assertStatus(422);

        $user = $this->partner('0551230009', 'p9@example.com');
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'FAMILYX'])->assertStatus(422);
    }

    public function test_05_06_07_store_coupon_waits_for_review_and_works_only_after_approval_and_start(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user, ['starts_at' => now()->addDay()->toIso8601String()]);
        $this->assertSame('pending_review', $c['status']);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $this->owner->id, 'title' => 'كوبون متجر بانتظار المراجعة']);
        try {
            $this->cart($this->store($user), 'ABEER10');
            $this->fail('unapproved coupon applied');
        } catch (ValidationException) {
        }
        $this->approve($c['id'])->assertOk()->assertJsonPath('data.display_status', 'scheduled');
        try {
            $this->cart($this->store($user), 'ABEER10');
            $this->fail('scheduled coupon applied');
        } catch (ValidationException) {
        }
        $this->travel(2)->days();
        $this->assertSame(1000, $this->cart($this->store($user), 'ABEER10')['discount_halalas']);
    }

    public function test_08_rejection_needs_a_reason_that_the_partner_sees(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user);
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/reject")->assertStatus(422);
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/reject", ['reason' => 'الكود يشبه كود منافس'])->assertOk();
        Sanctum::actingAs($user);
        $row = collect($this->getJson('/api/v1/app/partner/store-coupons')->assertOk()->json('data'))->firstWhere('id', $c['id']);
        $this->assertSame('rejected', $row['status']);
        $this->assertSame('الكود يشبه كود منافس', $row['review_reason']);
    }

    public function test_09_admin_edits_are_recorded_notified_and_bigger_burden_needs_consent(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user);
        $this->approve($c['id'], ['changes' => ['discount_value' => 8], 'reason' => 'خففنا الخصم'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.discount_value', fn ($v) => (float) $v === 8.0);
        $audit = PartnerCouponAudit::query()->where('coupon_id', $c['id'])->where('action', 'edited_approved')->firstOrFail();
        $this->assertEquals(10, $audit->before['discount_value']);
        $this->assertEquals(8, $audit->after['discount_value']);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $user->id, 'title' => 'تم تعديل كوبون متجرك']);

        $c2 = $this->storeCoupon($user, ['code' => 'MORE']);
        $this->approve($c2['id'], ['changes' => ['discount_value' => 12]])->assertOk()->assertJsonPath('data.status', 'awaiting_partner_consent');
        try {
            $this->cart($this->store($user), 'MORE');
            $this->fail('coupon worked before consent');
        } catch (ValidationException) {
        }
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/app/partner/store-coupons/{$c2['id']}/accept-changes")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame(1200, $this->cart($this->store($user), 'MORE')['discount_halalas']);
    }

    public function test_10_material_partner_edit_on_approved_coupon_goes_back_to_review(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user);
        $this->approve($c['id'])->assertOk();
        Sanctum::actingAs($user);
        $this->patchJson("/api/v1/app/partner/store-coupons/{$c['id']}", ['name' => 'اسم جديد'])->assertOk()->assertJsonPath('data.status', 'active');
        $this->patchJson("/api/v1/app/partner/store-coupons/{$c['id']}", ['discount_value' => 12])->assertOk()->assertJsonPath('data.status', 'pending_review');
        $this->expectException(ValidationException::class);
        $this->cart($this->store($user), 'ABEER10');
    }

    public function test_11_21_isolation_and_no_bypass_of_review(): void
    {
        [$a] = $this->sellingPartner();
        $c = $this->storeCoupon($a);
        [$b] = $this->sellingPartner('0551230002', 'p2@example.com');
        Sanctum::actingAs($b);
        $this->assertCount(0, $this->getJson('/api/v1/app/partner/store-coupons')->json('data'));
        $this->patchJson("/api/v1/app/partner/store-coupons/{$c['id']}", ['discount_value' => 5])->assertNotFound();
        $this->postJson("/api/v1/app/partner/store-coupons/{$c['id']}/stop")->assertNotFound();
        $this->getJson("/api/v1/app/partner/store-coupons/{$c['id']}/history")->assertNotFound();

        Sanctum::actingAs($a);
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/approve")->assertForbidden();
        $this->postJson("/api/v1/app/partner/store-coupons/{$c['id']}/approve")->assertNotFound();
        $this->patchJson("/api/v1/app/partner/store-coupons/{$c['id']}", ['status' => 'approved'])->assertStatus(409);
        $this->postJson('/api/v1/app/partner/store-coupons', ['code' => 'SNEAK', 'name' => 'x', 'discount_type' => 'percentage',
            'discount_value' => 5, 'status' => 'approved'])->assertCreated()->assertJsonPath('data.status', 'pending_review');
        $this->postJson('/api/admin/partners/subscription-coupons', ['code' => 'MINE', 'name' => 'x', 'discount_type' => 'fixed', 'discount_value' => 179])->assertForbidden();
        $this->assertSame(0, PartnerStoreCoupon::query()->where('status', 'approved')->count());

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson('/api/v1/app/partner/store-coupons')->assertForbidden();
    }

    public function test_12_discounts_above_the_partner_margin_are_refused(): void
    {
        [$user] = $this->sellingPartner();
        Sanctum::actingAs($user);
        // Margin = 20% partner − 6% ZAD Sync = 14%.
        $this->postJson('/api/v1/app/partner/store-coupons', ['code' => 'BIG', 'name' => 'x', 'discount_type' => 'percentage', 'discount_value' => 15])
            ->assertStatus(422)->assertJsonValidationErrors('discount_value');
        $this->postJson('/api/v1/app/partner/store-coupons', ['code' => 'FIX', 'name' => 'x', 'discount_type' => 'fixed', 'discount_value' => 10])
            ->assertStatus(422);
        $this->postJson('/api/v1/app/partner/store-coupons', ['code' => 'FIX', 'name' => 'x', 'discount_type' => 'fixed', 'discount_value' => 10, 'min_order_halalas' => 10000])
            ->assertCreated();
        // A ZAD Sync rate raised later makes the same coupon unapprovable.
        $this->account($user)->update(['zad_commission_rate' => 15]);
        $id = PartnerStoreCoupon::query()->where('code', 'FIX')->value('id');
        $this->approve($id)->assertStatus(422);
    }

    public function test_partner_without_families_or_commission_can_send_a_coupon_for_review(): void
    {
        $user = $this->partner();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/partner/store-coupons', ['code' => 'ZAD', 'name' => 'zad22', 'discount_type' => 'percentage',
            'discount_value' => '٢٠', 'min_order_halalas' => '4000', 'max_uses' => '٢', 'per_customer_limit' => '1'])
            ->assertCreated()->assertJsonPath('data.status', 'pending_review')->assertJsonPath('data.max_uses', 2);
        $this->postJson('/api/v1/app/partner/store-coupons', ['code' => 'ZERO', 'name' => 'x', 'discount_type' => 'percentage', 'discount_value' => 0])
            ->assertStatus(422)->assertJsonPath('errors.discount_value.0', 'قيمة الخصم لازم تكون أكبر من صفر.');
    }

    public function test_13_14_coupon_comes_out_of_the_partner_margin_only(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user, ['discount_type' => 'fixed', 'discount_value' => 10, 'min_order_halalas' => 10000]);
        $this->approve($c['id'])->assertOk();
        $q = $this->cart($this->store($user), 'ABEER10');
        $this->assertSame(10000, $q['subtotal_halalas']);
        $this->assertSame(1000, $q['discount_halalas']);
        $this->assertSame(9000, $q['total_halalas']);
        $this->assertSame(8000, $q['family_due_halalas']);
        $this->assertSame(600, $q['zad_commission_halalas']);
        $this->assertSame(400, $q['partner_net_halalas']);
    }

    public function test_15_16_suspended_or_expired_coupons_stop_at_once(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user, ['ends_at' => now()->addDays(3)->toIso8601String()]);
        $this->approve($c['id'])->assertOk();
        $this->assertSame(1000, $this->cart($this->store($user), 'ABEER10')['discount_halalas']);
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/suspend", ['reason' => 'مراجعة'])->assertOk();
        try {
            $this->cart($this->store($user), 'ABEER10');
            $this->fail('suspended coupon applied');
        } catch (ValidationException) {
        }
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/reactivate")->assertOk();
        $this->travel(4)->days();
        $this->expectException(ValidationException::class);
        $this->cart($this->store($user), 'ABEER10');
    }

    public function test_17_23_use_limits_hold_under_parallel_carts_and_repeated_payment_notices(): void
    {
        [$user, $product] = $this->sellingPartner();
        $c = $this->storeCoupon($user, ['max_uses' => 1]);
        $this->approve($c['id'])->assertOk();
        $svc = app(PartnerStoreCouponService::class);
        $store = $this->store($user);
        $items = [['product_id' => $product->id, 'quantity' => 1]];
        $first = $svc->reserve($store, 'ABEER10', $items, 'c1', 'order-1');
        $this->assertSame($first->id, $svc->reserve($store, 'ABEER10', $items, 'c1', 'order-1')->id);
        try {
            $svc->reserve($store, 'ABEER10', $items, 'c2', 'order-2');
            $this->fail('max uses exceeded');
        } catch (ValidationException) {
        }
        $svc->redeem($first);
        $svc->redeem($first);
        $this->assertSame(1, PartnerStoreCoupon::query()->findOrFail($c['id'])->used_count);
        // A failed or refunded order gives the use back.
        $svc->release($first->fresh());
        $this->assertSame(0, PartnerStoreCoupon::query()->findOrFail($c['id'])->used_count);
        $this->assertSame('reserved', $svc->reserve($store, 'ABEER10', $items, 'c2', 'order-2')->status);
    }

    public function test_20_audit_and_notifications_for_the_store_coupon_life(): void
    {
        [$user] = $this->sellingPartner();
        $c = $this->storeCoupon($user);
        $this->approve($c['id'])->assertOk();
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/suspend", ['reason' => 'x'])->assertOk();
        $this->postJson("/api/admin/partners/store-coupons/{$c['id']}/archive")->assertOk();
        $this->assertSame(['created', 'approved', 'suspend', 'archive'],
            PartnerCouponAudit::query()->where('coupon_id', $c['id'])->orderBy('id')->pluck('action')->all());
        $this->getJson('/api/admin/partners/audits?coupon_type=store')->assertOk()->assertJsonCount(4, 'data');
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $user->id, 'title' => 'تم اعتماد كوبون متجرك']);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $user->id, 'title' => 'تم إيقاف كوبون متجرك']);
        $this->getJson('/api/admin/partners/store-coupons')->assertOk()->assertJsonPath('pending_count', 0);
    }

    public function test_23_24_free_coupon_activates_without_a_zero_payment_and_counts_once(): void
    {
        Http::fake();
        $user = $this->partner();
        $this->subscriptionCoupon(['code' => 'FREE100', 'discount_type' => 'percentage', 'discount_value' => 100]);
        Sanctum::actingAs($user);
        $data = $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner', 'coupon' => 'FREE100'])
            ->assertSuccessful()->json('data');
        $this->assertSame('paid', $data['status']);
        $this->assertSame(0, $data['amount_halalas']);
        $this->postJson("/api/v1/app/productive-family/storefront/purchases/{$data['id']}/verify")->assertOk();
        Http::assertNothingSent();
        $this->assertSame(1, PartnerSubscriptionCoupon::query()->where('code', 'FREE100')->value('redeemed_count'));
        $this->assertSame('active', $this->account($user)->status);
    }

    public function test_25_later_edits_never_change_paid_subscriptions(): void
    {
        $user = $this->partner();
        $id = $this->subscriptionCoupon();
        Sanctum::actingAs($user);
        $p = $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner', 'coupon' => 'PARTNER20'])->json('data');
        $this->moyasarPays();
        $this->postJson("/api/v1/app/productive-family/storefront/purchases/{$p['id']}/verify")->assertOk();
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/subscription-coupons/{$id}", ['discount_value' => 50])->assertOk();
        $this->patchJson('/api/admin/partners/plan', ['price' => 199])->assertOk();
        $row = FamilyStorePurchase::query()->findOrFail($p['id']);
        $this->assertSame(15900, $row->amount_halalas);
        $this->assertSame(2000, $row->discount_halalas);
        $this->assertSame(1, PartnerCouponAudit::query()->where('coupon_type', 'subscription')->where('action', 'edited')->count());
    }

    public function test_subscription_coupon_targeting_rules(): void
    {
        $a = $this->partner();
        $b = $this->partner('0551230003', 'p3@example.com');
        $this->subscriptionCoupon(['code' => 'ONLYA', 'audience' => 'selected', 'partner_ids' => [$this->account($a)->id]]);
        $this->subscriptionCoupon(['code' => 'RENEW', 'applies_to' => 'renewal']);
        $this->subscriptionCoupon(['code' => 'YEARLY', 'duration_days' => [365]]);
        Sanctum::actingAs($b);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'ONLYA'])->assertStatus(422);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'RENEW'])->assertStatus(422);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'YEARLY'])->assertStatus(422);
        Sanctum::actingAs($a);
        $this->postJson('/api/v1/app/partner/subscription/quote', ['coupon' => 'ONLYA'])->assertOk();
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/admin/partners/subscription-coupons')->assertOk()->assertJsonPath('stats.active', 3);
    }

    public function test_admin_sets_the_zad_rate_and_suspends_a_partner(): void
    {
        $user = $this->partner();
        $id = $this->account($user)->id;
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$id}", ['zad_commission_rate' => 7])->assertOk()->assertJsonPath('data.zad_commission_rate', fn ($v) => (float) $v === 7.0);
        $this->patchJson("/api/admin/partners/accounts/{$id}", ['status' => 'suspended'])->assertStatus(422);
        $this->patchJson("/api/admin/partners/accounts/{$id}", ['status' => 'suspended', 'reason' => 'مخالفة'])->assertOk();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'partner'])->assertForbidden();
        $this->patchJson('/api/v1/app/partner/commission', ['partner_commission_rate' => 20])->assertOk()
            ->assertJsonPath('data.zad_commission_rate', fn ($v) => (float) $v === 7.0);
    }
}
