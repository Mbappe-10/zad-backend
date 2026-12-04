<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P0: the protection migration on a database that already holds partner records:
 * UP (already applied) → DOWN → UP again, with every row identical at each step.
 * Runs without the per-test transaction so each step is a real, committed schema change.
 */
class PartnerRecordsMigrationTest extends TestCase
{
    use DatabaseMigrations;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private const SIG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggiVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

    private User $partnerUser;

    private string $familyToken;

    private int $familyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'store_name' => 'بيت عبير', 'owner_name' => 'عبير',
            'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partnerUser = User::query()->where('email', 'p1@example.com')->firstOrFail();
        PartnerAccount::query()->firstOrFail()->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $invite = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->familyToken = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم محمد', 'store_name' => 'مطبخ أم محمد', 'phone' => '0559998877',
            'national_id' => '1098765432', 'pin' => '1357', 'pin_confirmation' => '1357', 'consent' => true,
        ])->assertCreated()->json('token');
        $this->familyId = PartnerFamily::query()->value('id');
        Sanctum::actingAs($this->partnerUser);
        $this->postJson("/api/v1/app/partner/families/{$this->familyId}/approve")->assertOk();
        $this->fam()->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])->assertOk();
    }

    private function fam(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->familyToken);
    }

    private function par(): self
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        Sanctum::actingAs($this->partnerUser);

        return $this;
    }

    private function product(string $name, float $price, int $qty): int
    {
        $pid = $this->fam()->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $s = $this->fam()->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty]]])->json('data');
        $this->par()->postJson("/api/v1/app/partner/supply/{$s['id']}/receive", ['items' => [
            ['id' => $s['items'][0]['id'], 'accepted' => $qty, 'rejected' => 0],
        ]])->assertOk();

        return $pid;
    }

    private function sell(int $pid, int $qty): void
    {
        $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $pid, 'qty' => $qty]], 'payment_method' => 'cash',
        ])->assertCreated();
    }

    /**
     * Like DatabaseMigrations, without its closing migrate:rollback: some older, unrelated migrations cannot roll
     * back. The next RefreshDatabase test starts again from migrate:fresh, so nothing written here leaks.
     */
    public function runDatabaseMigrations(): void
    {
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        });
    }

    private const TABLES = ['partner_accounts', 'partner_families', 'partner_agency_templates', 'partner_agency_signatures',
        'partner_family_products', 'partner_supply_requests', 'partner_supply_items', 'partner_sales', 'partner_sale_items',
        'partner_settlements', 'partner_settlement_requests', 'partner_settlement_acks'];

    /** A fingerprint of every row of every protected table. */
    private function snapshot(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn ($t) => [$t => [
            'rows' => DB::table($t)->count(),
            'hash' => md5(json_encode(DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())),
        ]])->all();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_04_000003_protect_partner_financial_records.php');
    }

    private function deleteIsRefused(string $table): bool
    {
        DB::beginTransaction();
        try {
            DB::table($table)->delete();

            return false;
        } catch (QueryException $e) {
            $this->assertTrue(PartnerRecordsProtectionTest::isForeignKeyRefusal($e), $e->getMessage());

            return true;
        } finally {
            DB::rollBack();
        }
    }

    /** Statement → family approval → payout approval → cash payout, so the family can sign its receipt. */
    private function payOut(int $sid): void
    {
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/approve", ['pin' => '4821'])->assertOk();
        $due = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid)['families'][0]['due'];
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => $due])->assertOk();
    }

    public function test_up_down_up_on_a_database_with_records_keeps_every_row(): void
    {
        $pid = $this->product('كيكة', 10, 5);
        $this->sell($pid, 2);
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertCreated();
        $sid = $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()->json('data.id');
        $this->payOut($sid);
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertOk();

        $before = $this->snapshot();
        $this->assertGreaterThan(0, $before['partner_sale_items']['rows']);
        $this->assertGreaterThan(0, $before['partner_settlement_acks']['rows']);
        $this->assertTrue($this->deleteIsRefused('partner_sales'), 'UP: deleting invoices must be refused');

        $this->migration()->down();
        $this->assertSame($before, $this->snapshot(), 'DOWN changed data');
        $this->assertFalse($this->deleteIsRefused('partner_sales'), 'DOWN: the old cascade should be back');
        $this->assertSame($before, $this->snapshot(), 'the rolled-back delete left a trace');

        $this->migration()->up();
        $this->assertSame($before, $this->snapshot(), 'UP again changed data');
        foreach (['partner_sales', 'partner_families', 'partner_accounts', 'partner_settlements', 'partner_agency_templates'] as $t) {
            $this->assertTrue($this->deleteIsRefused($t), "UP again: deleting {$t} must be refused");
        }
        $this->assertSame($before, $this->snapshot());
    }
}
