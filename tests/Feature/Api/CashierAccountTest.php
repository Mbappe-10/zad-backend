<?php

namespace Tests\Feature\Api;

use App\Models\FamilyCashierGrant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class CashierAccountTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private function register(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/app/cashier-account/register', array_replace([
            'store_name' => 'محل المانيكا', 'owner_name' => 'سالم', 'phone' => '0551234567',
            'email' => 'salem@example.com', 'pin' => '4821', 'pin_confirmation' => '4821',
        ], $over));
    }

    public function test_cashier_only_account_registers_hidden_from_market_with_trial(): void
    {
        $this->register()->assertCreated()
            ->assertJsonPath('cashier_only', true)
            ->assertJsonPath('user.active_mode', 'productive_family')
            ->assertJsonStructure(['token', 'user' => ['id', 'productive_family_id']]);

        $store = Store::query()->where('name_ar', 'محل المانيكا')->firstOrFail();
        $this->assertSame('cashier_only', $store->status);
        $this->assertTrue(FamilyCashierGrant::query()->where('productive_family_id', $store->productive_family_id)->where('source', 'trial')->exists());
        $this->getJson("/api/v1/app/stores/{$store->id}/products")->assertForbidden();

        $this->register(['email' => 'other@example.com'])->assertUnprocessable()->assertJsonValidationErrors(['phone']);

        $this->register(['phone' => '0557777777', 'email' => 'sub@example.com', 'store_name' => 'محل الاشتراك', 'start' => 'subscribe'])->assertCreated();
        $sub = Store::query()->where('name_ar', 'محل الاشتراك')->firstOrFail();
        $this->assertFalse(FamilyCashierGrant::query()->where('productive_family_id', $sub->productive_family_id)->exists());
        $this->register(['phone' => '0559999999'])->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->register(['phone' => '0558888888', 'email' => 'x@example.com', 'pin_confirmation' => '1111'])
            ->assertUnprocessable()->assertJsonValidationErrors(['pin']);
    }

    public function test_public_offer_lists_price_trial_and_features(): void
    {
        $this->getJson('/api/v1/app/cashier-account/offer')->assertOk()
            ->assertJsonPath('data.trial_days', 3)
            ->assertJsonStructure(['data' => ['price', 'duration_days', 'features']]);
    }

    public function test_login_with_phone_and_pin_and_lock_after_five_wrong_tries(): void
    {
        $this->register()->assertCreated();

        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '+966551234567', 'pin' => '4821'])
            ->assertOk()->assertJsonPath('cashier_only', true)->assertJsonStructure(['token']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0551234567', 'pin' => '0000'])
                ->assertUnprocessable()->assertJsonValidationErrors(['pin']);
        }
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0551234567', 'pin' => '4821'])->assertStatus(429);
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0500000000', 'pin' => '4821'])->assertUnprocessable();
    }

    public function test_platform_owner_lists_accounts_and_resets_a_pin_shown_once(): void
    {
        $this->register()->assertCreated();
        $store = Store::query()->where('name_ar', 'محل المانيكا')->firstOrFail();

        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();
        Sanctum::actingAs($owner);

        $this->getJson('/api/admin/cashier-zad/accounts?type=cashier_only&q=0551')->assertOk()
            ->assertJsonPath('summary.cashier_only', 1)
            ->assertJsonPath('data.0.phone', '0551234567')
            ->assertJsonPath('data.0.staff.0.role', 'owner')
            ->assertJsonPath('data.0.staff.0.has_pin', true)
            ->assertJsonMissingPath('data.0.staff.0.pin_hash');

        $pin = $this->postJson("/api/admin/cashier-zad/accounts/{$store->id}/reset-pin")->assertOk()->json('data.pin');
        $this->assertMatchesRegularExpression('/^\d{4}$/', $pin);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0551234567', 'pin' => $pin])->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/cashier-zad/accounts')->assertForbidden();
    }

    private function googleCashier(string $email): \Illuminate\Testing\TestResponse
    {
        $this->fakeGoogle();
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/app/auth/google', ['id_token' => 'google:'.$email, 'join_type' => 'cashier']);
    }

    public function test_standalone_cashier_signs_up_with_google_then_completes_the_shop_with_optional_tax(): void
    {
        $this->googleCashier('cafe@example.com')->assertOk()
            ->assertJsonPath('next_step', 'complete_cashier_profile')->assertJsonPath('is_new_user', true);
        $user = User::query()->where('email', 'cafe@example.com')->firstOrFail();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/cashier-account/complete', [
            'store_name' => 'كوفي الورد', 'owner_name' => 'سالم', 'phone' => '0551112222', 'vat_number' => '123',
        ])->assertUnprocessable()->assertJsonValidationErrors(['vat_number']);
        $this->postJson('/api/v1/app/cashier-account/complete', [
            'store_name' => 'كوفي الورد', 'owner_name' => 'سالم', 'phone' => '0551112222',
            'vat_number' => '311111111100003', 'tax_trade_name' => 'مؤسسة الورد للتجارة',
        ])->assertCreated()->assertJsonPath('cashier_only', true)->assertJsonPath('user.active_mode', 'productive_family');

        $store = Store::query()->where('name_ar', 'كوفي الورد')->firstOrFail();
        $this->assertSame('cashier_only', $store->status);
        $this->assertSame('311111111100003', $store->vat_number);
        $this->assertSame('مؤسسة الورد للتجارة', $store->tax_trade_name);
        $this->assertSame('cafe@example.com', $store->productiveFamily->email);
        $this->assertTrue(FamilyCashierGrant::query()->where('productive_family_id', $store->productive_family_id)->where('source', 'trial')->exists());
        $this->getJson("/api/v1/app/stores/{$store->id}/products")->assertForbidden();
        // Twice is refused; the next Google sign-in opens the cashier straight away.
        $this->postJson('/api/v1/app/cashier-account/complete', ['store_name' => 'ثاني', 'owner_name' => 'سالم', 'phone' => '0551113333'])
            ->assertStatus(409);
        $this->googleCashier('cafe@example.com')->assertOk()->assertJsonPath('next_step', 'cashier_dashboard')
            ->assertJsonPath('cashier_only', true);
    }

    public function test_phone_registered_owner_moves_to_google_and_tax_fields_work_on_phone_sign_up(): void
    {
        $this->register(['vat_number' => '300000000000003', 'tax_trade_name' => 'محل المانيكا التجاري'])->assertCreated();
        $store = Store::query()->where('name_ar', 'محل المانيكا')->firstOrFail();
        $this->assertSame('300000000000003', $store->vat_number);
        $this->googleCashier('salem@example.com')->assertOk()->assertJsonPath('next_step', 'cashier_dashboard');
        $this->assertSame('google', User::query()->where('email', 'salem@example.com')->value('auth_provider'));
        // The PIN still works on the shop device.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0551234567', 'pin' => '4821'])->assertOk();
    }

    public function test_partner_email_cannot_open_a_standalone_cashier(): void
    {
        $this->registerPartnerViaGoogle('partner@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'store_name' => 'بيت عبير', 'owner_name' => 'عبير',
            'phone' => '0551239999', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->googleCashier('partner@example.com')->assertStatus(409);
    }

    public function test_standalone_cashier_turns_self_order_on_and_its_menu_has_no_market_qr(): void
    {
        $this->register()->assertCreated();
        $user = User::query()->where('email', 'salem@example.com')->firstOrFail();
        $store = Store::query()->where('name_ar', 'محل المانيكا')->firstOrFail();
        \App\Models\Product::query()->forceCreate([
            'store_id' => $store->id, 'name_ar' => 'قهوة باردة', 'price' => 11, 'status' => 'pending',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small',
        ]);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        // No market store, but the counter sells: self-order switches on (it used to snap back off).
        $this->putJson('/api/v1/app/family/cashier/self-orders/settings', ['enabled' => true])->assertOk()
            ->assertJsonPath('data.enabled', true);
        $url = $this->getJson('/api/v1/app/family/cashier/self-orders')->assertOk()->json('data.url');
        $this->assertNotEmpty($url);

        // The menu screens show only the self-order QR, never «اطلب من جوالك» (there is no market store).
        $feed = $this->getJson('/api/v1/app/family/cashier/menu')->assertOk()->json('data.preview');
        $this->assertNull($feed['zad']);
        $this->assertFalse($feed['show_online_qr']);
        $this->assertSame($url, $feed['self_order']['url']);
    }

    public function test_standalone_products_are_approved_at_once_and_stay_out_of_the_platform_products_page(): void
    {
        // The platform asks families to wait for approval; a standalone cashier is not a family.
        \App\Models\PlatformControl::query()->updateOrCreate(['section' => 'products_categories'],
            ['value' => ['productsEnabled' => true, 'productApprovalRequired' => true]]);
        \App\Models\PlatformControl::forgetCachedValues();
        $this->register()->assertCreated();
        $user = User::query()->where('email', 'salem@example.com')->firstOrFail();
        $store = Store::query()->where('name_ar', 'محل المانيكا')->firstOrFail();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        $category = \App\Models\Category::query()->create(['name_ar' => 'مشروبات', 'name_en' => 'Drinks', 'slug' => 'drinks-standalone', 'is_active' => true]);
        $id = $this->postJson('/api/v1/app/family/products', ['name_ar' => 'قهوة باردة', 'price' => 11, 'category_id' => $category->id,
            'preparation_minutes' => 5, 'package_size' => 'small', 'is_available' => true])->assertCreated()->json('data.id');
        $this->assertSame('active', \App\Models\Product::query()->find($id)->status);
        $this->putJson('/api/v1/app/family/products/'.$id, ['name_ar' => 'قهوة باردة مختصة', 'price' => 12, 'category_id' => $category->id,
            'preparation_minutes' => 5, 'package_size' => 'small', 'is_available' => true])->assertOk();
        $this->assertSame('active', \App\Models\Product::query()->find($id)->status);
        // Its menu shows it right away.
        $this->assertSame(['قهوة باردة مختصة'], collect($this->getJson('/api/v1/app/family/cashier/menu')->json('data.products'))->pluck('name')->all());

        // The platform's products page does not list it.
        $page = app(\App\Http\Controllers\Api\CoreResourceController::class)->index(\Illuminate\Http\Request::create('/'), 'products')->getData(true);
        $this->assertNotContains($id, collect($page['data'])->pluck('id')->all());
        $this->assertSame($store->id, \App\Models\Product::query()->find($id)->store_id);
    }

    public function test_standalone_menu_has_calories_english_brand_and_hot_cold_drinks(): void
    {
        $this->register()->assertCreated();
        $user = User::query()->where('email', 'salem@example.com')->firstOrFail();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        // Hot and cold drinks: only for the standalone cashier, not in the market's categories.
        $this->assertNotContains('cashier-hot-drinks', collect($this->getJson('/api/v1/app/categories')->json('data'))->pluck('slug')->all());
        $cats = collect($this->getJson('/api/v1/app/categories?for=cashier')->json('data'))->keyBy('slug');
        $this->assertSame('مشروبات ساخنة', $cats['cashier-hot-drinks']['name_ar']);
        $this->assertSame('مشروبات باردة', $cats['cashier-cold-drinks']['name_ar']);

        // No preparation time or order size: calories instead.
        $id = $this->postJson('/api/v1/app/family/products', ['name_ar' => 'فلات وايت', 'price' => 15, 'calories' => 110,
            'category_id' => $cats['cashier-hot-drinks']['id'], 'is_available' => true])->assertCreated()
            ->assertJsonPath('data.calories', 110)->json('data.id');
        $this->putJson('/api/v1/app/family/products/'.$id, ['name_ar' => 'فلات وايت', 'price' => 15, 'calories' => 120,
            'category_id' => $cats['cashier-hot-drinks']['id'], 'is_available' => true])->assertOk()->assertJsonPath('data.calories', 120);
        $this->postJson('/api/v1/app/family/products', ['name_ar' => 'x', 'price' => 1, 'calories' => -5, 'is_available' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['calories']);

        // The brand in English, for the menu screens.
        $this->patchJson('/api/v1/app/cashier-account/manage', ['store_name_en' => 'كوفي'])->assertUnprocessable();
        $this->patchJson('/api/v1/app/cashier-account/manage', ['store_name_en' => 'Joint Cafe'])->assertOk()->assertJsonPath('data.store.name_en', 'Joint Cafe');

        $store = Store::query()->where('name_ar', 'محل المانيكا')->firstOrFail();
        $feed = app(\App\Services\App\CashierScreenService::class)->feed($store);
        $this->assertSame('Joint Cafe', $feed['store']['name_en']);
        $this->assertSame('مشروبات ساخنة', $feed['categories'][0]['name']);
        $this->assertSame('Hot Beverages', $feed['categories'][0]['name_en']);
        $this->assertSame(120, $feed['categories'][0]['products'][0]['calories']);
        $this->assertSame('curtain', $feed['menu']['backdrop']);

        // The signature looks and their brand colours are saved like any look.
        $this->putJson('/api/v1/app/family/cashier/menu', ['layout' => 'sig_book', 'brand_primary' => '#1d3b2c', 'backdrop' => 'zinc'])->assertOk();
        $menu = app(\App\Services\App\CashierScreenService::class)->menu($store);
        $this->assertSame(['sig_book', '#1d3b2c', 'zinc'], [$menu['layout'], $menu['brand_primary'], $menu['backdrop']]);
        $this->putJson('/api/v1/app/family/cashier/menu', ['backdrop' => 'disco'])->assertUnprocessable();
    }

    public function test_standalone_owner_manages_the_account_one_address_and_pin(): void
    {
        $this->register()->assertCreated();
        $user = User::query()->where('email', 'salem@example.com')->firstOrFail();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        $data = $this->getJson('/api/v1/app/cashier-account/manage')->assertOk()->json('data');
        $this->assertSame('محل المانيكا', $data['store']['name']);
        $this->assertSame('0551234567', $data['owner']['phone']);
        $this->assertTrue($data['owner']['has_pin']);
        $this->assertSame([], $data['invoices']);
        $this->assertTrue($data['subscription']['trial']);

        $this->patchJson('/api/v1/app/cashier-account/manage', ['vat_number' => '12'])->assertUnprocessable()->assertJsonValidationErrors(['vat_number']);
        $this->patchJson('/api/v1/app/cashier-account/manage', [
            'store_name' => 'كوفي ستارت', 'owner_name' => 'سالم الحربي', 'phone' => '0559998888', 'address' => 'مكة — الزاهر',
            'vat_number' => '305844775563953', 'tax_trade_name' => 'مؤسسة سالم', 'pin' => '1357', 'pin_confirmation' => '1357',
        ])->assertOk()->assertJsonPath('data.store.name', 'كوفي ستارت')->assertJsonPath('data.store.address', 'مكة — الزاهر');
        $store = Store::query()->where('name_ar', 'كوفي ستارت')->firstOrFail();
        $this->assertSame('305844775563953', $store->vat_number);
        // The same address the receipt prints.
        $this->getJson('/api/v1/app/family/cashier/receipt-style')->assertOk()->assertJsonPath('data.address', 'مكة — الزاهر');
        $this->assertTrue($this->getJson('/api/v1/app/family/cashier')->assertOk()->json('data.cashier_only'));
        // New phone + new PIN sign in on a shop device; the old PIN no longer does.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0559998888', 'pin' => '4821'])->assertStatus(422);
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0559998888', 'pin' => '1357'])->assertOk();
    }

    public function test_account_management_is_only_for_a_standalone_cashier_and_payment_returns_to_its_site(): void
    {
        $plain = User::factory()->create();
        Sanctum::actingAs($plain);
        $this->getJson('/api/v1/app/cashier-account/manage')->assertForbidden();
        $this->assertSame(['https://zad-sync-sa.onrender.com', 'https://cashier.zadsync.com'], \App\Services\App\FamilyStorePurchaseService::WEB_ORIGINS);
    }

    public function test_the_home_screen_app_claims_its_google_code_once_with_its_state(): void
    {
        $state = 'productive_family.'.str_repeat('a1B2', 10);
        $code = str_repeat('x', 64);
        \Illuminate\Support\Facades\Cache::put('google.redirect.auth.'.$code, ['state' => $state, 'payload' => []], now()->addMinutes(5));
        \Illuminate\Support\Facades\Cache::put('google.redirect.claim.'.hash('sha256', $state), $code, now()->addMinutes(5));

        $this->postJson('/api/v1/app/auth/google/redirect/claim', ['state' => 'productive_family.'.str_repeat('zZ', 20)])->assertNotFound();
        $this->postJson('/api/v1/app/auth/google/redirect/claim', ['state' => $state])->assertOk()->assertJsonPath('data.code', $code);
        $this->postJson('/api/v1/app/auth/google/redirect/claim', ['state' => $state])->assertNotFound();
        $this->postJson('/api/v1/app/auth/google/redirect/claim', ['state' => 'bad'])->assertUnprocessable();
    }
}
