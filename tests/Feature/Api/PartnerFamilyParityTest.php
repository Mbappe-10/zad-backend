<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\ProductiveFamily;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/** A partner's store gets what every ZAD Sync store gets: here, the wallet and withdrawals from day one. */
class PartnerFamilyParityTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    public function test_a_new_partner_has_its_store_wallet_at_zero(): void
    {
        $familyId = PartnerAccount::query()->value('productive_family_id');
        $w = Wallet::query()->where('owner_type', ProductiveFamily::class)->where('owner_id', $familyId)->first();
        $this->assertNotNull($w);
        $this->assertSame(0.0, (float) $w->available_balance);
    }

    public function test_the_wallet_page_never_says_no_wallet(): void
    {
        $familyId = PartnerAccount::query()->value('productive_family_id');
        Wallet::query()->where('owner_type', ProductiveFamily::class)->where('owner_id', $familyId)->delete();
        $this->par()->getJson('/api/v1/app/family/portal/wallet')->assertOk()->assertJsonPath('data.wallet.currency', 'SAR');
        $this->assertSame(1, Wallet::query()->where('owner_type', ProductiveFamily::class)->where('owner_id', $familyId)->count());
    }
}
