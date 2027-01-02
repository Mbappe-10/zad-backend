<?php

namespace Tests\Feature;

use App\Models\AppProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Probe: an ordinary app user (Google sign-in, no staff role) must not reach any
 * dashboard/admin/finance API. Prints every route that answered 2xx/422.
 */
class SecurityProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_plain_app_user_cannot_reach_staff_apis(): void
    {
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'roles' => ['customer'], 'active_mode' => 'customer']);
        Sanctum::actingAs($user);
        $open = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || preg_match('#^api/(v1/app|v1/cashier-device|v1/screens|public|auth|r/)#', $uri)) {
                continue;
            }
            $mw = implode(',', $route->gatherMiddleware());
            if (! str_contains($mw, 'auth:sanctum')) {
                continue;
            }
            $path = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                try {
                    $status = $this->json($method, $path, [])->getStatusCode();
                } catch (\Throwable $e) {
                    $status = 'EX';
                }
                if ($status === 'EX' || ($status >= 200 && $status < 300) || $status === 422 || $status === 500) {
                    $open[] = "$status $method $path";
                }
            }
        }
        fwrite(STDERR, "\nPROBE-OPEN-COUNT ".count($open)."\n".implode("\n", array_map(fn ($l) => 'PROBE '.$l, $open))."\n");
        $leaks = array_filter($open, fn ($l) => ! preg_match('#(/api/me|/api/profile|/api/auth/logout|/api/system/dictionaries|/api/digital-employee-order-tasks)#', $l));
        $this->assertSame([], array_values($leaks), 'An app token reached a dashboard API.');
    }

    public function test_dashboard_token_still_works_and_app_token_is_refused(): void
    {
        $staff = User::factory()->create();
        $dash = $staff->createToken(
            \App\Http\Middleware\EnsureDashboardToken::TOKEN_NAME,
            [\App\Http\Middleware\EnsureDashboardToken::ABILITY],
            now()->addHour(),
        )->plainTextToken;
        $app = $staff->createToken('zad-mobile-app')->plainTextToken;
        $this->withToken($app)->getJson('/api/finance/summary')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($app)->putJson('/api/finance/settlements/settings', [])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->assertNotSame(403, $this->withToken($dash)->getJson('/api/finance/summary')->getStatusCode());
    }

    public function test_app_token_named_like_the_dashboard_is_refused(): void
    {
        $user = User::factory()->create();
        // What an app sign-in with device_name "zad-admin-dashboard" used to mint.
        $forged = $user->createToken(\App\Http\Middleware\EnsureDashboardToken::TOKEN_NAME)->plainTextToken;
        $this->withToken($forged)->getJson('/api/finance/summary')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($forged)->getJson('/api/admin/families')->assertForbidden();
    }

    public function test_app_sign_in_cannot_choose_the_dashboard_token_name(): void
    {
        $name = \App\Http\Middleware\EnsureDashboardToken::class;
        $this->assertSame('zad-mobile-app', $name::appTokenName('zad-admin-dashboard'));
        $this->assertSame('zad-mobile-app', $name::appTokenName(' ZAD-Admin-Dashboard '));
        $this->assertSame('zad-mobile-app', $name::appTokenName(null));
        $this->assertSame('Galaxy S24', $name::appTokenName('Galaxy S24'));
    }

    public function test_svg_with_script_is_refused(): void
    {
        $this->assertTrue(\App\Rules\SafeSvg::isDangerous('<svg><script>alert(1)</script></svg>'));
        $this->assertTrue(\App\Rules\SafeSvg::isDangerous('<svg onload="alert(1)"></svg>'));
        $this->assertTrue(\App\Rules\SafeSvg::isDangerous('<svg><a href="javascript:alert(1)">x</a></svg>'));
        $this->assertFalse(\App\Rules\SafeSvg::isDangerous('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><path d="M0 0h10v10z" fill="#f26322"/></svg>'));
    }

    public function test_app_sign_in_ends_a_day_after_its_last_use(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('zad-mobile-app', ['*'], \App\Http\Middleware\EnsureDashboardToken::appSessionExpiry($user));
        $this->assertEqualsWithDelta(24 * 3600, now()->diffInSeconds($token->accessToken->expires_at), 5);

        // Used after 20 hours: the day starts again from there.
        $this->travel(20)->hours();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/app/staff/memberships')->assertOk();
        $this->assertEqualsWithDelta(24 * 3600, now()->diffInSeconds($token->accessToken->fresh()->expires_at), 5);

        $this->app['auth']->forgetGuards();
        $this->travel(23)->hours();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/app/staff/memberships')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->travel(24)->hours();
        $this->travel(1)->minutes();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/app/staff/memberships')->assertUnauthorized();
    }

    public function test_a_dashboard_sign_in_is_not_made_longer(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('zad-admin-dashboard', ['dashboard:access'], now()->addHours(2));
        $this->withToken($token->plainTextToken)->getJson('/api/v1/app/staff/memberships');
        $this->assertEqualsWithDelta(2 * 3600, now()->diffInSeconds($token->accessToken->fresh()->expires_at), 5);
    }

    public function test_a_partner_keeps_its_six_hours(): void
    {
        $user = User::factory()->create();
        $family = \App\Models\ProductiveFamily::query()->create(['code' => 'PF-SP1', 'owner_name' => 'شريك', 'phone' => '0500000091', 'status' => 'approved']);
        \App\Models\AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        \App\Models\PartnerAccount::query()->create(['productive_family_id' => $family->id, 'legal_name' => 'شريك', 'status' => 'active', 'zad_commission_rate' => 5]);
        $token = $user->createToken('zad-mobile-app', ['*'], \App\Http\Middleware\EnsureDashboardToken::appSessionExpiry($user));
        $this->assertEqualsWithDelta(6 * 3600, now()->diffInSeconds($token->accessToken->expires_at), 5);
        $this->withToken($token->plainTextToken)->getJson('/api/v1/app/staff/memberships')->assertOk();
        $this->assertEqualsWithDelta(6 * 3600, now()->diffInSeconds($token->accessToken->fresh()->expires_at), 5);
    }

    /** After the sign-in ends the phone opens as a guest: it must stay registered to the family, so a paid order still rings. */
    public function test_a_guest_cannot_take_the_phone_registration_of_an_ended_sign_in(): void
    {
        $user = User::factory()->create();
        $push = str_repeat('p', 40);
        $token = $user->createToken('zad-mobile-app', ['*'], now()->addHour());
        $body = ['token' => $push, 'platform' => 'web', 'permission_granted' => true];
        $this->withToken($token->plainTextToken)->postJson('/api/v1/app/notification-devices', $body)->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->assertGreaterThanOrEqual(400, $this->postJson('/api/v1/app/notification-devices', $body)->getStatusCode());
        $device = \App\Models\NotificationDeviceToken::query()->firstOrFail();
        $this->assertSame($user->id, (int) $device->user_id);
        $this->assertNull($device->revoked_at);
    }
}
