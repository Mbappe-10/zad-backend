<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierDevice;
use App\Models\CashierStaff;
use App\Models\FamilyCashierGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierContext;
use App\Services\App\ZadAi\ZadAiLanguage;
use App\Services\App\ZadAi\ZadAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use App\Jobs\Notifications\PrepareNotificationCampaignJob;
use App\Models\NotificationCampaign;
use App\Services\App\ZadAi\ZadAiWatch;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «زاد AI»: understands everyday Arabic, and answers ONLY from the signed-in store's records. */
final class ZadAiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/app/family/cashier/zad-ai';

    private Store $mine;

    private Store $other;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->mine, $owner] = $this->store('PF-AI-1', 'كبسة الحارة', 'kabsa-hara');
        [$this->other] = $this->store('PF-AI-2', 'محل الجيران', 'jeeran');
        Sanctum::actingAs($owner);
    }

    /** @return array{0:Store,1:User} */
    private function store(string $code, string $name, string $slug): array
    {
        $family = ProductiveFamily::query()->create(['code' => $code, 'owner_name' => 'مالك', 'phone' => '05'.random_int(10000000, 99999999), 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => $name, 'slug' => $slug, 'status' => 'cashier_only', 'is_open' => true]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);

        return [$store, $user];
    }

    private function sale(Store $store, float $total, array $items, ?Carbon $at = null, string $staff = 'أحمد'): void
    {
        SaleReceipt::query()->create([
            'public_token' => Str::random(40), 'sale_type' => 'quick', 'channel' => 'shop', 'store_id' => $store->id, 'store_name' => $store->name_ar,
            'payment_method' => 'cash', 'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'total' => $total, 'status' => 'paid',
            'issued_at' => ($at ?? now())->copy()->utc(), 'items' => $items, 'staff_name' => $staff, 'number' => 'R-'.Str::random(6),
        ]);
    }

    private function product(Store $store, string $name, float $price): Product
    {
        return Product::query()->create(['store_id' => $store->id, 'name_ar' => $name, 'price' => $price, 'status' => 'active', 'is_available' => true]);
    }

    public function test_it_understands_greetings_and_dialect_and_answers_from_this_store_only(): void
    {
        $kabsa = $this->product($this->mine, 'كبسة دجاج', 28);
        $this->sale($this->mine, 56, [['product_id' => $kabsa->id, 'name' => 'كبسة دجاج', 'quantity' => 2, 'unit_price' => 28, 'total' => 56]]);
        $this->sale($this->mine, 24, [['product_id' => null, 'name' => 'لبن', 'quantity' => 8, 'unit_price' => 3, 'total' => 24]]);
        // The neighbour's big sale must never leak into my numbers.
        $theirs = $this->product($this->other, 'مندي سري', 99);
        $this->sale($this->other, 9999, [['product_id' => $theirs->id, 'name' => 'مندي سري', 'quantity' => 1, 'unit_price' => 9999, 'total' => 9999]]);

        $a = $this->postJson(self::API.'/ask', ['text' => 'السلام عليكم، الله يعطيك العافية يا مساعدي الذكي، لو سمحت عطني تقرير اليوم'])->assertOk()->json('data');
        $this->assertSame('summary', $a['intent']);
        $this->assertStringContainsString('وعليكم السلام', $a['greeting']);
        $this->assertStringContainsString('الله يعافيك', $a['greeting']);
        $this->assertSame('80 ر.س', $a['rows'][0]['v']);
        $this->assertSame('2', $a['rows'][1]['v']);
        $json = json_encode($a, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('9,999', $json);
        $this->assertStringNotContainsString('مندي سري', $json);

        $top = $this->postJson(self::API.'/ask', ['text' => 'يعطيك العافيه وش اكثر شي انباع اليوم'])->assertOk()->json('data');
        $this->assertSame('top', $top['intent']);
        $this->assertStringContainsString('لبن', $top['rows'][0]['k']);
        $this->assertStringNotContainsString('مندي سري', json_encode($top, JSON_UNESCAPED_UNICODE));

        // Naming the neighbour's product: my assistant doesn't know it.
        $why = $this->postJson(self::API.'/ask', ['text' => 'ليش ما انباع مندي سري'])->assertOk()->json('data');
        $this->assertSame('why_unsold', $why['intent']);
        $this->assertSame('أي منتج تقصد؟', $why['title']);
    }

    public function test_follow_up_keeps_the_question_and_changes_the_day(): void
    {
        $this->sale($this->mine, 40, [['name' => 'شاي', 'quantity' => 10, 'unit_price' => 4, 'total' => 40]], now()->subDay());
        $this->postJson(self::API.'/ask', ['text' => 'كم بعنا اليوم'])->assertOk();
        $a = $this->postJson(self::API.'/ask', ['text' => 'طيب وأمس؟'])->assertOk()->json('data');
        $this->assertSame('summary', $a['intent']);
        $this->assertSame('yesterday', $a['period']['key']);
        $this->assertSame('40 ر.س', $a['rows'][0]['v']);
    }

    public function test_unsold_purchases_and_why_analysis_use_my_records(): void
    {
        $sold = $this->product($this->mine, 'كبسة لحم', 45);
        $this->product($this->mine, 'سلطة فواكه', 30);
        $this->product($this->mine, 'سلطة خضار', 8);
        $this->product($this->mine, 'سلطة جرجير', 9);
        $this->product($this->other, 'منتج الجيران الراكد', 5);
        $this->sale($this->mine, 45, [['product_id' => $sold->id, 'name' => 'كبسة لحم', 'quantity' => 1, 'unit_price' => 45, 'total' => 45]]);

        $u = $this->postJson(self::API.'/ask', ['text' => 'وش الاشياء اللي ما انباعت اليوم'])->assertOk()->json('data');
        $this->assertSame('unsold', $u['intent']);
        $names = array_column($u['rows'], 'k');
        $this->assertContains('سلطة فواكه', $names);
        $this->assertNotContains('كبسة لحم', $names);
        $this->assertNotContains('منتج الجيران الراكد', $names);

        DB::table('cashier_bills')->insert([
            ['store_id' => $this->mine->id, 'kind' => 'purchase', 'category' => 'raw', 'supplier_name' => 'مورد الأرز', 'invoice_at' => now()->utc(), 'total' => 230, 'vat_amount' => 30,
                'method' => 'cash', 'captured_via' => 'camera', 'qr_read' => true, 'photo_path' => 'x.jpg', 'created_by_name' => 'المحاسب سعد', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $this->other->id, 'kind' => 'purchase', 'category' => 'raw', 'supplier_name' => 'مورد الجيران', 'invoice_at' => now()->utc(), 'total' => 7777, 'vat_amount' => 0,
                'method' => 'cash', 'captured_via' => 'camera', 'qr_read' => false, 'photo_path' => null, 'created_by_name' => 'غريب', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $p = $this->postJson(self::API.'/ask', ['text' => 'ابغى اشوف وش اشترى المحاسب اليوم'])->assertOk()->json('data');
        $this->assertSame('purchases', $p['intent']);
        $this->assertSame('230 ر.س', $p['rows'][0]['v']);
        $json = json_encode($p, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('المحاسب سعد', $json);
        $this->assertStringNotContainsString('مورد الجيران', $json);
        $this->assertStringNotContainsString('7,777', $json);

        // «سلطة فواكه» costs 30 while the other salads cost 8–9: the why-answer says so.
        $w = $this->postJson(self::API.'/ask', ['text' => 'ليش سلطة فواكه ما تنباع؟'])->assertOk()->json('data');
        $this->assertSame('why_unsold', $w['intent']);
        $this->assertStringContainsString('سلطة فواكه', $w['title']);
        $this->assertTrue(collect($w['tips'])->contains(fn ($t) => str_contains($t['text'], 'أغلى من متوسط')));
    }

    public function test_food_library_advice_and_greeting_only(): void
    {
        $a = $this->postJson(self::API.'/ask', ['text' => 'يعطيك العافية يا اخوي، أفكر أضيف سحلب'])->assertOk()->json('data');
        $this->assertSame('food_advice', $a['intent']);
        $this->assertStringContainsString('السحلب', $a['title']);
        $this->assertNotEmpty($a['tips']);

        $g = $this->postJson(self::API.'/ask', ['text' => 'السلام عليكم'])->assertOk()->json('data');
        $this->assertSame('greeting', $g['intent']);
        $this->assertNotEmpty($g['chips']);
    }

    public function test_who_may_use_it_and_history_is_per_store(): void
    {
        $cashier = new CashierStaff(['store_id' => $this->mine->id, 'name' => 'نوف', 'role' => 'cashier', 'permissions' => ['sell']]);
        $supervisor = new CashierStaff(['store_id' => $this->mine->id, 'name' => 'هند', 'role' => 'supervisor', 'permissions' => ['sell', 'reports']]);
        $this->assertFalse(ZadAiService::allowed(new CashierContext($this->mine, $cashier)));
        $this->assertTrue(ZadAiService::allowed(new CashierContext($this->mine, $supervisor)));
        $this->assertTrue(ZadAiService::allowed(new CashierContext($this->mine, null)));
        $this->assertFalse(ZadAiService::allowed(new CashierContext($this->mine, $supervisor, new CashierDevice())));

        $this->postJson(self::API.'/ask', ['text' => 'مبيعات اليوم'])->assertOk();
        DB::table('zad_ai_messages')->insert(['store_id' => $this->other->id, 'staff_key' => 'owner', 'role' => 'user', 'body' => 'سؤال الجيران', 'created_at' => now(), 'updated_at' => now()]);
        $h = $this->getJson(self::API)->assertOk()->json('data');
        $this->assertSame('زاد AI', $h['name']);
        $this->assertCount(2, $h['messages']);
        $this->assertStringNotContainsString('سؤال الجيران', json_encode($h, JSON_UNESCAPED_UNICODE));
    }

    public function test_chat_is_deleted_after_24_hours_and_sales_stay(): void
    {
        $this->sale($this->mine, 10, [['name' => 'شاي', 'quantity' => 1, 'unit_price' => 10, 'total' => 10]]);
        DB::table('zad_ai_messages')->insert([
            ['store_id' => $this->mine->id, 'staff_key' => 'owner', 'role' => 'user', 'body' => 'قديم', 'created_at' => now()->subHours(25), 'updated_at' => now()->subHours(25)],
            ['store_id' => $this->mine->id, 'staff_key' => 'owner', 'role' => 'user', 'body' => 'جديد', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()],
        ]);
        $this->assertSame(1, ZadAiService::purge());
        $this->assertSame(['جديد'], DB::table('zad_ai_messages')->pluck('body')->all());
        $this->assertSame(1, SaleReceipt::query()->count());
    }

    public function test_it_answers_about_waste_and_typed_expenses(): void
    {
        $this->assertSame('waste', \App\Services\App\ZadAi\ZadAiLanguage::intent(\App\Services\App\ZadAi\ZadAiLanguage::courtesy('كم الهدر هالشهر')['clean']));
        $service = app(\App\Services\App\ZadAi\ZadAiService::class);
        $context = new \App\Services\App\CashierContext($this->mine, null);
        $this->assertStringContainsString('ما فيه دفعات', $service->answer($context, 'كم الهدر هالشهر')['title']);
        \Illuminate\Support\Facades\DB::table('cashier_expenses')->insert(['store_id' => $this->mine->id, 'category' => 'gas', 'amount' => 30,
            'spent_on' => now('Asia/Riyadh')->toDateString(), 'method' => 'cash', 'created_at' => now(), 'updated_at' => now()]);
        $rows = $service->answer($context, 'كم مصاريف الغاز هالشهر')['rows'];
        $this->assertContains('— غاز', array_column($rows, 'k'));
    }

    public function test_language_periods(): void
    {
        $now = Carbon::create(2026, 12, 18, 20, 0, 0, 'Asia/Riyadh'); // a Friday
        $p = fn (string $q) => ZadAiLanguage::period(ZadAiLanguage::courtesy($q)['clean'], $now);
        $this->assertSame('2026-12-17', $p('كم بعنا امس')['from']->toDateString());
        $this->assertSame('2026-12-16', $p('اول امس')['from']->toDateString());
        $this->assertSame('2026-12-17', $p('يوم الخميس')['from']->toDateString());
        $this->assertSame('2026-11-01', $p('الشهر اللي فات')['from']->toDateString());
        $this->assertSame('2026-11-30', $p('الشهر اللي فات')['to']->toDateString());
        $this->assertSame(['2026-12-01', '2026-12-15'], [$p('من 1 لين 15')['from']->toDateString(), $p('من 1 لين 15')['to']->toDateString()]);
        $this->assertSame('2026-12-09', $p('اخر 10 ايام')['from']->toDateString());
        $this->assertSame('summary', ZadAiLanguage::intent(ZadAiLanguage::courtesy('يعطيك العافيه عطني تقريييير اليوم')['clean']));
        $this->assertSame('staff', ZadAiLanguage::intent(ZadAiLanguage::courtesy('مين اكثر كاشير باع')['clean']));
        $this->assertSame('stock', ZadAiLanguage::intent(ZadAiLanguage::courtesy('وش قرب يخلص من المخزون')['clean']));
    }

    // ---------------------------------------------------------------- batches 2–3

    public function test_profit_goal_settings_and_lock(): void
    {
        $this->sale($this->mine, 1150, [['name' => 'كبسة', 'quantity' => 10, 'unit_price' => 115, 'total' => 1150]]);
        $this->putJson(self::API.'/settings', ['fixed_costs' => ['rent' => 3000, 'salaries' => 0], 'goal_monthly' => 30000])->assertOk()
            ->assertJsonPath('data.fixed_total', 3000)->assertJsonPath('data.locked', false);
        $p = $this->postJson(self::API.'/ask', ['text' => 'يعطيك العافية، هل انا رابح هالشهر؟'])->assertOk()->json('data');
        $this->assertSame('profit', $p['intent']);
        $this->assertNotNull($p['progress']);
        $g = $this->postJson(self::API.'/ask', ['text' => 'كم باقي على هدف الشهر'])->assertOk()->json('data');
        $this->assertSame('goal', $g['intent']);
        $this->assertSame('30,000 ر.س', $g['rows'][0]['v']);

        // Owner PIN: locked without it, open with it; the hash never leaves the server.
        $this->putJson(self::API.'/settings', ['pin' => '1234'])->assertOk()->assertJsonPath('data.locked', true)->assertJsonMissingPath('data.lock_pin_hash');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.locked', true)->assertJsonMissingPath('data.messages');
        $this->postJson(self::API.'/ask', ['text' => 'مبيعات اليوم'])->assertStatus(423);
        $this->postJson(self::API.'/unlock', ['pin' => '9999'])->assertStatus(422);
        $this->postJson(self::API.'/ask', ['text' => 'مبيعات اليوم'], ['X-ZadAi-Pin' => '1234'])->assertOk();
    }

    public function test_tax_forecast_pairs_pricing_status_and_why_drop(): void
    {
        $this->mine->forceFill(['vat_number' => '311111111100003'])->save();
        $kabsa = $this->product($this->mine, 'كبسة دجاج', 28);
        $line = fn (int $q) => [['product_id' => $kabsa->id, 'name' => 'كبسة دجاج', 'quantity' => $q, 'unit_price' => 28, 'total' => 28 * $q], ['name' => 'لبن', 'quantity' => 1, 'unit_price' => 3, 'total' => 3]];
        $tomorrow = now('Asia/Riyadh')->addDay();
        foreach ([1, 2] as $w) {
            $this->sale($this->mine, 59, $line(2), $tomorrow->copy()->subWeeks($w)->setTime(13, 0));
        }
        $this->sale($this->mine, 31, $line(1), now('Asia/Riyadh')->subWeek()->startOfDay()->addHour());
        $this->sale($this->mine, 31, $line(1), now('Asia/Riyadh')->subWeek()->startOfDay()->addHours(2));
        $this->sale($this->mine, 31, $line(1), now()->subMinute());
        SaleReceipt::query()->where('store_id', $this->mine->id)->update(['vat_amount' => 4]);

        $t = $this->postJson(self::API.'/ask', ['text' => 'طمني على الضريبه'])->assertOk()->json('data');
        $this->assertSame('tax', $t['intent']);
        $this->assertStringContainsString('المستحقة', $t['title']);

        $f = $this->postJson(self::API.'/ask', ['text' => 'وش اجهز بكره؟'])->assertOk()->json('data');
        $this->assertSame('forecast', $f['intent']);
        $this->assertSame('كبسة دجاج', $f['table']['rows'][0][0]);

        $pr = $this->postJson(self::API.'/ask', ['text' => 'وش ينطلب مع بعض'])->assertOk()->json('data');
        $this->assertSame('pairs', $pr['intent']);
        $this->assertStringContainsString('+', $pr['rows'][0]['k']);

        $pc = $this->postJson(self::API.'/ask', ['text' => 'لو رفعت كبسة دجاج ريالين كم يزيد ربحي'])->assertOk()->json('data');
        $this->assertSame('pricing', $pc['intent']);
        $this->assertSame('30 ر.س', $pc['rows'][1]['v']);

        $st = $this->postJson(self::API.'/ask', ['text' => 'السلام عليكم وش وضعي؟'])->assertOk()->json('data');
        $this->assertSame('status', $st['intent']);

        $wd = $this->postJson(self::API.'/ask', ['text' => 'ليش نقصت المبيعات اليوم'])->assertOk()->json('data');
        $this->assertSame('why_drop', $wd['intent']);
        $this->assertStringContainsString('نقصت', $wd['title']);

        $h = $this->postJson(self::API.'/ask', ['text' => 'فحص المحل'])->assertOk()->json('data');
        $this->assertSame('health', $h['intent']);
        $this->assertIsInt($h['progress']);
    }

    public function test_customers_branches_and_receipts_drill_stay_in_my_store(): void
    {
        DB::table('cashier_loyalty_members')->insert([
            ['store_id' => $this->mine->id, 'phone' => '966500000001', 'name' => 'أبو سعد', 'visits' => 6, 'total_spent' => 400, 'last_visit_at' => now()->subDays(30), 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $this->other->id, 'phone' => '966500000002', 'name' => 'عميل الجيران', 'visits' => 9, 'total_spent' => 900, 'last_visit_at' => now()->subDays(40), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $c = $this->postJson(self::API.'/ask', ['text' => 'العملاء اللي غابوا'])->assertOk()->json('data');
        $this->assertSame('customers', $c['intent']);
        $json = json_encode($c, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('أبو سعد', $json);
        $this->assertStringNotContainsString('عميل الجيران', $json);

        $this->sale($this->mine, 20, [['name' => 'شاي', 'quantity' => 5, 'unit_price' => 4, 'total' => 20]]);
        $this->sale($this->other, 999, [['name' => 'شاي', 'quantity' => 1, 'unit_price' => 999, 'total' => 999]]);
        $d = $this->getJson(self::API.'/receipts?from='.now('Asia/Riyadh')->toDateString().'&to='.now('Asia/Riyadh')->toDateString())->assertOk()->json('data');
        $this->assertSame(1, $d['count']);
        $this->assertEquals(20, $d['total']);

        $b = $this->postJson(self::API.'/ask', ['text' => 'قارن الفروع اليوم'])->assertOk()->json('data');
        $this->assertSame('branches', $b['intent']);
    }

    public function test_owner_eye_alerts_morning_brief_go_to_my_owner_once(): void
    {
        Queue::fake();
        DB::table('cashier_shifts')->insert([
            'store_id' => $this->mine->id, 'staff_name' => 'سعد', 'opening_cash' => 100, 'opened_at' => now()->subHours(8), 'closed_at' => now()->subMinutes(5),
            'expected_cash' => 1200, 'counted_cash' => 1150, 'summary' => json_encode(['difference' => -50]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cashier_bills')->insert([
            'store_id' => $this->mine->id, 'kind' => 'purchase', 'category' => 'raw', 'supplier_name' => 'مورد', 'invoice_at' => now()->utc(), 'total' => 850, 'vat_amount' => 0,
            'method' => 'cash', 'captured_via' => 'gallery', 'qr_read' => false, 'photo_path' => 'x.jpg', 'created_by_staff_id' => 7, 'created_by_name' => 'المحاسب',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(2, ZadAiWatch::scan());
        $this->assertSame(0, ZadAiWatch::scan()); // once only
        $campaigns = NotificationCampaign::query()->get();
        $this->assertCount(2, $campaigns);
        $ownerIds = ZadAiWatch::ownerUserIds($this->mine);
        foreach ($campaigns as $cmp) {
            $this->assertSame('transactional', $cmp->type);
            $this->assertSame($ownerIds, array_map('intval', $cmp->audience_ids));
            $this->assertSame('zad_ai', $cmp->data['source']);
        }
        $this->assertStringContainsString('سعد', $campaigns->first()->title);
        Queue::assertPushed(PrepareNotificationCampaignJob::class, 2);

        // Alerts off for the store: nothing more is sent.
        $this->putJson(self::API.'/settings', ['alerts_enabled' => false])->assertOk();
        DB::table('cashier_shifts')->insert(['store_id' => $this->mine->id, 'staff_name' => 'نوف', 'opening_cash' => 0, 'opened_at' => now()->subHours(2),
            'closed_at' => now(), 'summary' => json_encode(['difference' => 0]), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0, ZadAiWatch::scan());

        $this->sale($this->mine, 300, [['name' => 'كبسة', 'quantity' => 10, 'unit_price' => 30, 'total' => 300]], now()->subDay());
        $this->assertSame(1, ZadAiWatch::morning());
        $this->assertSame(0, ZadAiWatch::morning());
        $a = $this->postJson(self::API.'/ask', ['text' => 'عين المالك'])->assertOk()->json('data');
        $this->assertSame('alerts', $a['intent']);
        $this->assertCount(3, $a['rows']);
    }

    public function test_library_ramadan_offer_isolation_and_expiry_reminder(): void
    {
        $this->assertGreaterThanOrEqual(300, \App\Services\App\ZadAi\ZadAiFoodLibrary::count());
        $this->assertTrue(\App\Services\App\ZadAi\ZadAiFoodLibrary::inSeason(['ramadan'], Carbon::parse('2027-02-20')));
        $this->assertFalse(\App\Services\App\ZadAi\ZadAiFoodLibrary::inSeason(['ramadan'], Carbon::parse('2027-06-20')));
        $a = $this->postJson(self::API.'/ask', ['text' => 'افكر اضيف شريك حجازي'])->assertOk()->json('data');
        $this->assertSame('food_advice', $a['intent']);
        $this->assertStringContainsString('الشريك', $a['title']);

        // A product of another store can never be put on my screens.
        $theirs = $this->product($this->other, 'منتج الجيران', 20);
        $this->postJson(self::API.'/offer', ['product_id' => $theirs->id, 'percent' => 20])->assertNotFound();

        Queue::fake();
        $this->sale($this->mine, 40, [['name' => 'شاي', 'quantity' => 10, 'unit_price' => 4, 'total' => 40]]);
        $this->postJson(self::API.'/ask', ['text' => 'مبيعات اليوم'])->assertOk();
        DB::table('zad_ai_messages')->update(['created_at' => now()->subHours(23)->subMinutes(20)]);
        $this->assertSame(1, ZadAiWatch::chatExpiry());
        $this->assertSame(0, ZadAiWatch::chatExpiry());
    }
}
