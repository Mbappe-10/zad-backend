<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «شاشتك في جوالك»: the customer's own phone is the customer display. */
class CashierMirrorTest extends TestCase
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
            'code' => 'PF-MIR1', 'owner_name' => 'كوفي المرآة', 'phone' => '0551118888', 'status' => 'approved',
        ]);
        $this->store = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'مرآة', 'slug' => 'mirror-store', 'status' => 'active', 'is_open' => true,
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

    private function station(): array
    {
        $r = $this->getJson(self::API.'/mirror/stations')->assertOk();

        return $r->json('data.stations.0');
    }

    private function tokenOf(array $station): string
    {
        return basename(parse_url($station['url'], PHP_URL_PATH));
    }

    public function test_a_first_station_and_its_sticker_exist_without_setup(): void
    {
        $s = $this->station();
        $this->assertSame('كاشير ١', $s['name']);
        $this->assertSame(40, strlen($this->tokenOf($s)));

        $pdf = $this->get(self::API.'/mirror/stations/'.$s['id'].'/sticker')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));

        $this->get('/k/'.$this->tokenOf($s))->assertOk()->assertSee('شاشتك في جوالك')->assertSee('اعرض طلبي');
    }

    public function test_the_phone_sees_the_cart_live_then_its_receipt_and_order_after_paying(): void
    {
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        $key = str_repeat('a', 32);

        $this->getJson($api.'/state?key='.$key)->assertOk()->assertJsonPath('data.status', 'none');
        $this->postJson($api.'/join', ['key' => $key])->assertOk()->assertJsonPath('data.status', 'open');

        $this->putJson(self::API.'/mirror/stations/'.$s['id'].'/cart', ['items' => [
            ['name' => 'لاتيه', 'quantity' => 2, 'unit_price' => 14],
            ['name' => 'كوكيز', 'quantity' => 1, 'unit_price' => 9.5, 'image_url' => 'javascript:alert(1)'],
        ]])->assertOk();

        $state = $this->getJson($api.'/state?key='.$key)->assertOk();
        $state->assertJsonPath('data.status', 'open');
        $this->assertCount(2, $state->json('data.cart.lines'));
        $this->assertEquals(37.5, $state->json('data.cart.total'));
        $this->assertEqualsWithDelta(37.5 - 37.5 / 1.15, $state->json('data.cart.vat'), 0.01);
        $this->assertNull($state->json('data.cart.lines.1.image_url'), 'only https photos reach the phone');

        $coffee = Product::query()->forceCreate([
            'store_id' => $this->store->id, 'name_ar' => 'لاتيه', 'price' => 14, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small',
        ]);
        $sale = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 2]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true, 'order_eta_minutes' => 6,
            'mirror_station_id' => $s['id']])->assertCreated();
        $this->assertTrue($sale->json('data.mirrored'));

        $paid = $this->getJson($api.'/state?key='.$key)->assertOk();
        $paid->assertJsonPath('data.status', 'paid');
        $this->assertSame($sale->json('data.url'), $paid->json('data.result.receipt_url'));
        $this->assertSame($sale->json('data.order.order_no'), $paid->json('data.result.order.no'));
        $this->assertSame($sale->json('data.order.order_url'), $paid->json('data.result.order.url'));
        $this->assertSame(6, $paid->json('data.result.order.eta'));
        $this->assertEquals(28, $paid->json('data.result.total'));

        // The next customer's cart opens a fresh session: the paid phone keeps its receipt.
        $this->putJson(self::API.'/mirror/stations/'.$s['id'].'/cart', ['items' => [['name' => 'موكا', 'quantity' => 1, 'unit_price' => 16]]])->assertOk();
        $this->getJson($api.'/state?key='.$key)->assertOk()->assertJsonPath('data.status', 'paid');
    }

    public function test_a_handed_over_order_ends_and_the_phone_can_start_the_next_one(): void
    {
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        $key = str_repeat('d', 32);
        $cart = self::API.'/mirror/stations/'.$s['id'].'/cart';
        $this->postJson($api.'/join', ['key' => $key])->assertOk();
        $tea = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'شاي', 'price' => 5, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small']);
        $sale = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $tea->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true, 'mirror_station_id' => $s['id']])->assertCreated();
        $order = self::API.'/orders/'.$sale->json('data.order.id');

        $this->patchJson($order, ['status' => 'ready'])->assertOk();
        $this->getJson($api.'/state?key='.$key)->assertJsonPath('data.status', 'paid')->assertJsonPath('data.finished', false);
        $this->patchJson($order, ['status' => 'collected'])->assertOk();
        // Finished, with the receipt still there.
        $this->getJson($api.'/state?key='.$key)->assertJsonPath('data.finished', true)
            ->assertJsonPath('data.result.receipt_url', $sale->json('data.url'));

        // One tap and the same phone is live again: the next product shows on it.
        $this->postJson($api.'/join', ['key' => $key])->assertOk()->assertJsonPath('data.status', 'open');
        $this->putJson($cart, ['items' => [['name' => 'كرك', 'quantity' => 1, 'unit_price' => 6]]])->assertOk()->assertJsonPath('data.linked', true);
        $this->getJson($api.'/state?key='.$key)->assertJsonPath('data.cart.lines.0.name', 'كرك');
        $this->get('/k/'.$this->tokenOf($s))->assertOk()->assertSee('id="vDone"', false);
    }

    public function test_a_phone_that_left_never_gets_the_next_customers_order(): void
    {
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        $key = str_repeat('e', 32);
        $this->postJson($api.'/join', ['key' => $key])->assertOk();
        $this->travel(5)->minutes();
        $this->putJson(self::API.'/mirror/stations/'.$s['id'].'/cart', ['items' => [['name' => 'موكا', 'quantity' => 1, 'unit_price' => 16]]])
            ->assertOk()->assertJsonPath('data.linked', false);
        $this->getJson($api.'/state?key='.$key)->assertJsonPath('data.status', 'released')->assertJsonMissingPath('data.cart');
    }

    public function test_a_hundred_customers_at_one_counter_each_keep_their_own_order(): void
    {
        $this->withoutMiddleware([\Illuminate\Routing\Middleware\ThrottleRequests::class]);
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        $kabsa = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'كبسة', 'price' => 25, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small']);
        $phones = [];
        // Everyone scans the same sticker in turn, buys the very same thing, and waits.
        for ($i = 1; $i <= 100; $i++) {
            $key = str_pad((string) $i, 32, 'k', STR_PAD_LEFT);
            $this->postJson($api.'/join', ['key' => $key])->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.cart.lines', []);
            $sale = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $kabsa->id, 'quantity' => 1]], 'payment_method' => 'cash',
                'channel' => 'shop', 'order_pager' => true, 'mirror_station_id' => $s['id']], ['Idempotency-Key' => 'hundred-'.$i])->assertCreated();
            $phones[$i] = ['key' => $key, 'id' => $sale->json('data.order.id'), 'receipt' => $sale->json('data.url'), 'order' => $sale->json('data.order.order_url')];
        }
        $this->assertCount(100, array_unique(array_column($phones, 'receipt')));
        // Only number 57 is ready: his phone alone hears it.
        $this->patchJson(self::API.'/orders/'.$phones[57]['id'], ['status' => 'ready'])->assertOk();
        foreach ($phones as $i => $p) {
            $this->getJson($api.'/state?key='.$p['key'])->assertOk()->assertJsonPath('data.status', 'paid')
                ->assertJsonPath('data.result.order.no', $i)->assertJsonPath('data.result.receipt_url', $p['receipt']);
            $this->getJson(parse_url($p['order'], PHP_URL_PATH).'/status')->assertOk()
                ->assertJsonPath('data.order_no', $i)->assertJsonPath('data.status', $i === 57 ? 'ready' : 'preparing');
        }
    }

    public function test_the_next_customers_wait_their_turn_in_order(): void
    {
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        $cart = self::API.'/mirror/stations/'.$s['id'].'/cart';
        [$a, $b, $c] = [str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32)];
        $state = fn (string $k) => $this->getJson($api.'/state?key='.$k)->assertOk();
        $p = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'كبسة', 'price' => 25, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small']);

        $this->postJson($api.'/join', ['key' => $a])->assertJsonPath('data.status', 'open');
        $this->putJson($cart, ['items' => [['name' => 'كبسة', 'quantity' => 1, 'unit_price' => 25]]])->assertOk();
        foreach ([$b, $c] as $k) {
            $this->postJson($api.'/join', ['key' => $k])->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonMissingPath('data.cart');
        }
        // The first customer keeps his order, even with his phone locked for minutes.
        $state($a)->assertJsonPath('data.status', 'open')->assertJsonPath('data.cart.lines.0.name', 'كبسة');
        $this->travel(100)->seconds();
        $state($c)->assertJsonPath('data.status', 'waiting');
        $state($b)->assertJsonPath('data.status', 'waiting');

        $this->postJson(self::API.'/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'cash',
            'channel' => 'shop', 'order_pager' => true, 'mirror_station_id' => $s['id']])->assertCreated();
        // He paid: the second in line connects by itself, the third still waits, whoever asks first.
        $state($c)->assertJsonPath('data.status', 'waiting');
        $state($b)->assertJsonPath('data.status', 'open')->assertJsonPath('data.cart.lines', []);
        $this->putJson($cart, ['items' => [['name' => 'شاي', 'quantity' => 1, 'unit_price' => 5]]])->assertOk()->assertJsonPath('data.linked', true);
        $state($b)->assertJsonPath('data.cart.lines.0.name', 'شاي');
        $state($c)->assertJsonPath('data.status', 'waiting');
        $state($a)->assertJsonPath('data.status', 'paid');

        // The one waiting gives up and closes the page: he is out of the line, not connected to a stranger's order later.
        $this->travel(30)->minutes();
        $state($c)->assertJsonPath('data.status', 'none');
    }

    public function test_a_partner_counter_works_as_before(): void
    {
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        \App\Models\PartnerAccount::query()->create(['productive_family_id' => $this->family->id, 'legal_name' => 'بيت سوبو', 'status' => 'active', 'zad_commission_rate' => 5]);
        $this->postJson($api.'/join', ['key' => str_repeat('b', 32)])->assertOk();
        $this->postJson($api.'/join', ['key' => str_repeat('c', 32)])->assertOk()->assertJsonPath('data.status', 'open');
        $this->get('/k/'.$this->tokenOf($s))->assertOk()->assertDontSee('id="vWait"', false);
    }

    public function test_the_same_customer_moves_his_order_to_another_phone(): void
    {
        $s = $this->station();
        $api = '/api/v1/mirror/'.$this->tokenOf($s);
        $first = str_repeat('b', 32);
        $second = str_repeat('c', 32);

        $this->postJson($api.'/join', ['key' => $first])->assertOk();
        $this->postJson($api.'/join', ['key' => $second])->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->postJson($api.'/join', ['key' => $second, 'mine' => true])->assertOk()->assertJsonPath('data.status', 'open');
        $this->getJson($api.'/state?key='.$first)->assertOk()->assertJsonPath('data.status', 'released');
        $this->getJson($api.'/state?key='.$second)->assertOk()->assertJsonPath('data.status', 'open');

        $this->postJson($api.'/join', ['key' => 'short'])->assertStatus(422);
        $this->getJson('/api/v1/mirror/'.str_repeat('z', 40).'/state?key='.$first)->assertNotFound();
    }

    public function test_the_owner_manages_stations_and_a_retired_sticker_stops_working(): void
    {
        $s = $this->station();
        $added = $this->postJson(self::API.'/mirror/stations', ['name' => 'الدرايف ثرو'])->assertCreated();
        $this->patchJson(self::API.'/mirror/stations/'.$added->json('data.id'), ['name' => 'الشباك'])->assertOk()
            ->assertJsonPath('data.name', 'الشباك');
        $this->assertCount(2, $this->getJson(self::API.'/mirror/stations')->json('data.stations'));

        $this->deleteJson(self::API.'/mirror/stations/'.$s['id'])->assertOk();
        $this->assertCount(1, $this->getJson(self::API.'/mirror/stations')->json('data.stations'));
        $this->get('/k/'.$this->tokenOf($s))->assertNotFound();
        $this->assertDatabaseHas('cashier_mirror_stations', ['id' => $s['id'], 'is_active' => false]);
    }

    public function test_a_sale_without_a_station_or_for_another_store_changes_nothing(): void
    {
        $s = $this->station();
        $otherStore = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'غيره', 'slug' => 'other-mirror', 'status' => 'active', 'is_open' => true,
        ]);
        $foreign = DB::table('cashier_mirror_stations')->insertGetId([
            'store_id' => $otherStore->id, 'name' => 'غريب', 'token' => str_repeat('f', 40), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->putJson(self::API.'/mirror/stations/'.$foreign.'/cart', ['items' => []])->assertNotFound();
        $this->get(self::API.'/mirror/stations/'.$foreign.'/sticker')->assertNotFound();

        $p = Product::query()->forceCreate([
            'store_id' => $this->store->id, 'name_ar' => 'ماء', 'price' => 2, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 1, 'package_size' => 'small',
        ]);
        $sale = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop'])->assertCreated();
        $this->assertFalse($sale->json('data.mirrored'));
        $this->assertSame(0, DB::table('cashier_mirror_sessions')->where('status', 'paid')->count());
        $this->assertNotNull($s);
    }

    public function test_it_is_a_pro_feature(): void
    {
        FamilyCashierGrant::query()->where('productive_family_id', $this->family->id)->delete();
        $status = $this->getJson(self::API.'/mirror/stations')->status();
        $this->assertContains($status, [402, 403]);
    }
}
