<?php

namespace Tests\Feature\Api;

use App\Models\DigitalEmployee;
use App\Models\InAppNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\Company\CompanyBrain;
use App\Services\Company\CompanyNewsReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyBrainTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $owner;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-29 15:00', 'Asia/Riyadh'));
        $family = ProductiveFamily::create(['code' => 'CB1', 'owner_name' => 'Family', 'phone' => '0500000001', 'status' => 'active']);
        $this->store = Store::create(['productive_family_id' => $family->id, 'name_ar' => 'مطبخ أم سارة', 'slug' => 'company', 'status' => 'active', 'is_open' => true]);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        Sanctum::actingAs($this->owner);
    }

    private function on(): void
    {
        DB::table('company_settings')->update(['enabled' => true, 'morning_report' => true]);
    }

    private function order(float $subtotal, string $status, string $payment = Order::PAYMENT_PAID, int $hoursAgo = 1, string $item = 'كبسة'): Order
    {
        $order = Order::create(['number' => 'CB-'.(++$this->seq), 'store_id' => $this->store->id, 'guest_session_id' => 'g'.$this->seq, 'contact_phone' => '0555555555',
            'status' => $status, 'payment_status' => $payment, 'subtotal' => $subtotal, 'delivery_fee' => 15, 'discount' => 0, 'tax' => 0, 'total' => $subtotal + 15]);
        OrderItem::create(['order_id' => $order->id, 'product_name' => $item, 'quantity' => 2, 'unit_price' => $subtotal / 2, 'total' => $subtotal]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subHours($hoursAgo), 'ready_at' => $status === Order::STATUS_READY ? now()->subMinutes(20) : null]);

        return $order;
    }

    private function ask(string $question, array $more = []): array
    {
        return $this->postJson('/api/admin/company/ask', ['question' => $question, ...$more])->assertOk()->json('data');
    }

    public function test_it_is_off_at_first_and_for_the_owner_only(): void
    {
        $this->getJson('/api/admin/company/brief?page=orders')->assertOk()->assertJsonPath('data.enabled', false);
        $this->postJson('/api/admin/company/ask', ['question' => 'كم الطلبات اليوم؟'])->assertUnprocessable();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/company')->assertForbidden();
        $this->postJson('/api/admin/company/ask', ['question' => 'كم المبيعات؟'])->assertForbidden();
    }

    public function test_numbers_are_the_platforms_own_and_unpaid_or_cancelled_are_apart(): void
    {
        $this->on();
        $this->order(100, Order::STATUS_DELIVERED);
        $this->order(50, Order::STATUS_DELIVERED, item: 'سمبوسة');
        $this->order(70, Order::STATUS_CANCELLED);
        $this->order(500, Order::STATUS_PENDING, Order::PAYMENT_UNPAID);
        $this->order(200, Order::STATUS_DELIVERED, hoursAgo: 24);

        $today = $this->ask('كم المبيعات اليوم؟');
        $this->assertStringContainsString('180 ريال من طلبين', $today['text']);
        $yesterday = $this->ask('وأمس؟', ['previous' => $today['asked']]);
        $this->assertStringContainsString('215 ريال من طلب واحد', $yesterday['text']);
        $this->assertStringContainsString('1 من 3', $this->ask('كم الملغي اليوم؟')['text']);
        $this->assertStringContainsString('كبسة', $this->ask('ايش اكتر صنف ينباع هالاسبوع')['text']);
        $this->assertStringContainsString('ما أقدر أعطيك ربح دقيق', $this->ask('كم ربحت هالأسبوع؟')['text']);
    }

    #[DataProvider('questions')]
    public function test_it_understands_everyday_questions(string $question, ?string $asked): void
    {
        $this->on();
        $this->assertSame($asked, $this->ask($question)['asked']);
    }

    public static function questions(): array
    {
        return [['كم الطلبت المتاخره', 'late'], ['فيه طلب بدون مندوب؟', 'nodriver'], ['وش المخاطر؟', 'risk'], ['السلام عليكم، وش وضعنا اليوم؟', 'summary'],
            ['كيف الكوبونات هالأسبوع؟', 'coupons'], ['كيف المسوّقين؟', 'marketers'], ['كم دفع ما اكتمل هالأسبوع؟', 'unpaid'], ['مين أنشط الأسر هالأسبوع؟', 'stores'],
            ['كيف المناديب اليوم؟', 'drivers'], ['كيف الدعم؟', 'support'], ['وش الفرص؟', 'leads'], ['كم طلب سحب ينتظرني؟', 'payouts'],
            ['مين فاز في المباراة؟', null], ['احذف الطلب 1330', null]];
    }

    public function test_an_order_to_act_is_refused_and_the_unknown_is_not_guessed(): void
    {
        $this->on();
        $order = $this->order(100, Order::STATUS_DELIVERED);
        $this->assertStringContainsString('ما أنفّذ', $this->ask('احذف الطلب '.$order->number)['text']);
        $this->assertStringContainsString('ما أبغى أخمّن', $this->ask('مين فاز في المباراة؟')['text']);
        $this->assertNotNull($order->fresh());
    }

    public function test_what_needs_him_is_recorded_once_and_closes_by_itself(): void
    {
        $this->on();
        $waiting = $this->order(100, Order::STATUS_PENDING);
        $this->order(60, Order::STATUS_READY);
        $this->getJson('/api/admin/company')->assertOk();
        $data = $this->getJson('/api/admin/company')->assertOk()->json('data');
        $this->assertCount(2, $data['findings']);
        $this->assertStringContainsString('ما ردت عليها الأسرة', $data['findings'][0]['title'].$data['findings'][1]['title']);

        $employee = DigitalEmployee::create(['code' => 'E1', 'name_ar' => 'سعد', 'job_title_ar' => 'مشرف طلبات', 'status' => 'active', 'owner_id' => $this->owner->id]);
        $late = DB::table('company_findings')->where('key', 'like', 'late:%')->first();
        $this->patchJson("/api/admin/company/findings/{$late->id}", ['status' => 'approved', 'employee_id' => $employee->id, 'useful' => true])->assertOk();
        $this->patchJson("/api/admin/company/findings/{$late->id}", ['status' => 'approved', 'employee_id' => $employee->id])->assertOk();
        $this->assertSame(1, $employee->tasks()->count());

        DB::table('orders')->where('status', Order::STATUS_READY)->update(['status' => Order::STATUS_DELIVERED]);
        $this->getJson('/api/admin/company')->assertOk();
        $this->assertSame('done', DB::table('company_findings')->where('key', 'like', 'driver:%')->value('status'));
        // His decision stays his, even while the order still waits.
        $this->assertSame('approved', DB::table('company_findings')->where('id', $late->id)->value('status'));
        $this->assertSame(Order::STATUS_PENDING, $waiting->fresh()->status);
    }

    public function test_small_numbers_raise_no_percentage_alarm(): void
    {
        $this->on();
        $this->order(100, Order::STATUS_DELIVERED);
        $this->order(100, Order::STATUS_CANCELLED);
        $this->assertSame([], $this->getJson('/api/admin/company')->json('data.findings'));
    }

    public function test_an_employee_answers_in_the_group_at_once(): void
    {
        $employee = DigitalEmployee::create(['code' => 'E2', 'name_ar' => 'زياد', 'job_title_ar' => 'المدير العام', 'status' => 'active', 'owner_id' => $this->owner->id]);
        $send = fn (string $body, array $more = []) => $this->postJson('/api/digital-workgroup/messages', ['channel' => 'general', 'kind' => 'message', 'body' => $body, ...$more])->assertCreated();
        $send('كيف الوضع؟');
        $this->assertSame(1, DB::table('digital_workgroup_messages')->count()); // off: only his message
        $this->on();
        $this->order(100, Order::STATUS_DELIVERED);
        $send('كيف وضعنا اليوم؟', ['employee_id' => $employee->id]);
        $reply = DB::table('digital_workgroup_messages')->orderByDesc('id')->first();
        $this->assertSame(['digital', 'زياد'], [$reply->kind, $reply->author]);
        $this->assertStringContainsString('115 ريال', $reply->body);
        $send('خطاب', ['kind' => 'letter', 'subject' => 'تنبيه']);
        $this->assertSame('letter', DB::table('digital_workgroup_messages')->orderByDesc('id')->value('kind'));
    }

    public function test_shops_need_a_phone_and_are_not_repeated(): void
    {
        $lead = ['kind' => 'partner', 'name' => 'مقهى', 'phone' => '+966 53 332 8701', 'reason' => 'يدعم المحلي'];
        $this->postJson('/api/admin/company/leads', ['leads' => [$lead]])->assertCreated();
        $this->postJson('/api/admin/company/leads', ['leads' => [[...$lead, 'phone' => '0533328701']]])->assertCreated();
        $this->assertSame(['0533328701'], DB::table('company_leads')->pluck('phone')->all());
        $this->postJson('/api/admin/company/leads', ['leads' => [[...$lead, 'phone' => '123']]])->assertUnprocessable();
        $this->postJson('/api/admin/company/leads', ['leads' => [['kind' => 'partner', 'name' => 'x', 'reason' => 'y']]])->assertUnprocessable();
        $id = DB::table('company_leads')->value('id');
        $this->patchJson("/api/admin/company/leads/{$id}", ['status' => 'contacted', 'phone_state' => 'answered'])->assertOk();
        $this->assertNotNull(DB::table('company_leads')->value('contacted_at'));
    }

    public function test_the_researcher_reads_only_google_alerts(): void
    {
        $this->on();
        foreach (['http://127.0.0.1/x', 'https://www.google.com.evil.com/alerts/feeds/1/2', 'https://example.com/feed'] as $bad) {
            $this->patchJson('/api/admin/company', ['feeds' => [$bad]])->assertUnprocessable();
        }
        $url = 'https://www.google.com/alerts/feeds/123/456';
        $this->patchJson('/api/admin/company', ['feeds' => [$url]])->assertOk();
        Http::fake([$url => Http::response('<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>Google Alert - أسر منتجة</title><entry>'
            .'<title type="html">دعم &lt;b&gt;الأسر&lt;/b&gt;</title><link href="https://www.google.com/url?rct=j&amp;url=https://news.example.sa/a&amp;ct=ga"/><published>2026-12-28T08:00:00Z</published></entry>'
            .'<entry><title>bad</title><link href="javascript:alert(1)"/></entry></feed>')]);
        $this->postJson('/api/admin/company/news/read')->assertOk();
        $this->postJson('/api/admin/company/news/read')->assertOk();
        $rows = DB::table('company_news')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(['دعم الأسر', 'https://news.example.sa/a'], [$rows[0]->title, $rows[0]->url]);
        $this->assertSame(0, app(CompanyNewsReader::class)->store('not xml'));
    }

    public function test_one_morning_report_a_day(): void
    {
        $this->artisan('company:morning')->assertSuccessful();
        $this->assertSame(0, InAppNotification::query()->count());
        $this->on();
        $this->order(200, Order::STATUS_DELIVERED, hoursAgo: 24);
        $this->artisan('company:morning')->assertSuccessful();
        $this->artisan('company:morning')->assertSuccessful();
        $this->assertSame(1, InAppNotification::query()->count());
        $this->assertStringContainsString('أمس: طلب واحد مدفوع، بقيمة 215 ريال', DB::table('digital_workgroup_messages')->value('body'));
        $this->assertNotEmpty(app(CompanyBrain::class)->morning());
    }
}
