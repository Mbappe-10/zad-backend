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
}
