<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P0: a partner's financial and legal records (invoices, contracts, settlements, signed receipts)
 * can never disappear through a cascading delete of the partner, a family, or the market family behind it.
 */
class PartnerRecordsProtectionTest extends TestCase
{
    use RefreshDatabase;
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

    /** The delete runs in its own savepoint so PostgreSQL can carry on after the refusal. */
    private function assertBlocked(callable $delete): void
    {
        try {
            DB::transaction($delete);
        } catch (QueryException $e) {
            // Only a foreign-key refusal counts: 23503 on PostgreSQL, "FOREIGN KEY constraint failed" on SQLite.
            $this->assertTrue(self::isForeignKeyRefusal($e), 'Refused for another reason: '.$e->getMessage());

            return;
        }
        $this->fail('The delete went through: financial records are not protected.');
    }

    public static function isForeignKeyRefusal(QueryException $e): bool
    {
        return $e->getCode() === '23503' || str_contains($e->getMessage(), 'FOREIGN KEY constraint failed');
    }

    private function seedRecords(): array
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->sell($cake, 2);
        $sid = $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()->json('data.id');
        $this->payOut($sid);
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertOk();

        return ['settlement' => $sid, 'partner' => PartnerAccount::query()->value('id')];
    }

    private function counts(): array
    {
        return collect(['partner_sales', 'partner_sale_items', 'partner_settlements', 'partner_settlement_acks',
            'partner_agency_signatures', 'partner_agency_templates', 'partner_families', 'partner_accounts', 'partner_supply_items'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    // TEST-001
    /** Statement → family approval → payout approval → cash payout, so the family can sign its receipt. */
    private function payOut(int $sid): void
    {
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/approve", ['pin' => '4821'])->assertOk();
        $due = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid)['families'][0]['due'];
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => $due])->assertOk();
    }

    public function test_partner_with_financial_records_cannot_be_deleted(): void
    {
        $ids = $this->seedRecords();
        $before = $this->counts();
        $this->assertBlocked(fn () => DB::table('partner_accounts')->where('id', $ids['partner'])->delete());
        $this->assertSame($before, $this->counts());
    }

    // TEST-002
    public function test_family_with_invoices_cannot_be_deleted(): void
    {
        $this->seedRecords();
        $before = $this->counts();
        $this->assertBlocked(fn () => DB::table('partner_families')->where('id', $this->familyId)->delete());
        $this->assertSame($before, $this->counts());
    }

    public function test_market_family_behind_a_partner_cannot_be_force_deleted(): void
    {
        $this->seedRecords();
        $before = $this->counts();
        $family = \App\Models\ProductiveFamily::query()->findOrFail(PartnerAccount::query()->value('productive_family_id'));
        $this->assertBlocked(fn () => $family->forceDelete());
        $this->assertSame($before, $this->counts());
    }

    // TEST-003: every financial link refuses a delete of the parent, and the totals stay intact.
    public function test_invoice_lines_settlements_receipts_and_contracts_are_protected(): void
    {
        $ids = $this->seedRecords();
        $total = (float) DB::table('partner_sale_items')->sum('line_total');
        $this->assertBlocked(fn () => DB::table('partner_sales')->delete());
        $this->assertBlocked(fn () => DB::table('partner_settlements')->where('id', $ids['settlement'])->delete());
        $this->assertBlocked(fn () => DB::table('partner_agency_templates')->delete());
        $this->assertBlocked(fn () => DB::table('partner_family_products')->delete());
        $this->assertEqualsWithDelta($total, (float) DB::table('partner_sale_items')->sum('line_total'), 0.001);
        $this->assertSame(2, DB::table('partner_settlement_acks')->count()); // statement approval + receipt
        $this->assertSame(1, DB::table('partner_agency_signatures')->count());
    }

    public function test_suspending_and_soft_deleting_still_work(): void
    {
        $this->seedRecords();
        $before = $this->counts();
        // A family is suspended, never deleted.
        $this->par()->postJson("/api/v1/app/partner/families/{$this->familyId}/suspend", ['reason' => 'مراجعة'])->assertOk();
        $this->assertSame('suspended', DB::table('partner_families')->where('id', $this->familyId)->value('status'));
        // The market family and store behind the partner can still be archived (soft delete).
        $pf = \App\Models\ProductiveFamily::query()->findOrFail(PartnerAccount::query()->value('productive_family_id'));
        \App\Models\Store::query()->where('productive_family_id', $pf->id)->firstOrFail()->delete();
        $pf->delete();
        $this->assertSoftDeleted('productive_families', ['id' => $pf->id]);
        $this->assertSame($before, $this->counts());
    }

    public function test_coupon_usage_records_are_protected(): void
    {
        $coupon = DB::table('partner_store_coupons')->insertGetId([
            'partner_account_id' => PartnerAccount::query()->value('id'),
            'store_id' => \App\Models\Store::query()->where('productive_family_id', PartnerAccount::query()->value('productive_family_id'))->value('id'),
            'code' => 'P0TEST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ] + self::couponDefaults());
        DB::table('partner_store_coupon_usages')->insert([
            'coupon_id' => $coupon, 'order_ref' => 'ORD-1', 'customer_key' => 'c1', 'subtotal_halalas' => 10000,
            'discount_halalas' => 1000, 'status' => 'redeemed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertBlocked(fn () => DB::table('partner_store_coupons')->where('id', $coupon)->delete());
        $this->assertSame(1, DB::table('partner_store_coupon_usages')->count());
    }

    /** Columns partner_store_coupons requires besides the keys, read from the schema so the test follows it. */
    private static function couponDefaults(): array
    {
        $out = [];
        foreach (\Illuminate\Support\Facades\Schema::getColumns('partner_store_coupons') as $c) {
            if ($c['nullable'] || $c['default'] !== null || $c['auto_increment']
                || in_array($c['name'], ['partner_account_id', 'store_id', 'code', 'status', 'created_at', 'updated_at'], true)) {
                continue;
            }
            $type = strtolower($c['type_name']);
            $out[$c['name']] = match (true) {
                str_contains($type, 'int'), str_contains($type, 'numeric'), str_contains($type, 'decimal') => 1,
                str_contains($type, 'bool') => false,
                str_contains($type, 'time'), str_contains($type, 'date') => now(),
                str_contains($type, 'json') => '{}',
                default => 'x',
            };
        }

        return $out;
    }

    public function test_short_lived_rows_still_clean_up_with_their_family(): void
    {
        // Sessions and notifications are not records: they still go away on their own.
        $this->fam()->getJson('/api/v1/app/partner-family/me')->assertOk();
        $this->assertGreaterThan(0, DB::table('partner_family_notifications')->count());
        DB::table('partner_family_notifications')->delete();
        DB::table('partner_family_sessions')->delete();
        $this->assertSame(0, DB::table('partner_family_sessions')->count());
    }
}
