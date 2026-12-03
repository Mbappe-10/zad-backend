<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\RolePortalRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The admin edits ZAD Sync's legal data on a contract template; each signature freezes it. */
class ContractPartiesTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    public function test_platform_party_is_editable_carried_to_new_versions_and_frozen_on_signing(): void
    {
        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();
        $draft = RolePortalRecord::query()->where('role', 'partner')->where('module', 'contract')->firstOrFail();

        Sanctum::actingAs($owner);
        $this->patchJson("/api/admin/role-portal/{$draft->id}", [
            'status' => 'published',
            'platform_party' => ['legal_name' => 'مؤسسة زاد سينك', 'unified_number' => '7000000001',
                'representative_name' => 'محمد', 'representative_title' => 'المالك'],
        ])->assertOk()->assertJsonPath('data.payload.platform_party.representative_title', 'المالك');

        $this->registerPartnerViaGoogle('cp@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'store_name' => 'بيت عبير', 'owner_name' => 'عبير',
            'phone' => '0551239999', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        Sanctum::actingAs(User::query()->where('email', 'cp@example.com')->firstOrFail());
        $contract = $this->getJson('/api/v1/app/partner/portal/contract')->assertOk()
            ->assertJsonPath('data.contract.payload.platform_party.representative_name', 'محمد')->json('data.contract');
        $this->postJson('/api/v1/app/partner/portal/contract', ['contract_id' => $contract['id'], 'accepted' => true,
            'signature_base64' => 'data:image/png;base64,AAAA'])->assertOk();

        // A new version made from the dashboard keeps the platform data, and can change it.
        Sanctum::actingAs($owner);
        $this->postJson('/api/admin/role-portal', ['role' => 'partner', 'module' => 'contract', 'title' => 'عقد الشريك v2',
            'content' => str_repeat('بند جديد. ', 5), 'status' => 'draft'])->assertCreated()
            ->assertJsonPath('data.payload.platform_party.legal_name', 'مؤسسة زاد سينك');
        $this->patchJson("/api/admin/role-portal/{$draft->id}", ['platform_party' => ['representative_name' => 'خالد']])->assertOk();

        $acceptance = RolePortalRecord::query()->where('module', 'contract-acceptance')
            ->where('owner_type', PartnerAccount::class)->firstOrFail();
        $this->assertSame('محمد', $acceptance->payload['platform_party']['representative_name']);
        $this->assertSame('مؤسسة بيت عبير', $acceptance->payload['signer_party']['legal_name']);
    }
}
