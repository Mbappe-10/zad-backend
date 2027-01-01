<?php

namespace Tests\Feature\Api;

use App\Models\FamilyCashierGrant;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierZadService;
use App\Services\App\SubscriptionReceiptMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManualCashierInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/cashier-zad/manual-invoices';

    private ProductiveFamily $family;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2_contracts');
        Http::preventStrayRequests();
        $this->family = ProductiveFamily::query()->create(['code' => 'PF-MAN1', 'owner_name' => 'صاحب المحل', 'phone' => '0551114444', 'status' => 'approved']);
        Store::query()->create(['productive_family_id' => $this->family->id, 'name_ar' => 'كافيه مثال', 'slug' => 'manual-store', 'status' => 'active', 'is_open' => true]);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        Sanctum::actingAs($this->owner);
    }

    private function body(array $extra = []): array
    {
        return array_replace(['productive_family_id' => $this->family->id, 'days' => 365, 'amount' => 600,
            'method' => 'transfer', 'request_id' => (string) Str::uuid()], $extra);
    }

    public function test_time_given_before_gets_an_invoice_without_more_days(): void
    {
        $grant = app(CashierZadService::class)->addTime($this->family->id, 365 * 86400, 'owner_grant', 'منحة');
        $this->postJson(self::URL, $this->body(['grant_id' => $grant->id, 'days' => 30]))->assertCreated()
            ->assertJsonPath('data.duration_days', 365);

        $this->assertSame(1, FamilyCashierGrant::query()->count());
        $fresh = $grant->fresh();
        $this->assertTrue($fresh->ends_at->equalTo($grant->ends_at));
        $purchase = FamilyStorePurchase::query()->sole();
        $this->assertSame($purchase->id, (int) $fresh->purchase_id);
        $this->assertSame('purchase', $fresh->source);
        $this->assertSame(60000, $purchase->amount_halalas);
        $this->assertSame('paid', $purchase->status);
        $this->assertSame($grant->fresh()->starts_at->toIso8601String(), $purchase->receipt_snapshot['starts_at']);

        $this->postJson(self::URL, $this->body(['grant_id' => $grant->id]))->assertStatus(422);
        $this->assertSame(1, FamilyStorePurchase::query()->count());
    }

    public function test_new_customer_gets_the_cashier_and_the_invoice_together(): void
    {
        $this->postJson(self::URL, $this->body())->assertCreated();
        $grant = FamilyCashierGrant::query()->sole();
        $this->assertSame(365, (int) round($grant->starts_at->diffInDays($grant->ends_at, true)));
        $this->assertNotNull(app(CashierZadService::class)->activeProGrant($this->family->id));
        $this->getJson('/api/admin/cashier-zad/subscribers')->assertOk()
            ->assertJsonPath('summary.revenue_month', 600)
            ->assertJsonPath('data.0.grants.0.invoice_number', FamilyStorePurchase::query()->sole()->receipt_number);
    }

    public function test_the_invoice_says_how_it_was_paid_and_never_moyasar(): void
    {
        $this->postJson(self::URL, $this->body(['method' => 'cash']))->assertCreated();
        $purchase = FamilyStorePurchase::query()->sole();
        $html = view('family-subscriptions.receipt', ['receipt' => $purchase->receipt_snapshot, 'fingerprint' => $purchase->receipt_hash, 'images' => [], 'verifyUrl' => 'https://example.test'])->render();
        $this->assertStringContainsString('نقداً', $html);
        $this->assertStringContainsString('600.00', $html);
        $this->assertStringNotContainsString('ميسر', $html);
        $this->assertNotNull($purchase->receipt_pdf_path);
        if (getenv('CI')) {
            @mkdir(base_path('ci-previews'), 0775, true);
            file_put_contents(base_path('ci-previews/manual-cashier-invoice.pdf'), app(\App\Services\App\FamilySubscriptionReceiptService::class)->pdf($purchase));
        }
    }

    public function test_the_owner_writes_the_day_he_was_paid_but_never_a_future_one(): void
    {
        $day = now('Asia/Riyadh')->subDays(3);
        $this->postJson(self::URL, $this->body(['paid_on' => now('Asia/Riyadh')->addDay()->toDateString()]))->assertStatus(422);
        $this->postJson(self::URL, $this->body(['paid_on' => $day->toDateString()]))->assertCreated();
        $purchase = FamilyStorePurchase::query()->sole();
        $this->assertSame($day->toDateString(), $purchase->paid_at->timezone('Asia/Riyadh')->toDateString());
        $html = view('family-subscriptions.receipt', ['receipt' => $purchase->receipt_snapshot, 'fingerprint' => $purchase->receipt_hash, 'images' => [], 'verifyUrl' => 'https://example.test'])->render();
        $this->assertStringContainsString('تاريخ السداد', $html);
        $this->assertStringContainsString($day->format('Y/m/d'), $html);
        $this->assertStringContainsString(now('Asia/Riyadh')->format('Y/m/d'), $html);
    }

    public function test_a_repeated_click_returns_the_same_invoice(): void
    {
        $body = $this->body();
        $first = $this->postJson(self::URL, $body)->assertCreated()->json('data.number');
        $this->assertSame($first, $this->postJson(self::URL, $body)->json('data.number'));
        $this->assertSame(1, FamilyStorePurchase::query()->count());
        $this->assertSame(1, FamilyCashierGrant::query()->count());
    }

    public function test_bad_requests_and_other_people_are_refused(): void
    {
        $other = ProductiveFamily::query()->create(['code' => 'PF-MAN2', 'owner_name' => 'ثاني', 'phone' => '0551115555', 'status' => 'approved']);
        $foreign = app(CashierZadService::class)->addTime($other->id, 86400, 'owner_grant', 'منحة');
        $trial = app(CashierZadService::class)->addTime($this->family->id, 86400, 'trial');
        $this->postJson(self::URL, $this->body(['grant_id' => $foreign->id]))->assertNotFound();
        $this->postJson(self::URL, $this->body(['grant_id' => $trial->id]))->assertStatus(422);
        $this->postJson(self::URL, $this->body(['amount' => 0]))->assertStatus(422);
        $this->postJson(self::URL, $this->body(['days' => null]))->assertStatus(422);
        $this->postJson(self::URL, $this->body(['method' => 'moyasar']))->assertStatus(422);
        Sanctum::actingAs(User::factory()->create());
        $this->assertContains($this->postJson(self::URL, $this->body())->status(), [401, 403]);
        $this->assertSame(0, FamilyStorePurchase::query()->count());
    }

    public function test_the_email_goes_to_the_shop_not_to_the_platform_owner(): void
    {
        $this->postJson(self::URL, $this->body())->assertCreated();
        $purchase = FamilyStorePurchase::query()->sole();
        $this->assertNull(app(SubscriptionReceiptMailer::class)->recipient($purchase));
        $this->family->forceFill(['email' => 'shop@example.test'])->save();
        $this->assertSame('shop@example.test', app(SubscriptionReceiptMailer::class)->recipient($purchase));
    }
}
