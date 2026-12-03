<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Agency contracts between a partner and its families, the family portal, and the partner's store features. */
class PartnerAgencyTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private User $partnerUser;

    private string $familyToken;

    private const SIG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggiVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'unified_number' => '7012345673', 'store_name' => 'بيت عبير',
            'owner_name' => 'عبير', 'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partnerUser = User::query()->where('email', 'p1@example.com')->firstOrFail();
        PartnerAccount::query()->firstOrFail()->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->partnerUser);
        $invite = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->familyToken = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم محمد', 'store_name' => 'مطبخ أم محمد', 'phone' => '0559998877',
            'national_id' => '1098765432', 'pin' => '1357', 'pin_confirmation' => '1357', 'consent' => true,
        ])->assertCreated()->json('token');
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/families/'.PartnerFamily::query()->value('id').'/approve')->assertOk();
    }

    private function family(): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->familyToken)->getJson('/api/v1/app/partner-family/contract');
    }

    public function test_partner_publishes_and_family_signs_a_frozen_copy(): void
    {
        $draft = $this->getJson('/api/v1/app/partner/agency')->assertOk()->json('data.draft');
        $this->assertSame(1, $draft['version']);
        $this->family()->assertOk()->assertJsonPath('data.current', null)->assertJsonPath('data.needs_signature', false);

        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk()->assertJsonPath('data.status', 'published');

        $this->family()->assertOk()->assertJsonPath('data.needs_signature', true)
            ->assertJsonPath('data.current.version', 1);
        $this->assertStringContainsString('مطبخ أم محمد', $this->family()->json('data.current.body'));
        $this->assertStringContainsString('******5432', $this->family()->json('data.current.body'));

        $this->withToken($this->familyToken)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => false])
            ->assertStatus(422);
        $number = $this->withToken($this->familyToken)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])
            ->assertOk()->json('data.contract_number');
        $this->family()->assertJsonPath('data.needs_signature', false)->assertJsonPath('data.signed.contract_number', $number);

        // A new version: the old signed copy stays, and the family signs again.
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency', [
            'title' => 'عقد وكالة 2', 'body' => str_repeat('بند معدّل للوكالة. ', 10),
            'partner_party' => ['legal_name' => 'مؤسسة بيت عبير'],
        ])->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $this->family()->assertJsonPath('data.needs_signature', true)->assertJsonCount(1, 'data.history');

        Sanctum::actingAs($this->partnerUser);
        $this->getJson('/api/v1/app/partner/agency/signatures')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contract_number', $number);
    }

    public function test_admin_follows_agency_contracts_and_others_cannot(): void
    {
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $this->withToken($this->familyToken)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])->assertOk();

        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($owner);
        $partner = PartnerAccount::query()->firstOrFail();
        $this->getJson('/api/admin/partners/agency')->assertOk()->assertJsonPath('data.0.signed_current', 1);
        $sig = $this->getJson("/api/admin/partners/agency/{$partner->id}")->assertOk()->json('data.signatures.0.id');
        $this->getJson("/api/admin/partners/agency/signatures/{$sig}")->assertOk()->assertJsonPath('data.status', 'signed');

        // Another partner cannot read or revoke it.
        $this->registerPartnerViaGoogle('p2@example.com', [
            'legal_name' => 'مؤسسة ثانية', 'store_name' => 'ثاني', 'owner_name' => 'سارة',
            'phone' => '0551230002', 'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertCreated();
        $this->getJson("/api/v1/app/partner/agency/signatures/{$sig}")->assertNotFound();
        $this->postJson("/api/v1/app/partner/agency/signatures/{$sig}/revoke", ['reason' => 'xxxx'])->assertNotFound();
        $this->getJson('/api/admin/partners/agency')->assertForbidden();
    }

    public function test_family_edits_own_data_but_not_phone(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($this->familyToken)->patchJson('/api/v1/app/partner-family/me', [
            'store_name' => 'مطبخ أم محمد الجديد', 'city' => 'مكة', 'phone' => '0500000000',
        ])->assertOk()->assertJsonPath('data.store_name', 'مطبخ أم محمد الجديد')
            ->assertJsonPath('data.phone', '0559998877')->assertJsonPath('data.partner.phone', '0551230001');
    }

    public function test_partner_store_plan_is_its_own_choice_and_cashier_never_trials(): void
    {
        $familyId = AppProfile::query()->where('user_id', $this->partnerUser->id)->value('productive_family_id');
        $family = \App\Models\ProductiveFamily::query()->findOrFail($familyId);
        // The store plan (free / silver / gold) is bought separately, with a partner discount code from Zad.
        $this->assertSame('free', app(\App\Services\App\FamilyStorefrontService::class)->entitlement($family)['plan']);
        $cashier = app(\App\Services\App\CashierZadService::class);
        $this->assertNull($cashier->startTrialIfEligible($family));
        $this->assertSame('partner', $cashier->entitlement($family)['source']);
        $this->assertFalse($cashier->entitlement($family)['trial']);
    }

    public function test_partner_store_is_a_normal_market_store_waiting_for_admin_review(): void
    {
        $familyId = AppProfile::query()->where('user_id', $this->partnerUser->id)->value('productive_family_id');
        $this->assertSame('pending', \App\Models\Store::query()->where('productive_family_id', $familyId)->value('status'));
    }

    public function test_partner_uploads_its_logo_and_stamp_and_the_signed_copy_keeps_them(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->post('/api/v1/app/partner/agency', [
            'title' => 'عقد وكالة', 'body' => str_repeat('بند من بنود الوكالة. ', 10),
            'partner_party' => ['legal_name' => 'مؤسسة بيت عبير'],
            'logo' => \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.png', $png),
            'stamp' => \Illuminate\Http\UploadedFile::fake()->createWithContent('stamp.png', $png),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.logo', fn ($v) => str_starts_with((string) $v, 'data:image/png;base64,'))
            ->assertJsonPath('data.stamp', fn ($v) => str_starts_with((string) $v, 'data:image/png;base64,'));
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $this->family()->assertJsonPath('data.current.logo', fn ($v) => str_starts_with((string) $v, 'data:image/png;base64,'));
        $this->withToken($this->familyToken)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])
            ->assertOk()->assertJsonPath('data.logo', fn ($v) => str_starts_with((string) $v, 'data:image/png;base64,'))
            ->assertJsonPath('data.stamp', fn ($v) => str_starts_with((string) $v, 'data:image/png;base64,'));
    }
}
