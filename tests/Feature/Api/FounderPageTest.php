<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyStoreGrant;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FamilyStorefrontService;
use App\Services\App\FeatureRollout;
use App\Services\App\FounderPageService;
use App\Support\FounderPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class FounderPageTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/productive-family/storefront/founder';

    private ProductiveFamily $family;

    private Store $store;

    private User $member;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->family = ProductiveFamily::query()->create(['code' => 'PF-FND', 'owner_name' => 'أسرة', 'phone' => '0551230000', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $this->family->id, 'name_ar' => 'براند', 'slug' => 'fnd', 'status' => 'active', 'is_open' => true]);
        $this->member = User::factory()->create();
        AppProfile::query()->create(['user_id' => $this->member->id, 'productive_family_id' => $this->family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        $this->app->bind(FounderPageService::class, fn ($app) => new class($app->make(FeatureRollout::class), $app->make(FamilyStorefrontService::class)) extends FounderPageService
        {
            public function upload(string $bytes): string
            {
                return 'https://res.example.com/founder.webp';
            }
        });
        Sanctum::actingAs($this->member);
    }

    private function gold(): FamilyStoreGrant
    {
        return FamilyStoreGrant::query()->create(['productive_family_id' => $this->family->id, 'plan_code' => 'gold', 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(10)]);
    }

    private function rollout(string $mode, array $stores = []): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/admin/feature-rollout/founder_page', ['mode' => $mode, 'stores' => $stores])->assertOk();
        Sanctum::actingAs($this->member);
    }

    private function seen(): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/v1/app/stores/{$this->store->id}/products")->assertOk();
    }

    /** A dark figure on a white wall, with a white pocket inside it. */
    private function photo(int $wall = 255): string
    {
        $im = imagecreatetruecolor(600, 900);
        imagefill($im, 0, 0, imagecolorallocate($im, $wall, $wall, $wall));
        imagefilledrectangle($im, 150, 200, 450, 899, imagecolorallocate($im, 30, 30, 40));
        imagefilledrectangle($im, 280, 500, 320, 540, imagecolorallocate($im, 255, 255, 255));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function sendPhoto(): \Illuminate\Testing\TestResponse
    {
        return $this->post(self::URL.'/photo', ['image' => UploadedFile::fake()->createWithContent('me.png', $this->photo())], ['Accept' => 'application/json']);
    }

    public function test_it_is_closed_then_tried_with_one_store_then_open_for_all(): void
    {
        $this->gold();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.allowed', false);
        $this->patchJson(self::URL, ['name' => 'سالم'])->assertForbidden();
        $other = Store::query()->create(['productive_family_id' => ProductiveFamily::query()->create(['code' => 'PF-OTH', 'owner_name' => 'ثانية', 'phone' => '0551230001', 'status' => 'approved'])->id,
            'name_ar' => 'ثاني', 'slug' => 'oth', 'status' => 'active', 'is_open' => true]);
        $this->rollout('pilot', [$other->id]);
        $this->patchJson(self::URL, ['name' => 'سالم'])->assertForbidden();
        $this->rollout('pilot', [$this->store->id]);
        $this->patchJson(self::URL, ['name' => 'سالم'])->assertOk();
        $this->rollout('all');
        $this->getJson(self::URL)->assertJsonPath('data.allowed', true);

        $this->putJson('/api/admin/feature-rollout/founder_page', ['mode' => 'all'])->assertForbidden();
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/admin/feature-rollout/founder_page', ['mode' => 'pilot', 'stores' => []])->assertStatus(422);
        $this->getJson('/api/admin/feature-rollout/stores?q=براند')->assertOk()->assertJsonPath('data.0.id', $this->store->id);
    }

    public function test_a_gold_store_builds_its_page_and_the_customer_sees_it_until_it_is_turned_off(): void
    {
        $grant = $this->gold();
        $this->rollout('all');
        $this->patchJson(self::URL, ['name' => 'سالم', 'enabled' => true])->assertStatus(422);
        $this->sendPhoto()->assertOk()->assertJsonPath('data.preview.cutout', true);
        $this->patchJson(self::URL, ['enabled' => true, 'name' => 'سالم', 'title' => 'مؤسس براند', 'story' => 'بدأت من بيتي في 2019، واليوم أورّد لـ 12 محل.',
            'shape' => 'cover', 'color' => 'brand', 'main' => '#B3122F', 'accent' => '#FFE11F',
            'tiktok' => 'https://www.tiktok.com/@sobo.sa?lang=ar', 'instagram' => '@sobo_sa', 'snapchat' => 'https://snapchat.com/add/sobo-sa'])
            ->assertOk()->assertJsonPath('data.page.tiktok', 'sobo.sa');
        $this->seen()->assertJsonPath('store.founder.name', 'سالم')->assertJsonPath('store.founder.shape', 'cover')
            ->assertJsonPath('store.founder.color.bg', '#B3122F')->assertJsonPath('store.founder.color.ink', '#FFFFFF')
            ->assertJsonPath('store.founder.links.tiktok', 'https://www.tiktok.com/@sobo.sa')
            ->assertJsonPath('store.founder.links.snapchat', 'https://www.snapchat.com/add/sobo-sa');

        $this->patchJson(self::URL, ['enabled' => false])->assertOk();
        $this->seen()->assertJsonPath('store.founder', null);
        $this->patchJson(self::URL, ['enabled' => true])->assertOk();
        // The plan ends: hidden, and everything written stays for when it comes back.
        $grant->update(['ends_at' => now()->subSecond()]);
        $this->seen()->assertJsonPath('store.founder', null);
        $this->assertSame('سالم', $this->store->fresh()->founder_page['name']);
    }

    public function test_the_owner_gives_it_as_a_gift_and_can_hide_a_page(): void
    {
        $this->rollout('all');
        $this->sendPhoto()->assertForbidden();
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/founder-pages/{$this->store->id}/grant", ['days' => 30])->assertOk();
        Sanctum::actingAs($this->member);
        $this->sendPhoto()->assertOk();
        $this->patchJson(self::URL, ['name' => 'سالم', 'enabled' => true])->assertOk();
        $this->seen()->assertJsonPath('store.founder.name', 'سالم');
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/founder-pages/{$this->store->id}/block", ['blocked' => true])->assertOk()->assertJsonPath('data.founder_pages.0.blocked', true);
        $this->seen()->assertJsonPath('store.founder', null);
        $this->postJson("/api/admin/founder-pages/{$this->store->id}/block", ['blocked' => false])->assertOk();
        $this->travel(31)->days();
        $this->seen()->assertJsonPath('store.founder', null);
    }

    public function test_no_phone_number_or_outside_link_gets_in(): void
    {
        $this->gold();
        $this->rollout('all');
        foreach (['story' => 'كلموني على 0551234567', 'title' => 'واتساب للجملة', 'name' => 'sobo.com', 'tiktok' => '0551234567', 'instagram' => 'https://wa.me/966551234567', 'snapchat' => 'https://evil.example/add/x'] as $field => $value) {
            $this->patchJson(self::URL, [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->patchJson(self::URL, ['color' => 'brand', 'main' => '#FFE11F', 'accent' => '#FFF6B0'])->assertStatus(422)->assertJsonValidationErrors('accent');
    }

    public function test_only_a_plain_white_wall_is_cut_out_and_the_person_stays_whole(): void
    {
        $cut = FounderPhoto::prepare($this->photo());
        $this->assertTrue($cut['cutout']);
        $im = imagecreatefromstring($cut['bytes']);
        $alpha = fn (int $x, int $y): int => (imagecolorat($im, $x, $y) >> 24) & 0x7F;
        $this->assertGreaterThan(110, $alpha(20, 20));
        $this->assertLessThan(10, $alpha(200, 600));
        $this->assertLessThan(10, $alpha(300, 520), 'white inside the person is kept');
        $this->assertFalse(FounderPhoto::prepare($this->photo(150))['cutout']);
        $this->assertNull(FounderPhoto::prepare('not an image'));
    }
}
