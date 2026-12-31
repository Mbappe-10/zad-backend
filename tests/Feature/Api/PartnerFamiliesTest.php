<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyAudit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Partner phase 1: families, invite link, branches, brand and the family portal. */
class PartnerFamiliesTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private function partner(string $phone = '0551230001', string $email = 'p1@example.com', bool $active = true): User
    {
        $this->registerPartnerViaGoogle($email, [
            'legal_name' => 'مؤسسة بيت عبير', 'unified_number' => '7012345673', 'store_name' => 'بيت عبير',
            'owner_name' => 'عبير', 'phone' => $phone, 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $user = User::query()->where('email', $email)->firstOrFail();
        if ($active) {
            $this->account($user)->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        }

        return $user;
    }

    private function account(User $user): PartnerAccount
    {
        return PartnerAccount::query()->where('productive_family_id',
            AppProfile::query()->where('user_id', $user->id)->value('productive_family_id'))->firstOrFail();
    }

    private function inviteToken(User $user): string
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/v1/app/partner/invite')->assertOk()->json('data.token');
    }

    private function join(string $token, array $over = []): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/app/partner-family/register', $over + [
            'invite' => $token, 'owner_name' => 'أم محمد', 'store_name' => 'مطبخ أم محمد', 'phone' => '0559998877',
            'national_id' => '1098765432', 'fl_number' => 'FL-123456', 'city' => 'مكة', 'pin' => '1357',
            'pin_confirmation' => '1357', 'consent' => true,
        ]);
    }

    public function test_partner_signs_in_with_google_new_then_returning(): void
    {
        $this->googlePartnerLogin('new@example.com')->assertOk()
            ->assertJsonPath('next_step', 'complete_partner_profile')->assertJsonPath('partner', null);
        $this->partner('0551230009', 'new@example.com');
        $this->googlePartnerLogin('new@example.com')->assertOk()
            ->assertJsonPath('next_step', 'partner_dashboard')->assertJsonPath('partner.store_name', 'بيت عبير');
        // One account only: a second registration is refused.
        Sanctum::actingAs(User::query()->where('email', 'new@example.com')->firstOrFail());
        $this->postJson('/api/v1/app/partner/register', [
            'legal_name' => 'x x', 'store_name' => 'y y', 'owner_name' => 'z z', 'phone' => '0551230010',
            'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertStatus(409);
    }

    public function test_market_family_email_cannot_become_a_partner(): void
    {
        $family = \App\Models\ProductiveFamily::query()->create([
            'code' => 'FAM-1', 'owner_name' => 'أم علي', 'phone' => '0550000001', 'email' => 'fam@example.com', 'status' => 'active',
        ]);
        $user = User::factory()->create(['email' => 'fam@example.com', 'status' => 'active']);
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        $this->googlePartnerLogin('fam@example.com')->assertStatus(409);
        $this->assertSame(0, PartnerAccount::query()->count());
    }

    public function test_partner_cannot_sign_in_with_cashier_phone_and_pin(): void
    {
        $this->partner();
        $this->postJson('/api/v1/app/cashier-account/login', ['phone' => '0551230001', 'pin' => '4821'])->assertForbidden();
        $this->assertContains($this->postJson('/api/v1/app/partner/login', ['phone' => '0551230001', 'pin' => '4821'])->status(), [401, 404, 405]);
    }

    public function test_register_needs_google_sign_in(): void
    {
        $this->postJson('/api/v1/app/partner/register', [
            'legal_name' => 'x x', 'store_name' => 'y y', 'owner_name' => 'z z', 'phone' => '0551230010',
            'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertUnauthorized();
    }

    public function test_invite_needs_an_active_paid_partner(): void
    {
        $user = $this->partner(active: false);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/app/partner/invite')->assertStatus(409);
    }

    public function test_family_joins_from_invite_and_partner_approves(): void
    {
        $user = $this->partner();
        $token = $this->inviteToken($user);
        $this->getJson("/api/v1/app/partner-family/invite/{$token}")->assertOk()->assertJsonPath('data.brand.name', 'بيت عبير');

        $joined = $this->join($token)->assertCreated()->assertJsonPath('family.status', 'pending')
            ->assertJsonPath('family.national_id_masked', '******5432')->assertJsonMissingPath('family.national_id');
        $familyToken = $joined->json('token');

        $row = PartnerFamily::query()->firstOrFail();
        $raw = DB::table('partner_families')->value('national_id');
        $this->assertNotSame('1098765432', $raw, 'national ID must be stored encrypted');
        $this->assertSame('1098765432', $row->national_id);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/app/partner/families')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'pending');
        $this->postJson("/api/v1/app/partner/families/{$row->id}/approve")->assertOk()->assertJsonPath('data.status', 'active');

        $this->app['auth']->forgetGuards();
        $this->withToken($familyToken)->getJson('/api/v1/app/partner-family/me')->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.partner.name', 'بيت عبير');
    }

    public function test_family_token_cannot_reach_other_apis_and_sanctum_cannot_reach_portal(): void
    {
        $user = $this->partner();
        $familyToken = $this->join($this->inviteToken($user))->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($familyToken)->getJson('/api/v1/app/partner/me')->assertUnauthorized();
        $this->withToken($familyToken)->getJson('/api/v1/app/partner/families')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $sanctum = $user->createToken('t')->plainTextToken;
        $this->withToken($sanctum)->getJson('/api/v1/app/partner-family/me')->assertUnauthorized();
    }

    public function test_partner_cannot_see_or_change_another_partners_family(): void
    {
        $a = $this->partner();
        $this->join($this->inviteToken($a))->assertCreated();
        $family = PartnerFamily::query()->firstOrFail();

        $b = $this->partner('0551230002', 'p2@example.com');
        Sanctum::actingAs($b);
        $this->getJson('/api/v1/app/partner/families')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/app/partner/families/{$family->id}/approve")->assertNotFound();
        $this->patchJson("/api/v1/app/partner/families/{$family->id}", ['owner_name' => 'x x'])->assertNotFound();
        $this->postJson("/api/v1/app/partner/families/{$family->id}/reset-pin")->assertNotFound();
        $this->getJson("/api/v1/app/partner/families/{$family->id}/history")->assertNotFound();
        $this->assertSame('pending', $family->fresh()->status);
    }

    public function test_rotating_the_invite_kills_the_old_link(): void
    {
        $user = $this->partner();
        $old = $this->inviteToken($user);
        $new = $this->postJson('/api/v1/app/partner/invite/rotate')->assertOk()->json('data.token');
        $this->assertNotSame($old, $new);
        $this->getJson("/api/v1/app/partner-family/invite/{$old}")->assertNotFound();
        $this->join($old)->assertNotFound();
        $this->getJson("/api/v1/app/partner-family/invite/{$new}")->assertOk();
    }

    public function test_suspend_needs_reason_and_closes_family_sessions(): void
    {
        $user = $this->partner();
        $familyToken = $this->join($this->inviteToken($user))->json('token');
        $family = PartnerFamily::query()->firstOrFail();
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/app/partner/families/{$family->id}/approve")->assertOk();
        $this->postJson("/api/v1/app/partner/families/{$family->id}/suspend")->assertStatus(422);
        $this->postJson("/api/v1/app/partner/families/{$family->id}/suspend", ['reason' => 'تأخر التوريد'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->app['auth']->forgetGuards();
        $this->withToken($familyToken)->getJson('/api/v1/app/partner-family/me')->assertUnauthorized();
        $this->assertTrue(PartnerFamilyAudit::query()->where('action', 'suspend')->where('reason', 'تأخر التوريد')->exists());
    }

    public function test_family_login_wrong_pin_never_locks_and_reset_pin_works(): void
    {
        $user = $this->partner();
        $this->join($this->inviteToken($user))->assertCreated();
        $this->app['auth']->forgetGuards();
        foreach (range(1, 8) as $_) {
            $this->postJson('/api/v1/app/partner-family/login', ['phone' => '0559998877', 'pin' => '0000'])->assertStatus(422);
        }
        $this->postJson('/api/v1/app/partner-family/login', ['phone' => '0559998877', 'pin' => '1357'])->assertOk();

        $family = PartnerFamily::query()->firstOrFail();
        Sanctum::actingAs($user);
        $pin = $this->postJson("/api/v1/app/partner/families/{$family->id}/reset-pin")->assertOk()->json('data.pin');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/app/partner-family/login', ['phone' => '0559998877', 'pin' => '1357'])->assertStatus(422);
        $this->postJson('/api/v1/app/partner-family/login', ['phone' => '0559998877', 'pin' => $pin])->assertOk();
    }

    public function test_family_logout_revokes_token(): void
    {
        $user = $this->partner();
        $token = $this->join($this->inviteToken($user))->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/app/partner-family/logout')->assertOk();
        $this->withToken($token)->getJson('/api/v1/app/partner-family/me')->assertUnauthorized();
    }

    public function test_join_validation_is_arabic_and_requires_consent(): void
    {
        $user = $this->partner();
        $token = $this->inviteToken($user);
        $this->join($token, ['consent' => false, 'national_id' => '123'])->assertStatus(422)
            ->assertJsonPath('errors.consent.0', 'الموافقة على حفظ بياناتك مطلوبة.')
            ->assertJsonPath('errors.national_id.0', 'رقم الهوية أو الإقامة 10 أرقام ويبدأ بـ 1 أو 2.');
        $this->join($token)->assertCreated();
        $msg = $this->join($token)->assertStatus(422)->json('errors.phone.0');
        $this->assertStringContainsString('الدخول بالجوال والرمز', $msg);
        $this->assertStringNotContainsString('الشريك', $msg);
    }

    public function test_branches_and_brand(): void
    {
        $user = $this->partner();
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/v1/app/partner/branches', ['name' => 'فرع العزيزية', 'city' => 'مكة'])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/v1/app/partner/branches', ['name' => 'فرع العزيزية'])->assertStatus(422);
        $this->patchJson("/api/v1/app/partner/branches/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        $this->post('/api/v1/app/partner/brand', [
            'brand_name' => 'سوق بيت عبير', 'brand_color' => '#123ABC',
            'logo' => UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.name', 'سوق بيت عبير')
            ->assertJsonPath('data.color', '#123ABC');
        $this->assertStringStartsWith('data:image/png;base64,', (string) $this->account($user)->fresh()->brand_logo);
        $this->postJson('/api/v1/app/partner/brand', ['brand_color' => 'red'])->assertStatus(422);

        // A family joining picks only an active branch of this partner.
        $token = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->getJson("/api/v1/app/partner-family/invite/{$token}")->assertOk()->assertJsonCount(0, 'data.branches');
        $this->join($token, ['branch_id' => $id])->assertStatus(422);
    }

    public function test_non_partner_cannot_use_partner_dashboard(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/app/partner/families')->assertForbidden();
        $this->getJson('/api/v1/app/partner/invite')->assertForbidden();
    }
}
