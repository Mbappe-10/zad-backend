<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\App\GoogleIdentityVerifier;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

/** Partners sign in with Google (join_type=partner), then complete their establishment data. */
trait SignsInPartnerWithGoogle
{
    protected function fakeGoogle(): void
    {
        $this->mock(GoogleIdentityVerifier::class, function (MockInterface $mock): void {
            $mock->shouldReceive('verify')->andReturnUsing(fn (string $token): array => [
                'sub' => 'g-'.sha1(substr($token, 7)),
                'email' => substr($token, 7),
                'email_verified' => true,
                'name' => 'عبير',
            ]);
        });
    }

    protected function googlePartnerLogin(string $email): TestResponse
    {
        $this->fakeGoogle();
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/app/auth/google', ['id_token' => 'google:'.$email, 'join_type' => 'partner']);
    }

    /** Google sign-in, then the establishment form. Leaves the partner signed in. */
    protected function registerPartnerViaGoogle(string $email, array $body): TestResponse
    {
        $this->googlePartnerLogin($email)->assertOk();
        Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail());

        return $this->postJson('/api/v1/app/partner/register', $body);
    }
}
