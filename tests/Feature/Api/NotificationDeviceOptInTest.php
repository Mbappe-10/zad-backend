<?php

namespace Tests\Feature\Api;

use App\Models\NotificationDeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationDeviceOptInTest extends TestCase
{
    use RefreshDatabase;

    public function test_phone_registered_after_opting_in_to_offers_receives_marketing_push(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/v1/app/notifications/preferences', [
            'in_app_enabled' => true,
            'push_enabled' => true,
            'marketing_enabled' => true,
        ])->assertOk();

        $this->postJson('/api/v1/app/notification-devices', [
            'token' => str_repeat('a', 40),
            'platform' => 'web',
            'permission_granted' => true,
        ])->assertCreated();

        $device = NotificationDeviceToken::query()->firstOrFail();
        $this->assertTrue((bool) $device->marketing_enabled);
        $this->assertTrue($device->isEligibleFor('marketing'));
    }

    public function test_phone_without_offers_opt_in_stays_out_of_marketing(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/app/notification-devices', [
            'token' => str_repeat('b', 40),
            'platform' => 'web',
            'permission_granted' => true,
        ])->assertCreated();

        $this->assertFalse((bool) NotificationDeviceToken::query()->firstOrFail()->marketing_enabled);
    }
}
