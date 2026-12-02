<?php

namespace Tests\Feature\Api;

use App\Mail\SubscriptionReceiptMail;
use App\Models\AppProfile;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SubscriptionReceiptEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_receipt_is_emailed_only_when_mail_is_set_up(): void
    {
        Storage::fake('r2_contracts');
        Storage::disk('r2_contracts')->put('receipts/r1.pdf', '%PDF-test');
        $family = ProductiveFamily::query()->create(['code' => 'PF-MAIL', 'owner_name' => 'سالم', 'phone' => '0551112222', 'email' => 'shop@example.com', 'status' => 'active']);
        Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'محل سالم', 'slug' => 'mail-shop', 'status' => 'cashier_only', 'is_open' => false]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        $purchase = FamilyStorePurchase::query()->forceCreate([
            'callback_token_hash' => hash('sha256', 'cb'),
            'productive_family_id' => $family->id, 'plan_code' => 'cashier_pro', 'amount_halalas' => 5980, 'duration_days' => 30,
            'currency' => 'SAR', 'mode' => 'sandbox', 'status' => 'paid', 'paid_at' => now(), 'expires_at' => now()->addHour(), 'receipt_number' => 'ZR-1',
            'receipt_snapshot' => ['x' => 1], 'receipt_pdf_path' => 'receipts/r1.pdf', 'receipt_pdf_sha256' => hash('sha256', '%PDF-test'),
        ]);
        Sanctum::actingAs($user);
        $url = "/api/v1/app/productive-family/storefront/purchases/{$purchase->id}/email-receipt";

        config(['mail.default' => 'log']);
        $this->postJson($url)->assertOk()->assertJsonPath('sent', false);

        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'zad@example.org']);
        $this->postJson($url)->assertOk()->assertJsonPath('sent', true)->assertJsonPath('email', 'shop@example.com');
        Mail::assertSent(SubscriptionReceiptMail::class, fn ($m) => $m->hasTo('shop@example.com'));

        Sanctum::actingAs(User::factory()->create());
        $this->postJson($url)->assertNotFound();
    }
}
