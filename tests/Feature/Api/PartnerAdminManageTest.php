<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\PartnerAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «إدارة الشركاء ← إدارة كاملة»: the platform owner edits, renews and supports one partner. */
class PartnerAdminManageTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private User $owner;

    private PartnerAccount $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'unified_number' => '7012345673', 'store_name' => 'بيت عبير',
            'owner_name' => 'عبير', 'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partner = PartnerAccount::query()->firstOrFail();
        $this->app['auth']->forgetGuards();
    }

    public function test_owner_sees_full_partner_details(): void
    {
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/admin/partners/accounts/{$this->partner->id}")->assertOk()
            ->assertJsonPath('data.email', 'p1@example.com')->assertJsonPath('data.phone', '0551230001')
            ->assertJsonPath('data.login.google_linked', true)->assertJsonPath('data.families_count', 0);
    }

    public function test_owner_edits_data_and_new_email_signs_in_with_google(): void
    {
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", [
            'legal_name' => 'مؤسسة بيت عبير للتجارة', 'unified_number' => '7099999999', 'store_name' => 'بيت عبير مكة',
            'phone' => '0551230002', 'email' => 'new@example.com',
        ])->assertOk()->assertJsonPath('data.legal_name', 'مؤسسة بيت عبير للتجارة')
            ->assertJsonPath('data.store_name', 'بيت عبير مكة')->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.login.google_linked', false);

        $this->googlePartnerLogin('p1@example.com')->assertJsonPath('next_step', 'complete_partner_profile');
        $this->googlePartnerLogin('new@example.com')->assertOk()->assertJsonPath('next_step', 'partner_dashboard');
    }

    public function test_owner_extends_subscription_with_reason(): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/partners/accounts/{$this->partner->id}/extend", ['days' => 30])->assertStatus(422);
        $this->postJson("/api/admin/partners/accounts/{$this->partner->id}/extend", ['days' => 30, 'reason' => 'تعويض عن عطل'])
            ->assertOk()->assertJsonPath('data.subscription_active', true)
            ->assertJsonPath('data.history.0.action', 'subscription_extend');
    }

    public function test_owner_resets_cashier_pin_and_signs_partner_out(): void
    {
        $user = User::query()->where('email', 'p1@example.com')->firstOrFail();
        $user->createToken('x');
        Sanctum::actingAs($this->owner);
        $pin = $this->postJson("/api/admin/partners/accounts/{$this->partner->id}/reset-cashier-pin")->assertOk()->json('data.pin');
        $this->assertMatchesRegularExpression('/^\d{4}$/', $pin);
        $this->postJson("/api/admin/partners/accounts/{$this->partner->id}/logout-all")->assertOk();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_email_already_used_is_refused(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", ['email' => 'taken@example.com'])->assertStatus(422);
    }

    public function test_only_platform_owner(): void
    {
        Sanctum::actingAs(User::query()->where('email', 'p1@example.com')->firstOrFail());
        $this->getJson("/api/admin/partners/accounts/{$this->partner->id}")->assertForbidden();
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", ['legal_name' => 'xx xx'])->assertForbidden();
        $this->postJson("/api/admin/partners/accounts/{$this->partner->id}/extend", ['days' => 30, 'reason' => 'xxx'])->assertForbidden();
    }

    public function test_email_held_by_an_unfinished_google_sign_in_moves_to_the_partner(): void
    {
        // The partner tried Google with its new email before the admin changed it: an empty user was made.
        $this->googlePartnerLogin('new@gmail.com')->assertJsonPath('next_step', 'complete_partner_profile');
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", ['email' => 'new@gmail.com'])
            ->assertOk()->assertJsonPath('data.email', 'new@gmail.com');
        $this->googlePartnerLogin('new@gmail.com')->assertOk()->assertJsonPath('next_step', 'partner_dashboard')
            ->assertJsonPath('partner.store_name', 'بيت عبير');
    }

    public function test_empty_google_user_made_after_the_email_change_does_not_block_the_partner(): void
    {
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", ['email' => 'later@gmail.com'])->assertOk();
        // A stray Google user with the same identity but no account at all.
        $stray = User::factory()->create(['email' => 'stray@example.com', 'phone' => null, 'password' => null]);
        $stray->forceFill(['auth_provider' => 'google', 'provider_user_id' => 'g-'.sha1('later@gmail.com')])->save();
        $this->googlePartnerLogin('later@gmail.com')->assertOk()->assertJsonPath('next_step', 'partner_dashboard');
    }

    public function test_gmail_dots_typed_by_admin_still_match_the_google_account(): void
    {
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", ['email' => 'ali.hbab9989@gmail.com'])->assertOk();
        $this->googlePartnerLogin('alihbab9989@gmail.com')->assertOk()->assertJsonPath('next_step', 'partner_dashboard');
    }

    public function test_a_real_account_keeps_its_email(): void
    {
        $this->registerPartnerViaGoogle('other@example.com', [
            'legal_name' => 'مؤسسة ثانية', 'store_name' => 'متجر ثاني', 'owner_name' => 'سارة',
            'phone' => '0551230005', 'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertCreated();
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/partners/accounts/{$this->partner->id}/profile", ['email' => 'other@example.com'])->assertStatus(422);
    }
}
