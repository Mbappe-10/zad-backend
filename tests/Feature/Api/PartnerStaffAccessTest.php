<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/** A partner's employee opens only the page of its job, from its own account. */
class PartnerStaffAccessTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    private function employee(array $permissions): User
    {
        $u = User::factory()->create();
        DB::table('cashier_staff')->insert(['store_id' => $this->store()->id, 'name' => 'سالم', 'role' => 'supply_keeper',
            'permissions' => json_encode($permissions), 'user_id' => $u->id, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    public function test_supply_keeper_opens_supply_but_not_the_online_store(): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->employee(['supply', 'inventory']));
        $this->getJson('/api/v1/app/partner/supply')->assertOk();
        $this->getJson('/api/v1/app/partner/online-products')->assertForbidden();
    }

    public function test_online_manager_opens_the_online_store_but_not_supply(): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->employee(['online']));
        $this->getJson('/api/v1/app/partner/online-products')->assertOk();
        $this->getJson('/api/v1/app/partner/supply')->assertForbidden();
    }

    public function test_employee_without_a_job_permission_opens_nothing(): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->employee(['sell']));
        $this->getJson('/api/v1/app/partner/supply')->assertForbidden();
        $this->getJson('/api/v1/app/partner/online-products')->assertForbidden();
    }

    public function test_cashier_family_goods_carry_an_image_link(): void
    {
        $this->product('كيكة', 40, 5);
        $row = $this->par()->getJson('/api/v1/app/family/cashier/family-goods')->assertOk()->json('data.0.products.0');
        $this->assertArrayHasKey('image_url', $row);
    }
}
