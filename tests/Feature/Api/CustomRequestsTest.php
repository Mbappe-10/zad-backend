<?php

namespace Tests\Feature\Api;

use App\Models\AppGuestSession;
use App\Models\AppProfile;
use App\Models\CustomRequest;
use App\Models\Order;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\GuestSessionAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «على كيفك»: request → families → price cards & counters → accept by id → normal unpaid order. */
class CustomRequestsTest extends TestCase
{
    use RefreshDatabase;

    private array $headers = [];

    private string $guestId = '';

    /** @return array{0: Store, 1: User} */
    private function family(string $code, float $lat, float $lng): array
    {
        $family = ProductiveFamily::query()->create(['code' => 'KEF-'.$code, 'owner_name' => $code, 'phone' => '055'.str_pad((string) (crc32($code) % 10000000), 7, '0', STR_PAD_LEFT), 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'مطبخ '.$code, 'slug' => 'kef-'.strtolower($code),
            'status' => 'active', 'is_open' => true, 'pickup_address' => 'مكة', 'pickup_latitude' => $lat, 'pickup_longitude' => $lng]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);

        return [$store, $user];
    }

    private function asGuest(string $device = 'kef-device'): void
    {
        auth()->forgetGuards();
        $guest = AppGuestSession::query()->create(['device_id' => $device, 'last_seen_at' => now()]);
        [$token] = app(GuestSessionAuthenticator::class)->issue($guest);
        $this->guestId = (string) $guest->id;
        $this->headers = ['X-Guest-Session' => (string) $guest->id, GuestSessionAuthenticator::HEADER => $token, 'X-Device-ID' => $device];
    }

    private function request(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->headers)->post('/api/v1/app/custom-requests', array_replace([
            'description' => 'كيكة عيد ميلاد بالفستق تكفي 12 شخص، كلمني على 0551234567 واتساب',
            'delivery_at' => now()->addHours(5)->toIso8601String(),
            'budget_min' => 150,
            'budget_max' => 200,
            'contact_phone' => '0559998877',
            'latitude' => 21.4225,
            'longitude' => 39.8262,
            'address' => ['label' => 'العزيزية'],
        ], $overrides), ['Accept' => 'application/json']);
    }

    public function test_the_whole_deal_from_request_to_an_unpaid_order(): void
    {
        [$near, $nearUser] = $this->family('NEAR', 21.4300, 39.8300);
        [$second] = $this->family('SECOND', 21.4400, 39.8400);
        $this->family('FAR', 24.7136, 46.6753); // Riyadh: outside the radius

        $this->asGuest();
        $created = $this->request()->assertCreated();
        $id = $created->json('data.id');
        $this->assertCount(2, $created->json('data.threads'));
        $this->assertStringNotContainsString('0551234567', $created->json('data.description'));
        $this->assertStringNotContainsString('واتساب', $created->json('data.description'));

        // The family sees it (without the customer's phone) and sends a price card.
        Sanctum::actingAs($nearUser);
        $this->getJson('/api/v1/app/family/custom-requests')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.contact_phone');
        $first = $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 190, 'note' => 'ثلاث طبقات'])->assertOk()->json('data.offer.id');

        // The customer counters; the family answers with a new card; the old one stops counting.
        $this->asGuestAgain();
        $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/threads/{$near->id}/counter", ['amount' => 160])->assertCreated();
        Sanctum::actingAs($nearUser);
        $second_offer = $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 170])->assertOk()->json('data.offer.id');
        $this->assertNotSame($first, $second_offer);

        $this->asGuestAgain();
        $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$first}/accept")->assertUnprocessable();
        $thread = collect($this->withHeaders($this->headers)->getJson("/api/v1/app/custom-requests/{$id}")->assertOk()->json('data.threads'))->firstWhere('store_id', $near->id);
        $this->assertSame(170.0, (float) $thread['offer']['price']);
        $this->assertIsNumeric($thread['delivery_fee']); // 0 in tests: no delivery pricing rules are seeded

        $accepted = $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$second_offer}/accept")->assertOk();
        $orderId = $accepted->json('data.id');
        $order = Order::query()->with(['items', 'schedule'])->findOrFail($orderId);
        $this->assertSame(Order::PAYMENT_UNPAID, $order->payment_status);
        $this->assertSame($near->id, $order->store_id);
        $this->assertSame(170.0, (float) $order->subtotal);
        $this->assertSame(round(170 + (float) $order->delivery_fee, 2), (float) $order->total);
        $this->assertNull($order->items->first()->product_id);
        $this->assertSame('confirmed', $order->schedule->family_status);
        $this->assertSame($id, (int) $order->custom_request_id);
        $this->assertSame((float) $order->total, (float) $accepted->json('amount_due'));

        // A retry returns the same order; the other family's thread is closed.
        $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$second_offer}/accept")->assertOk()->assertJsonPath('data.id', $orderId);
        $this->assertSame('agreed', CustomRequest::query()->findOrFail($id)->status);
        $this->assertDatabaseHas('custom_request_stores', ['custom_request_id' => $id, 'store_id' => $second->id, 'status' => 'lost']);

        // Once paid, the request reads as paid and the family is told.
        $order->forceFill(['payment_status' => Order::PAYMENT_PAID])->save();
        $this->withHeaders($this->headers)->getJson("/api/v1/app/custom-requests/{$id}")->assertOk()->assertJsonPath('data.status', 'paid');
    }

    public function test_chat_hides_phone_numbers_and_links_and_other_guests_cannot_read(): void
    {
        [$store, $user] = $this->family('CHAT', 21.4300, 39.8300);
        $this->asGuest();
        $id = $this->request()->assertCreated()->json('data.id');
        $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/threads/{$store->id}/messages", ['body' => 'رقمي ٠٥٥١٢٣٤٥٦٧ أو wa.me/966551234567'])->assertCreated();

        Sanctum::actingAs($user);
        $messages = $this->getJson("/api/v1/app/family/custom-requests/{$id}")->assertOk()->json('messages');
        $text = collect($messages)->pluck('body')->implode(' ');
        $this->assertStringNotContainsString('٠٥٥١٢٣٤٥٦٧', $text);
        $this->assertStringNotContainsString('wa.me', $text);

        $this->asGuest('other-device');
        $this->withHeaders($this->headers)->getJson("/api/v1/app/custom-requests/{$id}")->assertNotFound();
    }

    public function test_rules_lead_time_budget_and_family_settings(): void
    {
        [$store, $user] = $this->family('RULES', 21.4300, 39.8300);
        $this->asGuest();
        $this->request(['delivery_at' => now()->addMinutes(40)->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors(['delivery_at']);
        $this->request(['budget_min' => 200, 'budget_max' => 100])->assertUnprocessable()->assertJsonValidationErrors(['budget_min']);

        Sanctum::actingAs($user);
        $this->patchJson('/api/v1/app/family/custom-requests/settings', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->asGuest('rules-2');
        $this->request()->assertUnprocessable()->assertJsonValidationErrors(['request']);
        $this->request(['store_id' => $store->id])->assertUnprocessable();
    }

    public function test_a_store_page_request_goes_to_that_family_only_and_it_can_decline(): void
    {
        [$store, $user] = $this->family('ONE', 21.4300, 39.8300);
        $this->family('OTHER', 21.4310, 39.8310);
        $this->asGuest();
        $created = $this->request(['store_id' => $store->id])->assertCreated();
        $this->assertCount(1, $created->json('data.threads'));
        $id = $created->json('data.id');

        Sanctum::actingAs($user);
        $this->postJson("/api/v1/app/family/custom-requests/{$id}/decline", ['reason' => 'ما عندي غاز اليوم'])->assertOk()->assertJsonPath('data.my_status', 'declined');
        $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 100])->assertUnprocessable();
    }

    public function test_customer_audio_never_reaches_a_family_and_spoken_numbers_are_hidden(): void
    {
        Storage::fake('public');
        [$store] = $this->family('VOICE', 21.4300, 39.8300);
        $this->asGuest();
        $audio = fn () => UploadedFile::fake()->create('voice.webm', 80, 'audio/webm');
        $this->request(['voice' => $audio()])->assertUnprocessable()->assertJsonValidationErrors(['voice']);

        $created = $this->request(['description' => 'أبي كبسة تكفي 12 شخص رقمي صفر خمسة خمسة واحد اثنين ثلاثة أربعة خمسة ستة سبعة وبدون بصل'])->assertCreated();
        $this->assertSame('أبي كبسة تكفي 12 شخص رقمي •••••• وبدون بصل', $created->json('data.description'));

        $id = $created->json('data.id');
        $this->withHeaders($this->headers)->post("/api/v1/app/custom-requests/{$id}/threads/{$store->id}/messages", ['voice' => $audio(), 'voice_seconds' => 5], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['voice']);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_mask_hides_phone_numbers_and_keeps_quantities_prices_and_dates(): void
    {
        $mask = fn (string $t): string => app(\App\Services\App\CustomRequestService::class)->mask($t);
        foreach (['0 5 5 1 2 3 4 5 6 7', '055.123.4567', '055 صفر خمسة 1234', 'صفر خمسة وخمسين مية وثلاثة وعشرين أربعة وخمسين'] as $phone) {
            $this->assertSame('كلمني ••••••', trim($mask('كلمني '.$phone)), $phone);
        }
        foreach (['كيكة لـ 25 شخص يوم 25/12 الساعة 8:30', 'من 150.00 إلى 200.00 ريال', 'خمسة صحون كبسة وثلاثة سلطات وعشرة خبز', 'أربعين حبة ورق عنب'] as $fine) {
            $this->assertSame($fine, $mask($fine));
        }
    }

    public function test_the_admin_sees_the_timeline_adds_and_replaces_families_and_changes_settings(): void
    {
        [$first, $firstUser] = $this->family('ADM1', 21.4300, 39.8300);
        [$second, $secondUser] = $this->family('ADM2', 24.7136, 46.6753); // far: not invited automatically
        $this->asGuest();
        $id = $this->request()->assertCreated()->json('data.id');
        $admin = User::factory()->create(['is_platform_owner' => true]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/custom-requests')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('stats.open', 1);
        $this->postJson("/api/admin/custom-requests/{$id}/stores", ['store_id' => $second->id])->assertUnprocessable();
        $this->postJson("/api/admin/custom-requests/{$id}/stores", ['store_id' => $second->id, 'reason' => 'أسرة مختصة بالكيك'])
            ->assertOk()->assertJsonCount(2, 'data.participants');

        Sanctum::actingAs($firstUser);
        $offer = $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 150])->assertOk()->json('data.offer.id');
        $this->asGuestAgain();
        $orderId = $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$offer}/accept")->assertOk()->json('data.id');
        Order::query()->whereKey($orderId)->update(['payment_status' => Order::PAYMENT_PAID]);

        // The first family has no gas: the admin moves the paid order to the second at the same price.
        Sanctum::actingAs($admin);
        $shown = $this->postJson("/api/admin/custom-requests/{$id}/replace-store", ['store_id' => $second->id, 'reason' => 'ما عندها غاز'])->assertOk();
        $order = Order::query()->findOrFail($orderId);
        $this->assertSame($second->id, $order->store_id);
        $this->assertSame(150.0, (float) $order->subtotal);
        $this->assertSame('paid', $shown->json('data.status'));

        // The new family sees the whole conversation, including the accepted price card.
        Sanctum::actingAs($secondUser);
        $kinds = collect($this->getJson("/api/v1/app/family/custom-requests/{$id}")->assertOk()->json('messages'))->pluck('kind');
        $this->assertTrue($kinds->contains('offer'));
        $this->assertTrue($kinds->contains('invoice'));

        Sanctum::actingAs($admin);
        $this->patchJson('/api/admin/custom-requests/settings', ['radius_km' => 25, 'max_families' => 3])->assertOk()->assertJsonPath('data.radius_km', 25);
        $this->getJson("/api/admin/custom-requests/{$id}")->assertOk()->assertJsonPath('data.order.store_id', $second->id);
    }

    public function test_replacing_the_family_with_a_new_price_and_an_outside_courier(): void
    {
        [$first, $firstUser] = $this->family('PR1', 21.4300, 39.8300);
        [$second] = $this->family('PR2', 21.4302, 39.8302);
        [$third] = $this->family('PR3', 21.4304, 39.8304);
        $this->asGuest();
        $id = $this->request()->assertCreated()->json('data.id');
        $admin = User::factory()->create(['is_platform_owner' => true]);

        Sanctum::actingAs($firstUser);
        $offer = $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 150])->assertOk()->json('data.offer.id');
        $this->asGuestAgain();
        $orderId = $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$offer}/accept")->assertOk()->json('data.id');
        $fee = (float) Order::query()->findOrFail($orderId)->delivery_fee;

        // Not paid yet: the new family's price becomes what the customer pays.
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/custom-requests/{$id}/replace-store", ['store_id' => $second->id, 'reason' => 'اعتذرت', 'new_price' => 170])->assertOk()
            ->assertJsonPath('data.price_adjustments.0.type', 'reprice');
        $order = Order::query()->findOrFail($orderId);
        $this->assertSame(170.0, (float) $order->subtotal);
        $this->assertSame(round(170 + $fee, 2), (float) $order->total);

        // Paid, and the next family is cheaper: the difference is a refund the admin confirms.
        Order::query()->whereKey($orderId)->update(['payment_status' => Order::PAYMENT_PAID]);
        $shown = $this->postJson("/api/admin/custom-requests/{$id}/replace-store", ['store_id' => $third->id, 'reason' => 'ما عندها وقت', 'new_price' => 140])->assertOk();
        $this->assertSame('refund', $shown->json('data.price_adjustments.1.type'));
        $this->assertEquals(30, $shown->json('data.price_adjustments.1.amount'));
        $this->assertSame('pending', $shown->json('data.price_adjustments.1.status'));
        $this->assertSame(170.0, (float) Order::query()->findOrFail($orderId)->subtotal); // a paid invoice is never rewritten
        $this->postJson("/api/admin/custom-requests/{$id}/adjustments/1/done", ['note' => 'من لوحة ميسر'])->assertOk()
            ->assertJsonPath('data.price_adjustments.1.status', 'done');
        $this->postJson("/api/admin/custom-requests/{$id}/adjustments/1/done")->assertStatus(422);

        // No Zad driver: an outside courier the customer can see.
        $this->postJson("/api/admin/custom-requests/{$id}/external-driver", ['name' => 'أبو فهد', 'phone' => '0551234567', 'fee' => 25])->assertOk()
            ->assertJsonPath('data.external_driver.name', 'أبو فهد');
        $this->asGuestAgain();
        $this->withHeaders($this->headers)->getJson("/api/v1/app/custom-requests/{$id}")->assertOk()
            ->assertJsonPath('data.external_driver.phone', '0551234567')
            ->assertJsonPath('data.refund_due.0.status', 'done');
    }

    /** Re-authenticates the same guest after acting as a family user. */
    private function asGuestAgain(): void
    {
        auth()->forgetGuards();
        $this->app['auth']->forgetGuards();
    }

    public function test_the_photo_reaches_the_family_and_the_admin_even_with_an_iphone_name(): void
    {
        Storage::fake('public');
        [, $user] = $this->family('PHOTO', 21.4300, 39.8300);
        $this->asGuest();
        $png = UploadedFile::fake()->image('idea.png', 40, 40);
        $created = $this->request(['image' => new UploadedFile($png->getPathname(), 'IMG_6057.heic', 'image/png', null, true)])->assertCreated();
        $url = $created->json('data.image_url');
        $this->assertStringEndsWith('.png', $url);

        Sanctum::actingAs($user);
        $id = $created->json('data.id');
        $this->getJson('/api/v1/app/family/custom-requests')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.image_url', $url);
    }

    public function test_photo_voice_and_chat_are_deleted_after_delivery_and_the_deal_stays(): void
    {
        Storage::fake('public');
        [$store, $user] = $this->family('PURGE', 21.4300, 39.8300);
        $this->asGuest();
        $id = $this->request([
            'image' => UploadedFile::fake()->image('idea.jpg', 40, 40),
        ])->assertCreated()->json('data.id');
        // A voice note recorded before customers' speech became text.
        Storage::disk('public')->put('custom-voice/2026-12/0b0f8a52-7d3c-4c55-9d53-0f4f2f0c9a11.webm', 'old');
        CustomRequest::query()->findOrFail($id)->forceFill(['voice_url' => Storage::disk('public')->url('custom-voice/2026-12/0b0f8a52-7d3c-4c55-9d53-0f4f2f0c9a11.webm'), 'voice_seconds' => 5])->save();
        $this->withHeaders($this->headers)->post("/api/v1/app/custom-requests/{$id}/threads/{$store->id}/messages", ['body' => 'بدون مكسرات'], ['Accept' => 'application/json'])->assertSuccessful();
        Sanctum::actingAs($user);
        $offer = $this->postJson("/api/v1/app/family/custom-requests/{$id}/offer", ['price' => 170])->assertOk()->json('data.offer.id');
        $this->asGuestAgain();
        $this->withHeaders($this->headers)->postJson("/api/v1/app/custom-requests/{$id}/offers/{$offer}/accept")->assertSuccessful();
        $this->assertCount(2, Storage::disk('public')->allFiles());

        // Paid and still on its way: nothing goes, however old it is.
        $order = CustomRequest::query()->findOrFail($id)->order;
        $order->forceFill(['payment_status' => Order::PAYMENT_PAID, 'status' => Order::STATUS_PREPARING])->save();
        $this->travel(30)->days();
        $this->artisan('custom-requests:purge-expired')->assertSuccessful();
        $this->assertCount(2, Storage::disk('public')->allFiles());

        // Delivered: kept for the retention days, then the files and the chat go.
        $order->refresh()->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()])->save();
        $this->travel(2)->days();
        $this->artisan('custom-requests:purge-expired')->assertSuccessful();
        $this->assertCount(2, Storage::disk('public')->allFiles());
        $this->travel(10)->days();
        $this->artisan('custom-requests:purge-expired')->assertSuccessful();

        $this->assertSame([], Storage::disk('public')->allFiles());
        $request = CustomRequest::query()->findOrFail($id);
        $this->assertNull($request->image_url);
        $this->assertNull($request->voice_url);
        $kinds = $request->messages()->pluck('kind');
        $this->assertFalse($kinds->contains('text'));
        $this->assertTrue($kinds->contains('offer'));
        $this->assertSame(170.0, (float) $request->offers()->firstOrFail()->price);
        $this->assertSame(170.0, (float) $order->refresh()->subtotal);
    }
}
