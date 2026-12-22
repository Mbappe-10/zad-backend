<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierMaterial;
use App\Models\CashierRecipeItem;
use App\Models\CashierStaff;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierGrowthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierGrowthTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/app/family/cashier';

    private ProductiveFamily $family;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $plan?->update(['capabilities' => array_replace((array) $plan->capabilities, ['trial_enabled' => false])]);
        $this->family = ProductiveFamily::query()->create([
            'code' => 'PF-GRW1', 'owner_name' => 'أسرة الولاء', 'phone' => '0551117777', 'status' => 'approved',
        ]);
        $this->store = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'سوبو', 'slug' => 'grw-store', 'status' => 'active', 'is_open' => true,
        ]);
        $owner = User::factory()->create();
        AppProfile::query()->create([
            'user_id' => $owner->id, 'productive_family_id' => $this->family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family',
        ]);
        FamilyStoreGrant::query()->create([
            'productive_family_id' => $this->family->id, 'plan_code' => 'gold', 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(10),
        ]);
        FamilyCashierGrant::query()->create(['productive_family_id' => $this->family->id, 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(5)]);
        Sanctum::actingAs($owner);
    }

    private function product(string $name, float $price): Product
    {
        return Product::query()->forceCreate([
            'store_id' => $this->store->id, 'name_ar' => $name, 'price' => $price, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small',
        ]);
    }

    private function sell(Product $p, int $qty, string $phone, bool $redeem = false)
    {
        return $this->postJson(self::API.'/sales', ['items' => [['product_id' => $p->id, 'quantity' => $qty]],
            'payment_method' => 'cash', 'channel' => 'shop', 'customer_phone' => $phone] + ($redeem ? ['loyalty_redeem' => true] : []));
    }

    public function test_phone_numbers_are_normalized(): void
    {
        $this->assertSame('966551234567', CashierGrowthService::normalizePhone('0551234567'));
        $this->assertSame('966551234567', CashierGrowthService::normalizePhone('+966 55 123 4567'));
        $this->assertSame('966551234567', CashierGrowthService::normalizePhone('551234567'));
        $this->assertNull(CashierGrowthService::normalizePhone('0112345678'));
    }

    public function test_stamps_earn_on_each_visit_and_the_reward_is_taken_off_the_bill(): void
    {
        $juice = $this->product('حبحبوه', 10);
        $this->putJson(self::API.'/loyalty', ['active' => true, 'mode' => 'stamps', 'stamps_required' => 3, 'stamp_reward_value' => 8])
            ->assertOk()->assertJsonPath('data.mode', 'stamps');

        // The receipt comes with a ready WhatsApp message to the customer's number.
        $first = $this->sell($juice, 1, '0551234567')->assertCreated()
            ->assertJsonPath('data.loyalty.stamps', 1)->assertJsonPath('data.whatsapp.phone', '966551234567')->json('data');
        $this->assertStringStartsWith('https://wa.me/966551234567?text=', $first['whatsapp']['url']);
        $this->assertStringContainsString('أختامك: 1 من 3', $first['whatsapp']['text']);

        $this->sell($juice, 1, '0551234567')->assertCreated();
        // Not enough stamps yet: the reward is refused.
        $this->sell($juice, 1, '0551234567', true)->assertStatus(422);
        $this->sell($juice, 1, '0551234567')->assertCreated()->assertJsonPath('data.loyalty.reward_available', true);
        $this->getJson(self::API.'/loyalty/lookup?phone=0551234567')->assertOk()
            ->assertJsonPath('data.member.stamps', 3)->assertJsonPath('data.member.reward_value', 8);

        // 2 × 10 = 20, minus the 8 reward = 12 paid; the stamps restart and this visit earns one.
        $this->sell($juice, 2, '0551234567', true)->assertCreated()
            ->assertJsonPath('data.total', 12)->assertJsonPath('data.loyalty.stamps', 1)->assertJsonPath('data.loyalty.rewards_used', 1);
        $this->getJson(self::API.'/loyalty?q=0551234567')->assertOk()->assertJsonPath('data.members.0.visits', 4)
            ->assertJsonPath('data.members.0.phone', '0551234567');
    }

    public function test_points_earn_per_riyal_and_pay_part_of_a_bill(): void
    {
        $tray = $this->product('صينية', 50);
        $this->putJson(self::API.'/loyalty', ['active' => true, 'mode' => 'points', 'points_per_riyal' => 2,
            'point_value' => 0.05, 'min_redeem_points' => 100])->assertOk();
        $this->sell($tray, 2, '0559998888')->assertCreated()->assertJsonPath('data.loyalty.points', 200);
        // 200 points × 0.05 = 10 SAR off a 50 SAR bill: 40 paid, 200 used, 80 earned.
        $this->sell($tray, 1, '0559998888', true)->assertCreated()
            ->assertJsonPath('data.total', 40)->assertJsonPath('data.loyalty.points', 80);
        // Without a phone there is no WhatsApp and no loyalty.
        $this->postJson(self::API.'/sales', ['items' => [['product_id' => $tray->id, 'quantity' => 1]], 'payment_method' => 'cash', 'channel' => 'shop'])
            ->assertCreated()->assertJsonPath('data.whatsapp', null)->assertJsonPath('data.loyalty', null);
    }

    public function test_attendance_starts_when_an_employee_opens_the_cashier_and_ends_on_lock(): void
    {
        $staff = CashierStaff::query()->create(['store_id' => $this->store->id, 'name' => 'نوف', 'role' => 'cashier', 'permissions' => ['sell']]);
        $growth = app(CashierGrowthService::class);
        $growth->checkIn($staff, null, 'account');
        $growth->checkIn($staff, null, 'account'); // the same day is not opened twice
        $this->assertSame(1, DB::table('cashier_attendance')->count());
        $this->getJson(self::API.'/attendance?days=1')->assertOk()
            ->assertJsonPath('data.by_staff.0.staff_name', 'نوف')->assertJsonPath('data.by_staff.0.present_now', true);
        $growth->checkOut($staff->id, 'lock');
        $this->getJson(self::API.'/attendance?days=1')->assertJsonPath('data.records.0.check_out_by', 'lock')
            ->assertJsonPath('data.by_staff.0.present_now', false);

        // A day left open ends by itself.
        DB::table('cashier_attendance')->insert(['store_id' => $this->store->id, 'staff_id' => $staff->id, 'source' => 'device',
            'check_in_at' => now()->subHours(20), 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('zad:cashier-attendance-close')->assertSuccessful();
        $this->assertSame(0, DB::table('cashier_attendance')->whereNull('check_out_at')->count());
        // The owner is not tracked.
        $growth->checkIn(app(\App\Services\App\CashierStaffService::class)->ownerRow($this->store), null, 'account');
        $this->assertSame(2, DB::table('cashier_attendance')->count());
    }

    public function test_net_profit_takes_off_cost_of_goods_and_expenses(): void
    {
        $cup = $this->product('كركديه', 10);
        $sugar = CashierMaterial::query()->create(['store_id' => $this->store->id, 'name' => 'سكر', 'unit' => 'كيس', 'quantity' => 10, 'unit_cost' => 12]);
        CashierRecipeItem::query()->create(['product_id' => $cup->id, 'material_id' => $sugar->id, 'per_unit' => 0.25]); // 3 SAR a cup
        $this->postJson(self::API.'/sales', ['items' => [['product_id' => $cup->id, 'quantity' => 10]], 'payment_method' => 'cash', 'channel' => 'shop'])
            ->assertCreated();
        $this->postJson(self::API.'/expenses', ['category' => 'rent', 'amount' => 40, 'spent_on' => now('Asia/Riyadh')->toDateString()])->assertCreated();
        $this->postJson(self::API.'/expenses', ['category' => 'bribes', 'amount' => 5, 'spent_on' => now('Asia/Riyadh')->toDateString()])->assertStatus(422);

        $profit = $this->getJson(self::API.'/profit')->assertOk()->json('data');
        $this->assertEqualsWithDelta(100, $profit['revenue'], 0.001);
        $this->assertEqualsWithDelta(30, $profit['cost_of_goods'], 0.001);
        $this->assertEqualsWithDelta(70, $profit['gross_profit'], 0.001);
        $this->assertEqualsWithDelta(40, $profit['expenses'], 0.001);
        $this->assertEqualsWithDelta(30, $profit['net_profit'], 0.001);
        $this->assertSame('rent', $profit['expenses_by_category'][0]['category']);

        $id = $this->getJson(self::API.'/expenses')->json('data.items.0.id');
        $this->deleteJson(self::API."/expenses/{$id}")->assertOk();
        $this->assertEqualsWithDelta(70, $this->getJson(self::API.'/profit')->json('data.net_profit'), 0.001);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.support_whatsapp', '966598990748');
    }

    public function test_an_expense_with_a_period_is_spread_over_its_days(): void
    {
        $sugar = CashierMaterial::query()->create(['store_id' => $this->store->id, 'name' => 'سكر', 'unit' => 'كيس', 'quantity' => 10, 'unit_cost' => 12]);
        CashierRecipeItem::query()->create(['product_id' => $cup->id, 'material_id' => $sugar->id, 'per_unit' => 0.25]); // 3 SAR a cup
        $this->
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-15 12:00', 'Asia/Riyadh'));
        // A 310 bill covering 31 days from 17 November: 14 days in November, 17 in December.
        $this->postJson(self::API.'/expenses', ['category' => 'utilities', 'amount' => 310, 'spent_on' => '2026-12-10',
            'period_from' => '2026-11-17', 'period_to' => '2026-12-17'])->assertCreated();
        $this->getJson(self::API.'/expenses?month=2026-11')->assertOk()->assertJsonPath('data.total', 140);
        $this->getJson(self::API.'/expenses?month=2026-12')->assertOk()->assertJsonPath('data.total', 170);
        // A gas cylinder counts when paid, until it is marked finished.
        $gas = $this->postJson(self::API.'/expenses', ['category' => 'gas', 'amount' => 30, 'spent_on' => '2026-11-29'])->assertCreated()->json('data.id');
        $this->getJson(self::API.'/expenses?month=2026-11')->assertJsonPath('data.total', 170);
        $this->postJson(self::API."/expenses/{$gas}/finish", ['finished_on' => '2026-12-04'])->assertOk();
        $this->getJson(self::API.'/expenses?month=2026-11')->assertJsonPath('data.total', 150);
        $this->getJson(self::API.'/expenses?month=2026-12')->assertJsonPath('data.total', 190);
    }
}
