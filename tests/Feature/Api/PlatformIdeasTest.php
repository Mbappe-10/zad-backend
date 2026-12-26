<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformIdeasTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_keeps_ideas_and_is_told_about_a_repeated_one(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/ideas')->assertForbidden();
        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();
        Sanctum::actingAs($owner);

        $this->postJson('/api/admin/ideas', ['body' => 'طباعة ملصق التغليف باسم العميل', 'source' => 'family', 'source_name' => 'أم سارة'])->assertCreated();
        $again = ['body' => 'ابغى ملصق للتغليف فيه اسم العميل وطباعه'];
        $this->postJson('/api/admin/ideas', $again)->assertOk()->assertJsonCount(1, 'similar');
        $this->postJson('/api/admin/ideas', ['body' => 'خريطة توضح أحياء الطلبات'])->assertCreated();
        $this->postJson('/api/admin/ideas', [...$again, 'force' => true])->assertCreated();
        $rows = $this->getJson('/api/admin/ideas')->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->patchJson('/api/admin/ideas/'.$rows[0]['id'], ['status' => 'done', 'priority' => 'high'])->assertOk();
        $this->getJson('/api/admin/ideas')->assertJsonPath('data.0.status', 'done');
        $this->patchJson('/api/admin/ideas/999', ['status' => 'done'])->assertNotFound();
    }
}
