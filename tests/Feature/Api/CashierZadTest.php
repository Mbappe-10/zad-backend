<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\FamilyStorePurchase;
use App\Models\PlatformControl;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierZadTest extends TestCase
{
    use RefreshDatabase;

    private ProductiveFamily $family;
    private Store $store;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $cashierPlan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $cashierPlan?->update(['capabilities' => array_replace((array) $cashierPlan->capabilities, ['trial_enabled' => false])]);
        Storage::fake('r2_contracts');
        $this->family = ProductiveFamily::query()->create([
            'code' => 'PF-CASH1', 'owner_name' => 'أسرة الكاشير', 'phone' => '0551113333', 'status' => 'approved',
        ]);
        $this->store = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'سوبو',
            'slug' => 'cashier-store', 'status' => 'active', 'is_open' => true,
        ]);
        $this->member = User::factory()->create();
        AppProfile::query()->create([
            'user_id' => $this->member->id, 'productive_family_id' => $this->family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family',
        ]);
        config([
            'zad_family_subscription_payment.enabled' => true,
            'moyasar.non_live_isolated' => true,
            'moyasar.test_publishable_key' => 'pk_test_fake',
            'moyasar.test_secret_key' => 'sk_test_fake',
        ]);
        PlatformControl::query()->create(['section' => 'family_subscriptions', 'value' => ['enabled' => true]]);
        PlatformControl::query()->create(['section' => 'services', 'value' => ['paymentGatewayEnabled' => true, 'paymentMode' => 'sandbox']]);
        Sanctum::actingAs($this->member);
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();

        return $owner;
    }

    private function gold(): void
    {
        FamilyStoreGrant::query()->create([
            'productive_family_id' => $this->family->id, 'plan_code' => 'gold', 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(10),
        ]);
    }

    private function sale(array $extra = []): \Illuminate\Testing\TestResponse
    {
        $product = Product::query()->forceCreate([
            'store_id' => $this->store->id, 'name_ar' => 'حبحبوه', 'price' => 25, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small',
        ]);

        return $this->postJson('/api/v1/app/family/cashier/sales', array_replace([
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'network', 'channel' => 'shop',
        ], $extra));
    }

    private function sellingOn(): void
    {
        \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->update(['is_visible' => true]);
    }

    public function test_pro_is_priced_at_19_by_default_and_free_family_has_no_cashier_yet(): void
    {
        $this->getJson('/api/v1/app/family/cashier')->assertOk()
            ->assertJsonPath('data.tier', 'none')->assertJsonPath('data.price', '19.00')
            ->assertJsonPath('data.can_buy_pro', false)->assertJsonPath('data.features.quick_sale', false);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'cashier_pro'])->assertForbidden();
        $this->sellingOn();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.can_buy_pro', true);
        $this->sale()->assertForbidden();
        // Store plans page never lists Cashier Pro.
        $plans = collect($this->getJson('/api/v1/app/productive-family/storefront/plans')->json('plans'))->pluck('code');
        $this->assertNotContains('cashier_pro', $plans);
    }

    public function test_gold_gets_basic_cashier_quick_sale_issues_a_receipt_and_shows_on_the_customer_screen(): void
    {
        $this->gold();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'basic')
            ->assertJsonPath('data.features.quick_sale', true)->assertJsonPath('data.features.batches', false);

        $receipt = $this->sale(['customer_phone' => '0551234812'])->assertCreated()
            ->assertJsonPath('data.sale_type', 'quick')->assertJsonPath('data.total', 50)
            ->assertJsonPath('data.payment_method_label', 'شبكة (مدى)')->json('data');
        $this->assertStringStartsWith('ZS-M-', $receipt['number']);
        $this->getJson('/api/v1/app/family/cashier/display')->assertOk()
            ->assertJsonPath('data.number', $receipt['number'])->assertJsonPath('data.url', $receipt['url']);
        $this->getJson('/api/v1/app/family/cashier/day')->assertOk()
            ->assertJsonPath('data.direct_total', 50)->assertJsonPath('data.methods.0.method', 'network');
        $this->get(parse_url($receipt['url'], PHP_URL_PATH))->assertOk()->assertSee('سوبو');

        $this->travel(4)->minutes();
        $this->getJson('/api/v1/app/family/cashier/display')->assertJsonPath('data', null);

        // The owner moves the basic cashier to silver only: gold loses it.
        Sanctum::actingAs($this->owner());
        $this->patchJson('/api/admin/cashier-zad/settings', ['basic_for' => ['silver']])->assertOk()
            ->assertJsonPath('data.basic_for', ['silver']);
        Sanctum::actingAs($this->member);
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'none');
    }

    public function test_free_family_buys_pro_with_a_full_coupon_and_owner_edits_price_and_features(): void
    {
        Http::fake();
        $this->sellingOn();
        \App\Models\FamilySubscriptionCoupon::query()->create([
            'code' => 'CASHFREE', 'discount_type' => 'percentage', 'discount_value' => 100,
            'per_family_limit' => 1, 'is_active' => true, 'plan_codes' => ['cashier_pro'],
        ]);
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'cashier_pro', 'coupon' => 'CASHFREE'])
            ->assertSuccessful()->assertJsonPath('data.status', 'paid');
        Http::assertNothingSent();
        $grant = FamilyCashierGrant::query()->firstOrFail();
        $this->assertSame('purchase', $grant->source);
        $this->assertEqualsWithDelta(30, $grant->starts_at->diffInSeconds($grant->ends_at) / 86400, 0.01);
        $this->assertNull(FamilyStorePurchase::query()->firstOrFail()->grant_id);
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'pro')->assertJsonPath('data.features.batches', true);
        // The store plan stays free.
        $this->getJson('/api/v1/app/productive-family/storefront/status')->assertJsonPath('data.plan', 'free');
        // Pro may sell an item that is not in the store.
        $this->sale(['items' => [['name' => 'كيس ثلج', 'unit_price' => 3, 'quantity' => 1]]])->assertCreated()->assertJsonPath('data.total', 3);

        Sanctum::actingAs($this->owner());
        $this->patchJson('/api/admin/cashier-zad/settings', [
            'price' => 20, 'features' => ['batches' => ['pro' => false]],
            'launch_offer' => ['enabled' => true, 'plan' => 'gold', 'days' => 90],
        ])->assertOk()->assertJsonPath('data.price', '20.00')->assertJsonPath('data.features.batches.pro', false)
            ->assertJsonPath('data.launch_offer.enabled', true);
        $this->getJson('/api/admin/cashier-zad/subscribers')->assertOk()->assertJsonPath('summary.pro', 1);

        Sanctum::actingAs($this->member);
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.price', '20.00')->assertJsonPath('data.features.batches', false);
    }

    public function test_launch_offer_once_for_gold_and_owner_grant_and_revoke(): void
    {
        Sanctum::actingAs($this->owner());
        $this->patchJson('/api/admin/cashier-zad/settings', ['launch_offer' => ['enabled' => true, 'plan' => 'gold', 'days' => 90]])->assertOk();
        Sanctum::actingAs($this->member);
        $this->postJson('/api/v1/app/family/cashier/launch-offer')->assertStatus(422);

        $this->gold();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.launch_offer.days', 90);
        $this->postJson('/api/v1/app/family/cashier/launch-offer')->assertOk();
        $this->postJson('/api/v1/app/family/cashier/launch-offer')->assertStatus(422);
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'pro')->assertJsonPath('data.launch_offer', null);

        Sanctum::actingAs($this->owner());
        $this->postJson('/api/admin/cashier-zad/grants', [
            'productive_family_id' => $this->family->id, 'duration' => 5, 'duration_unit' => 'days', 'reason' => 'تعويض',
        ])->assertCreated();
        $extra = FamilyCashierGrant::query()->where('source', 'owner_grant')->firstOrFail();
        $first = FamilyCashierGrant::query()->where('source', 'launch_offer')->firstOrFail();
        $this->assertTrue($extra->starts_at->equalTo($first->ends_at));
        $this->postJson("/api/admin/cashier-zad/grants/{$first->id}/revoke", ['reason' => 'خطأ'])->assertOk();
        $this->postJson('/api/admin/cashier-zad/grants', [
            'productive_family_id' => $this->family->id, 'duration' => 5, 'duration_unit' => 'days',
        ])->assertStatus(422);

        Sanctum::actingAs($this->member);
        $this->getJson('/api/admin/cashier-zad/settings')->assertForbidden();
    }

    public function test_every_family_gets_the_free_pro_trial_once(): void
    {
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $plan->update(['capabilities' => array_replace((array) $plan->capabilities, ['trial_enabled' => true, 'trial_days' => 3, 'compare_at_price' => 169])]);
        $this->getJson('/api/v1/app/family/cashier')->assertOk()
            ->assertJsonPath('data.tier', 'pro')->assertJsonPath('data.trial', true)
            ->assertJsonPath('data.trial_started.days', 3)->assertJsonPath('data.compare_at_price', '169');
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.trial_started', null);
        $this->assertSame(1, FamilyCashierGrant::query()->where('source', 'trial')->count());
        $this->travel(4)->days();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'none')->assertJsonPath('data.trial_started', null);
        $this->assertSame(1, FamilyCashierGrant::query()->where('source', 'trial')->count());
    }

    public function test_vat_is_optional_and_only_for_a_store_with_a_vat_number(): void
    {
        $this->gold();
        // No VAT number: the switch is off and a VAT sale is refused.
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tax.enabled', false);
        $this->sale(['vat' => true])->assertStatus(422);

        // Invalid numbers and a number without the trade name are refused.
        $this->putJson('/api/v1/app/family/cashier/tax', ['trade_name' => 'مؤسسة سوبو', 'vat_number' => '123'])->assertStatus(422);
        $this->putJson('/api/v1/app/family/cashier/tax', ['vat_number' => '300987654300003'])->assertStatus(422);

        // Saved from the store details page, it shows in the cashier dashboard (one record).
        $this->patchJson('/api/v1/app/productive-family/storefront', ['tax' => ['trade_name' => 'مؤسسة سوبو', 'vat_number' => '300987654300003']])
            ->assertOk()->assertJsonPath('tax.enabled', true);
        $this->getJson('/api/v1/app/family/cashier/tax')->assertJsonPath('data.vat_number', '300987654300003')
            ->assertJsonPath('data.trade_name', 'مؤسسة سوبو');

        // Without the switch the sale stays a normal receipt.
        $this->sale()->assertCreated()->assertJsonPath('data.total', 50)->assertJsonPath('data.tax', null);

        // With the switch: +15% and a tax invoice for the business customer.
        $receipt = $this->sale(['vat' => true, 'discount' => 10, 'customer_name' => 'بقالة النخيل', 'customer_vat_number' => '310123456700003'])
            ->assertCreated()->assertJsonPath('data.total', 46)->assertJsonPath('data.tax.vat', 6)
            ->assertJsonPath('data.tax.net', 40)->assertJsonPath('data.tax.title', 'فاتورة ضريبية')
            ->assertJsonPath('data.customer_name', 'بقالة النخيل')->assertJsonPath('data.tax.seller_vat_number', '300987654300003')
            ->json('data');
        $tlv = base64_decode($receipt['tax']['qr']);
        $this->assertStringContainsString('300987654300003', $tlv);
        $this->assertStringContainsString('46.00', $tlv);
        $this->assertStringContainsString('6.00', $tlv);
        $this->assertSame(1, ord($tlv[0]));
        $this->get(parse_url($receipt['url'], PHP_URL_PATH))->assertOk()->assertSee('فاتورة ضريبية')->assertSee('310123456700003');
        $this->sale(['customer_vat_number' => '12'])->assertStatus(422);

        // Removing the number from the cashier dashboard switches VAT off everywhere.
        $this->putJson('/api/v1/app/family/cashier/tax', ['trade_name' => null, 'vat_number' => null])->assertOk()
            ->assertJsonPath('data.enabled', false);
        $this->getJson('/api/v1/app/productive-family/storefront')->assertJsonPath('tax.enabled', false);
        $this->sale(['vat' => true])->assertStatus(422);
    }

    /** Moyasar says the given purchase was paid exactly as asked. */
    private function paid(FamilyStorePurchase $p): void
    {
        $this->moyasarSaysPaid();
        $this->postJson('/api/v1/app/productive-family/storefront/purchases/'.$p->id.'/verify')
            ->assertOk()->assertJsonPath('data.status', 'paid');
    }

    private function moyasarSaysPaid(): void
    {
        Http::fake(['api.moyasar.com/v1/payments/*' => function ($request) {
            $p = FamilyStorePurchase::query()->where('given_id', basename($request->url()))->firstOrFail();

            return Http::response(['id' => $p->given_id, 'status' => 'paid', 'amount' => $p->amount_halalas, 'currency' => 'SAR',
                'metadata' => ['family_store_purchase_id' => (string) $p->id,
                    'productive_family_id' => (string) $p->productive_family_id, 'environment' => 'sandbox']]);
        }]);
    }

    private function buy(array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'cashier_pro'] + $data);
    }

    public function test_a_day_costs_its_own_price_and_opens_the_cashier_for_exactly_24_hours(): void
    {
        $this->sellingOn();
        $this->freezeSecond();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.periods.*.key', ['month', 'week', 'day'])
            ->assertJsonPath('data.periods.1.price', '19.00')->assertJsonPath('data.periods.2.price', '4.80');
        $this->buy(['period' => 'day', 'expected_final_halalas' => 480])->assertCreated()
            ->assertJsonPath('data.amount_halalas', 480)->assertJsonPath('data.duration_days', 1)
            ->assertJsonPath('data.payment_config.amount_halalas', 480);
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'none');
        $this->paid(FamilyStorePurchase::query()->firstOrFail());

        $grant = FamilyCashierGrant::query()->sole();
        $this->assertSame(86400, (int) $grant->starts_at->diffInSeconds($grant->ends_at));
        $this->assertSame(1, FamilyStorePurchase::query()->sole()->receipt_snapshot['duration_days']);
        $this->travel(86399)->seconds();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'pro');
        $this->travel(2)->seconds();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'none');
        // The shop's products and sales stay; another day opens it again.
        $this->buy(['period' => 'day'])->assertCreated();
    }

    public function test_a_week_lasts_seven_days_and_is_added_after_time_already_paid(): void
    {
        $this->sellingOn();
        $this->freezeSecond();
        $this->buy(['period' => 'day'])->assertCreated();
        $this->paid(FamilyStorePurchase::query()->latest('id')->firstOrFail());
        $this->buy(['period' => 'week'])->assertCreated()->assertJsonPath('data.amount_halalas', 1900);
        $week = FamilyStorePurchase::query()->latest('id')->firstOrFail();
        $this->paid($week);
        [$day, $grant] = FamilyCashierGrant::query()->orderBy('id')->get()->all();
        $this->assertTrue($grant->starts_at->equalTo($day->ends_at));
        $this->assertSame(7 * 86400, (int) $grant->starts_at->diffInSeconds($grant->ends_at));
        // The same payment checked again never adds time twice.
        $this->postJson('/api/v1/app/productive-family/storefront/purchases/'.$week->id.'/verify')->assertOk();
        $this->assertSame(2, FamilyCashierGrant::query()->count());
    }

    public function test_the_year_is_off_until_the_owner_opens_it_then_lasts_365_days_at_her_price(): void
    {
        $this->sellingOn();
        $this->freezeSecond();
        $this->buy(['period' => 'year'])->assertForbidden();

        Sanctum::actingAs($this->owner());
        $this->getJson('/api/admin/cashier-zad/settings')->assertJsonPath('data.periods.year.price', '720.00')
            ->assertJsonPath('data.periods.year.enabled', false)->assertJsonPath('data.periods.year.duration_days', 365);
        $this->patchJson('/api/admin/cashier-zad/settings', ['periods' => ['year' => ['enabled' => true, 'price' => 700]]])
            ->assertOk()->assertJsonPath('data.periods.year.price', '700.00')->assertJsonPath('data.periods.week.enabled', true);

        Sanctum::actingAs($this->member);
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.periods.*.key', ['year', 'month', 'week', 'day']);
        $this->getJson('/api/v1/app/cashier-account/offer')->assertOk()->assertJsonPath('data.periods.0.price', '700.00');
        $this->buy(['period' => 'year', 'expected_final_halalas' => 72000])->assertStatus(409);
        $this->buy(['period' => 'year', 'expected_final_halalas' => 70000])->assertCreated()
            ->assertJsonPath('data.amount_halalas', 70000)->assertJsonPath('data.duration_days', 365);
        $this->paid(FamilyStorePurchase::query()->latest('id')->firstOrFail());
        $grant = FamilyCashierGrant::query()->sole();
        $this->assertSame(365 * 86400, (int) $grant->starts_at->diffInSeconds($grant->ends_at));
        $this->assertSame('سنة (365 يوم)', \App\Services\App\CashierZadService::periodLabel(365));
        // The month is still what an app that names no period buys.
        $this->travel(2)->minutes(); // past the limit on payment attempts a minute
        $this->buy()->assertCreated()->assertJsonPath('data.duration_days', 30);
    }

    public function test_a_paid_year_runs_to_its_last_day_whatever_the_owner_changes_later(): void
    {
        $this->sellingOn();
        $this->freezeSecond();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->firstOrFail();
        $plan->update(['capabilities' => array_replace((array) $plan->capabilities, ['periods' => ['year' => ['enabled' => true, 'price' => '720.00']]])]);
        $this->buy(['period' => 'year', 'expected_final_halalas' => 72000])->assertCreated();
        $this->paid(FamilyStorePurchase::query()->sole());

        // The owner stops selling and changes the price: what was paid for stays.
        $plan->refresh()->update(['price' => 200, 'is_visible' => false,
            'capabilities' => array_replace((array) $plan->capabilities, ['periods' => ['year' => ['enabled' => false, 'price' => '900.00']]])]);
        $this->travel(365 * 86400 - 1)->seconds();
        $this->artisan('family-subscriptions:reconcile')->assertSuccessful();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'pro');
        $this->getJson('/api/v1/app/productive-family/storefront/purchases')->assertOk()->assertJsonPath('data.0.state', 'active');
        $this->travel(2)->seconds();
        $this->getJson('/api/v1/app/family/cashier')->assertJsonPath('data.tier', 'none');
        // The invoice stays after the year ends.
        $this->getJson('/api/v1/app/productive-family/storefront/purchases')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.state', 'ended')->assertJsonPath('data.0.duration_days', 365)
            ->assertJsonPath('data.0.amount_halalas', 72000);
    }

    public function test_the_invoice_is_emailed_once_even_when_the_buyer_closed_the_app(): void
    {
        $this->sellingOn();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->firstOrFail();
        $plan->update(['capabilities' => array_replace((array) $plan->capabilities, ['periods' => ['year' => ['enabled' => true, 'price' => '720.00']]])]);
        \Illuminate\Support\Facades\Mail::fake();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'zad@example.org']);
        $this->buy(['period' => 'year'])->assertCreated();
        $this->artisan('family-subscriptions:email-receipts')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();

        // Nobody opened the app again: the scheduler confirms the payment and sends the invoice.
        $this->moyasarSaysPaid();
        $this->artisan('family-subscriptions:reconcile')->assertSuccessful();
        $this->artisan('family-subscriptions:email-receipts')->assertSuccessful();
        $this->travel(20)->minutes();
        $this->artisan('family-subscriptions:email-receipts')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertSentCount(1);
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\SubscriptionReceiptMail::class, fn ($m) => $m->hasTo($this->member->email)
            && str_contains($m->planTitle(), 'الباقة السنوية') && str_contains($m->render(), 'الباقة السنوية') && count($m->attachments()) === 1);
        $purchase = FamilyStorePurchase::query()->sole();
        $this->assertNotNull($purchase->receipt_emailed_at);
        $this->assertSame('تم سداد اشتراك الكاشير عبر ميسر.', $purchase->receipt_snapshot['intro']);

        // Another account never sees it.
        $other = ProductiveFamily::query()->create(['code' => 'PF-CASH2', 'owner_name' => 'أسرة ثانية', 'phone' => '0551114444', 'status' => 'approved']);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $other->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/app/productive-family/storefront/purchases')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_owner_edits_day_and_week_prices_and_a_changed_or_closed_period_is_never_charged(): void
    {
        $this->sellingOn();
        Sanctum::actingAs($this->owner());
        $this->getJson('/api/admin/cashier-zad/settings')->assertJsonPath('data.periods.week.price', '19.00')
            ->assertJsonPath('data.periods.day.enabled', true);
        $this->patchJson('/api/admin/cashier-zad/settings', ['price' => 59, 'periods' => ['week' => ['price' => 19.5], 'day' => ['enabled' => false]]])
            ->assertOk()->assertJsonPath('data.price', '59.00')->assertJsonPath('data.periods.week.price', '19.50')
            ->assertJsonPath('data.periods.week.enabled', true)->assertJsonPath('data.periods.day.price', '4.80')
            ->assertJsonPath('data.periods.day.enabled', false);
        $this->patchJson('/api/admin/cashier-zad/settings', ['periods' => ['day' => ['price' => 0.5]]])->assertUnprocessable();
        $this->patchJson('/api/admin/cashier-zad/settings', ['periods' => ['decade' => ['price' => 5]]])->assertUnprocessable();

        Sanctum::actingAs($this->member);
        $this->getJson('/api/v1/app/cashier-account/offer')->assertOk()->assertJsonPath('data.periods.*.key', ['month', 'week']);
        $this->buy(['period' => 'day'])->assertForbidden();
        $this->buy(['period' => 'week', 'expected_final_halalas' => 1900])->assertStatus(409);
        $this->assertSame(0, FamilyStorePurchase::query()->count());
        $this->buy(['period' => 'week', 'expected_final_halalas' => 1950])->assertCreated();
        // An app that does not know the periods still buys the month at the month's price.
        $this->buy()->assertCreated()->assertJsonPath('data.amount_halalas', 5900)->assertJsonPath('data.duration_days', 30);
        // Same price, other length: never the same attempt.
        $this->travel(2)->minutes(); // past the limit on payment attempts a minute
        \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->update(['price' => 19.5]);
        $this->buy()->assertCreated()->assertJsonPath('data.duration_days', 30);
        $this->buy(['period' => 'week'])->assertCreated()->assertJsonPath('data.duration_days', 7);
        // Store plans and the partner plan are not sold by the day.
        $this->postJson('/api/v1/app/productive-family/storefront/purchases', ['plan' => 'gold', 'period' => 'day'])->assertStatus(422);
    }

    public function test_a_fixed_coupon_is_for_the_month_and_a_percentage_works_on_a_day(): void
    {
        Http::fake();
        $this->sellingOn();
        foreach ([['TEN', 'fixed', 10], ['HALF', 'percentage', 50]] as [$code, $type, $value]) {
            \App\Models\FamilySubscriptionCoupon::query()->create(['code' => $code, 'discount_type' => $type, 'discount_value' => $value,
                'per_family_limit' => 0, 'is_active' => true, 'plan_codes' => ['cashier_pro']]);
        }
        $this->buy(['period' => 'day', 'coupon' => 'TEN'])->assertStatus(422);
        $this->assertSame(0, FamilyStorePurchase::query()->count());
        $this->buy(['period' => 'day', 'coupon' => 'HALF'])->assertCreated()->assertJsonPath('data.amount_halalas', 240);
        $this->buy(['coupon' => 'TEN'])->assertCreated()->assertJsonPath('data.amount_halalas', 900);
    }
}
