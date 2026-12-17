<?php

namespace Tests\Feature\Api;

use App\Models\BusinessPresentation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessPresentationsTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $u = User::factory()->create();
        $u->is_platform_owner = true;
        $u->save();

        return $u;
    }

    private function create(string $purpose, array $extra = []): array
    {
        return $this->postJson('/api/admin/business-presentations', ['purpose' => $purpose, 'recipient_name' => 'مستلم'] + $extra)
            ->assertCreated()->json('data');
    }

    private function path(string $url): string
    {
        return parse_url($url, PHP_URL_PATH);
    }

    public function test_owner_full_journey_and_links_are_bound_to_one_deck(): void
    {
        Sanctum::actingAs($this->owner());

        $this->getJson('/api/admin/business-presentations/decks/investor')->assertOk()
            ->assertJsonPath('html', fn ($h) => str_contains($h, 'عرض المستثمرين'));

        $partner = $this->create('partnership', ['organization' => 'نكهة شوكولاتة', 'internal_note' => 'سري جدا']);
        $investor = $this->create('investment');
        $this->assertSame('active', $partner['status']);
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/p/', $partner['url']);
        $this->assertNotSame($partner['url'], $investor['url']);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, strtotime($partner['expires_at']), 5);

        auth()->forgetGuards();
        $res = $this->get($this->path($partner['url']))->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('زاد سينك للشركاء', $html);
        $this->assertStringNotContainsString('عرض المستثمرين', $html);
        $this->assertStringContainsString('نكهة شوكولاتة', $html, 'the shop name is on the gate and the watermark');
        $this->assertStringNotContainsString('سري جدا', $html);
        $this->assertStringContainsString('noindex', $res->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));

        // Guessing or altering the token never reaches another deck.
        $this->get('/p/'.str_repeat('a', 48))->assertStatus(410)->assertSee('انتهت صلاحية هذا الرابط', false);
        $this->get($this->path($partner['url']).'x')->assertStatus(410);
    }

    public function test_revoke_and_expiry_are_per_link(): void
    {
        Sanctum::actingAs($this->owner());
        $a = $this->create('cashier');
        $b = $this->create('cashier');
        $c = $this->create('investment', ['expires_in' => '24h']);

        $this->postJson('/api/admin/business-presentations/'.$a['id'].'/revoke')->assertOk()->assertJsonPath('data.status', 'revoked');
        BusinessPresentation::query()->whereKey($c['id'])->update(['expires_at' => now()->subMinute()]);

        $this->get($this->path($a['url']))->assertStatus(410);
        $this->get($this->path($c['url']))->assertStatus(410);
        $this->get($this->path($b['url']))->assertOk()->assertSee('كاشير زاد سينك', false);

        $this->getJson('/api/admin/business-presentations?status=active')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/business-presentations?status=revoked')->assertJsonPath('data.0.url', null);
    }

    public function test_non_owner_cannot_manage_or_preview(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/business-presentations')->assertForbidden();
        $this->getJson('/api/admin/business-presentations/decks/investor')->assertForbidden();
        $this->postJson('/api/admin/business-presentations', ['purpose' => 'investment', 'recipient_name' => 'x'])->assertForbidden();
        $this->assertSame(0, BusinessPresentation::query()->count());
    }

    public function test_decks_are_not_public_files(): void
    {
        $this->assertFileDoesNotExist(public_path('presentations/investor.html'));
        $this->get('/presentations/investor.html')->assertNotFound();
    }

    public function test_cashier_deck_names_its_shop_and_plays_real_menu_recordings(): void
    {
        Sanctum::actingAs($this->owner());
        $link = $this->create('cashier', ['organization' => 'VITA "كافيه" </script>']);
        $html = $this->get($this->path($link['url']))->assertOk()->getContent();

        $this->assertStringContainsString('كاشير زاد سينك برو', $html);
        $this->assertStringNotContainsString('__ZAD_RECIPIENT__', $html);
        $this->assertStringNotContainsString('</script>"', $html, 'the shop name is escaped inside the script');
        $this->assertStringContainsString('\\u003C\\/script\\u003E', $html);
        $this->assertStringContainsString(rtrim(config('app.url'), '/').'/presentations/media/sig_poster.mp4', $html);
        $this->assertStringNotContainsString('"presentations/cashier/', $html);

        // The dashboard preview has no name yet and still plays the same videos.
        $preview = $this->getJson('/api/admin/business-presentations/decks/cashier')->assertOk()->json('html');
        $this->assertStringContainsString('"__ZAD_RECIPIENT__"', $preview);
        $this->assertStringContainsString('/presentations/media/sig_night.mp4', $preview);

        $full = $this->get('/presentations/media/sig_book.mp4')->assertOk();
        $this->assertSame('video/mp4', $full->headers->get('Content-Type'));
        $part = $this->get('/presentations/media/sig_book.mp4', ['Range' => 'bytes=0-99']);
        $part->assertStatus(206);
        $this->assertSame('bytes', $part->headers->get('Accept-Ranges'));

        $this->get('/presentations/media/secret.mp4')->assertNotFound();
        $this->get('/presentations/media/..%2F..%2F.env')->assertNotFound();
    }

    public function test_a_link_opens_only_on_its_first_devices_and_the_owner_can_unlock_it(): void
    {
        Sanctum::actingAs($this->owner());
        $link = $this->create('partnership', ['organization' => 'بيت عبير', 'recipient_phone' => '+966 55 123 4567', 'device_limit' => 1]);
        $this->assertSame(1, $link['device_limit']);
        $this->assertSame('966551234567', $link['recipient_phone']);
        auth()->forgetGuards();
        $path = $this->path($link['url']);

        $first = $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) WhatsApp')->get($path)->assertOk();
        $this->assertStringContainsString('بيت عبير · 4567', $first->getContent());
        $device = collect($first->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'zpd_'));
        $this->assertNotNull($device);

        // Same browser again: still open. Another browser: locked, and counted.
        $this->withUnencryptedCookie($device->getName(), $device->getValue())->get($path)->assertOk();
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        $this->flushHeaders();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows) Chrome')->get($path)->assertStatus(403)->assertSee('مفتوح على جهاز آخر', false);

        // The pledge is kept once.
        $this->postJson('/api/v1/p/'.basename($path).'/ack')->assertOk();
        $this->postJson('/api/v1/p/'.str_repeat('0', 48).'/ack')->assertNotFound();

        Sanctum::actingAs($this->owner());
        $log = $this->getJson('/api/admin/business-presentations/'.$link['id'].'/views')->assertOk()->json('data');
        $this->assertSame(1, $log['link']['blocked_count']);
        $this->assertSame(1, $log['link']['devices_count']);
        $this->assertNotNull($log['link']['acknowledged_at']);
        $this->assertCount(3, $log['views']);
        $this->assertFalse($log['views'][0]['allowed']);
        $this->assertSame('ويندوز كروم', $log['views'][0]['agent']);

        // Unlock: the next device gets in; the log stays.
        $this->postJson('/api/admin/business-presentations/'.$link['id'].'/reset-devices')->assertOk()->assertJsonPath('data.devices_count', 0);
        auth()->forgetGuards();
        $this->get($path)->assertOk();
        $this->assertSame(4, \Illuminate\Support\Facades\DB::table('business_presentation_views')->count());
    }
}
