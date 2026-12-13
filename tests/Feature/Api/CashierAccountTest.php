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
}
