<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\Driver;
use App\Models\ProductiveFamily;
use App\Services\App\GoogleIdentityVerifier;
use App\Services\App\SocialAccountLinker;
use App\Services\LaunchAttributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SocialAuthController extends Controller
{
    private const PWA_URL = 'https://zad-sync-sa.onrender.com';

    /** The standalone cashier's own address; its Google sign-in state ends in ".c" so it comes back here. */
    private const CASHIER_URL = 'https://cashier.zadsync.com';

    private const REDIRECT_CACHE_PREFIX = 'google.redirect.auth.';

    private const REDIRECT_CLAIM_PREFIX = 'google.redirect.claim.';
    public function __construct(
        private readonly GoogleIdentityVerifier $googleIdentity,
        private readonly SocialAccountLinker $accounts,
        private readonly LaunchAttributionService $launchAttribution,
    ) {
    }

    public function google(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_token' => ['required', 'string'],
            'join_type' => [
                'required',
                'in:productive_family,driver,partner,cashier,marketer',
            ],
            'device_name' => [
                'nullable',
                'string',
                'max:100',
            ],
            'launch_session_token' => ['nullable', 'string', 'max:128'],
            'guest_session_id' => ['nullable', 'uuid', 'exists:app_guest_sessions,id'],
        ]);

        $payload = $this->googleIdentity->verify(
            $data['id_token'],
        );

        $providerUserId = (string) $payload['sub'];
        $email = (string) $payload['email'];
        $name = trim((string) ($payload['name'] ?? ''));

        if ($name === '') {
            $name = 'مستخدم زاد سينك';
        }

        if ($data['join_type'] === 'partner') {
            return $this->partnerGoogle($providerUserId, strtolower(trim($email)), $name, $data);
        }
        if ($data['join_type'] === 'cashier') {
            return $this->cashierGoogle($providerUserId, strtolower(trim($email)), $name, $data);
        }
        if ($data['join_type'] === 'marketer') {
            return $this->marketerGoogle($providerUserId, strtolower(trim($email)), $name, $data);
        }

        [$user, $profile, $isNewUser, $accountLinked] =
            DB::transaction(function () use (
                $providerUserId,
                $email,
                $name,
                $data,
            ): array {
                [$user, $isNewUser] =
                    $this->accounts->resolveGoogleUser(
                        $providerUserId,
                        $email,
                        $name,
                        $data['join_type'],
                    );

                $profile = AppProfile::query()->firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'roles' => [],
                        'active_mode' => $data['join_type'],
                    ],
                );

                $roles = is_array($profile->roles)
                    ? $profile->roles
                    : [];

                if (! in_array($data['join_type'], $roles, true)) {
                    $roles[] = $data['join_type'];
                }

                $profile->forceFill([
                    'roles' => array_values(array_unique($roles)),
                    'active_mode' => $data['join_type'],
                ])->save();

                $accountLinked =
                    $this->accounts->linkRoleAccount(
                        $user,
                        $profile,
                        $email,
                        $data['join_type'],
                        $name,
                    );

                return [
                    $user->fresh(),
                    $profile->fresh(),
                    $isNewUser,
                    $accountLinked,
                ];
            });

        $token = $user
            ->createToken(
                \App\Http\Middleware\EnsureDashboardToken::appTokenName($data['device_name'] ?? null),
                ['*'],
                \App\Http\Middleware\EnsureDashboardToken::appSessionExpiry($user),
            )
            ->plainTextToken;

        if (filled($data['launch_session_token'] ?? null)) {
            $this->launchAttribution->claim(
                $data['launch_session_token'],
                (int) $user->id,
                $data['guest_session_id'] ?? null,
            );
        }

        return response()->json([
            'message' => $accountLinked
                ? 'تم تسجيل الدخول وربط الحساب التشغيلي بنجاح.'
                : ($isNewUser
                    ? 'تم إنشاء حساب زاد سينك بنجاح.'
                    : 'تم تسجيل الدخول بنجاح.'),
            'is_new_user' => $isNewUser,
            'account_linked' => $accountLinked,
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->displayName('ar'),
                'auth_provider' => $user->auth_provider,
                'roles' => $profile->roles ?? [],
                'active_mode' => $profile->active_mode,
                'productive_family_id' =>
                    $profile->productive_family_id,
                'driver_id' => $profile->driver_id,
            ],
            'next_step' => $this->nextStep(
                $profile->active_mode,
                $profile,
            ),
        ]);
    }


    /**
     * Receives the Google Identity Services full-page redirect.
     *
     * The PWA and API currently use different Render origins, so the
     * application binds the redirect to a high-entropy state generated
     * by the PWA. The same state must be presented again when exchanging
     * the one-time code.
     */
    public function googleRedirect(Request $request): RedirectResponse
    {
        $pwa = str_ends_with((string) $request->input('state', ''), '.c') ? self::CASHIER_URL : self::PWA_URL;
        try {
            $data = $request->validate([
                'credential' => ['required', 'string'],
                'state' => [
                    'required',
                    'string',
                    'max:180',
                    'regex:/^(productive_family|driver|partner|cashier|marketer)\.[A-Za-z0-9_-]{32,128}(\.c)?$/',
                ],
            ]);

            [$joinType] = explode('.', $data['state'], 2);

            /*
             * Verify the Google credential here so identity information
             * can safely travel through the one-time exchange.
             */
            $identity = $this->googleIdentity->verify(
                $data['credential'],
            );

            /*
             * Reuse the existing production Google authentication method.
             * This preserves all current account linking, role handling,
             * family/driver logic and next_step behavior.
             */
            $authRequest = Request::create(
                '/api/v1/app/auth/google',
                'POST',
                [
                    'id_token' => $data['credential'],
                    'join_type' => $joinType,
                    'device_name' => 'zad-pwa-google-redirect',
                ],
            );

            $authRequest->headers->set(
                'Accept',
                'application/json',
            );

            $authResponse = $this->google($authRequest);

            $payload = $authResponse->getData(true);

            if (! is_array($payload)) {
                throw new \RuntimeException(
                    'Invalid Google authentication response.',
                );
            }

            $payload['redirect_identity'] = [
                'email' => (string) ($identity['email'] ?? ''),
                'name' => trim(
                    (string) ($identity['name'] ?? ''),
                ),
                'photo_url' => filled($identity['picture'] ?? null)
                    ? (string) $identity['picture']
                    : null,
            ];

            /*
             * Never put the Sanctum token in the browser URL.
             * Only a random single-use code is returned to the PWA.
             */
            $code = Str::random(64);

            Cache::put(
                self::REDIRECT_CACHE_PREFIX.$code,
                [
                    'state' => $data['state'],
                    'payload' => $payload,
                ],
                now()->addMinutes(5),
            );
            // An app installed on the iPhone home screen opens Google in an overlay and may come back
            // at its start page, without this code in the address. It then asks for the code with the
            // secret state it made (claimGoogleRedirect), once.
            Cache::put(self::REDIRECT_CLAIM_PREFIX.hash('sha256', $data['state']), $code, now()->addMinutes(5));

            return redirect()->away(
                $pwa
                .'/?google_auth_code='
                .rawurlencode($code)
                .'&google_auth_state='
                .rawurlencode($data['state']),
            );
        } catch (\Throwable $error) {
            // A partner whose Google email already belongs to another Zad account gets a clear reason.
            if ($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $error->getStatusCode() === 409) {
                return redirect()->away($pwa.'/?google_auth_error=account_conflict');
            }
            report($error);

            return redirect()->away(
                $pwa
                .'/?google_auth_error=google_sign_in_failed',
            );
        }
    }

    /**
     * The one-time code for a Google sign-in this app started, found by the app's secret state.
     * For the home-screen app on iPhone, which comes back from Google without the code.
     */
    public function claimGoogleRedirect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', 'string', 'max:180', 'regex:/^(productive_family|driver|partner|cashier|marketer)\.[A-Za-z0-9_-]{32,128}(\.c)?$/'],
        ]);
        $code = Cache::pull(self::REDIRECT_CLAIM_PREFIX.hash('sha256', $data['state']));
        if (! is_string($code) || ! Cache::has(self::REDIRECT_CACHE_PREFIX.$code)) {
            return response()->json(['message' => 'ما فيه تسجيل دخول بانتظارك.'], 404);
        }

        return response()->json(['data' => ['code' => $code, 'state' => $data['state']]]);
    }

    /**
     * Exchanges the short-lived redirect code for the normal ZAD auth
     * response. Cache::pull makes the code single-use.
     */
    public function exchangeGoogleRedirect(
        Request $request,
    ): JsonResponse {
        $data = $request->validate([
            'code' => [
                'required',
                'string',
                'size:64',
            ],
            'state' => [
                'required',
                'string',
                'max:180',
                'regex:/^(productive_family|driver|partner|cashier|marketer)\.[A-Za-z0-9_-]{32,128}(\.c)?$/',
            ],
            'launch_session_token' => ['nullable', 'string', 'max:128'],
            'guest_session_id' => ['nullable', 'uuid', 'exists:app_guest_sessions,id'],
        ]);

        $cached = Cache::pull(
            self::REDIRECT_CACHE_PREFIX.$data['code'],
        );

        if (
            ! is_array($cached)
            || ! isset($cached['state'])
            || ! isset($cached['payload'])
            || ! is_array($cached['payload'])
        ) {
            return response()->json([
                'message' =>
                    'انتهت جلسة تسجيل Google أو تم استخدامها مسبقًا. أعد تسجيل الدخول.',
            ], 422);
        }

        $storedState = (string) $cached['state'];

        if (! hash_equals($storedState, $data['state'])) {
            return response()->json([
                'message' =>
                    'تعذر التحقق من جلسة تسجيل Google. أعد المحاولة.',
            ], 422);
        }

        // The web sign-up (the path ad and bio links take) credits the campaign that
        // brought this visitor, like the in-app Google sign-in already does.
        $userId = (int) data_get($cached['payload'], 'user.id', 0);
        if ($userId > 0 && filled($data['launch_session_token'] ?? null)) {
            $this->launchAttribution->claim(
                $data['launch_session_token'],
                $userId,
                $data['guest_session_id'] ?? null,
            );
        }

        return response()->json(
            $cached['payload'],
        );
    }
    /**
     * «حساب شريك» with Google, new or returning. The partner is its own account: a Google email that
     * already belongs to a market family, a driver or a dashboard user cannot become a partner.
     * Partners from before Google (phone + PIN) are moved to Google when they sign in with the same email.
     */
    private function partnerGoogle(string $providerUserId, string $email, string $name, array $data): JsonResponse
    {
        $partners = app(\App\Services\Partners\PartnerAccountService::class);

        // An accountant / financial reviewer the partner added signs in the same way and lands on its own pages.
        $isMember = \Illuminate\Support\Facades\Schema::hasTable('partner_members') && DB::table('partner_members')
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->where('status', 'active')->exists();
        [$user, $partner] = DB::transaction(function () use ($providerUserId, $email, $name, $partners, $isMember): array {
            $byProvider = \App\Models\User::query()->where('auth_provider', 'google')
                ->where('provider_user_id', $providerUserId)->lockForUpdate()->first();
            $byEmail = \App\Models\User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first()
                ?? $this->partnerAwaitingGmail($email);
            if ($byProvider && $byEmail && $byProvider->isNot($byEmail)) {
                // The admin moved the partner to this email after an unfinished sign-in made an empty user.
                abort_unless($partners->forUser($byEmail) !== null && $this->accounts->retireEmptyGoogleUser($byProvider),
                    409, 'حساب جوجل هذا مرتبط بحساب ثاني. تواصل مع الدعم.');
                $byProvider = null;
            }
            $user = $byEmail ?? $byProvider;

            if ($user === null) {
                abort_unless($isMember || $partners->plan()?->is_visible, 403, 'حساب الشريك غير متاح حالياً.');
                $user = new \App\Models\User();
                $user->forceFill([
                    'name' => $name, 'name_ar' => $name, 'email' => $email, 'email_verified_at' => now(),
                    'auth_provider' => 'google', 'provider_user_id' => $providerUserId, 'status' => 'active',
                    'is_approved' => true, 'locale' => 'ar', 'timezone' => 'Asia/Riyadh', 'last_login_at' => now(),
                ])->save();

                return [$user, null];
            }

            abort_if($user->status !== 'active', 403, 'الحساب غير نشط.');
            $partner = $partners->forUser($user);
            if ($partner === null) {
                $profile = AppProfile::query()->where('user_id', $user->id)->first();
                $taken = $profile?->productive_family_id !== null || $profile?->driver_id !== null
                    || (bool) $user->is_platform_owner
                    || (method_exists($user, 'getRoleNames') && $user->getRoleNames()->isNotEmpty());
                abort_if($taken && ! $isMember, 409, 'هذا الإيميل مسجّل بحساب ثاني في زاد سينك (أسرة أو مندوب أو إدارة). سجّل الشريك بإيميل جوجل ثاني.');
            }
            $provider = (string) $user->auth_provider;
            abort_if($provider === 'google' && filled($user->provider_user_id) && $user->provider_user_id !== $providerUserId,
                409, 'الحساب مرتبط بهوية جوجل ثانية.');
            $user->forceFill([
                'auth_provider' => 'google', 'provider_user_id' => $providerUserId,
                'email_verified_at' => $user->email_verified_at ?? now(), 'last_login_at' => now(),
            ])->save();
            if ($partner !== null) {
                AppProfile::query()->where('user_id', $user->id)->update(['active_mode' => 'productive_family']);
            }

            return [$user->fresh(), $partner];
        });

        $token = $user->createToken(
            \App\Http\Middleware\EnsureDashboardToken::appTokenName($data['device_name'] ?? 'zad-partner-google'),
            ['*'],
            \App\Http\Middleware\EnsureDashboardToken::partnerSessionExpiry(),
        )->plainTextToken;
        $profile = AppProfile::query()->where('user_id', $user->id)->first();
        $member = $partner === null && $isMember ? app(\App\Services\Partners\PartnerAccess::class)->acceptFor($user) : null;

        return response()->json([
            'message' => $partner || $member ? 'أهلاً فيك، تم الدخول.' : 'تم الدخول بجوجل. كمّل بيانات منشأتك.',
            'is_new_user' => $partner === null,
            'account_linked' => false,
            'token' => $token,
            'partner' => $partner ? $partners->summary($partner) : null,
            'user' => [
                'id' => $user->id,
                'name' => $user->displayName('ar'),
                'email' => $user->email,
                'auth_provider' => $user->auth_provider,
                'roles' => $profile?->roles ?? [],
                'active_mode' => $profile?->active_mode ?? 'partner',
                'productive_family_id' => $profile?->productive_family_id,
                'driver_id' => $profile?->driver_id,
            ],
            'next_step' => $partner ? 'partner_dashboard' : ($member ? 'partner_member' : 'complete_partner_profile'),
            'partner_member' => $member ? ['role' => $member->role, 'partner_account_id' => $member->partner_account_id] : null,
        ]);
    }

    /**
     * «كاشير مستقل» with Google (the ?join=cashier link): the owner signs in with Google, new or returning.
     * A new owner (or a Google user with no shop) completes the shop next; an owner with a shop opens the cashier.
     * An owner who registered with phone + PIN and signs in with the same email is moved to Google.
     */
    private function cashierGoogle(string $providerUserId, string $email, string $name, array $data): JsonResponse
    {
        $user = DB::transaction(function () use ($providerUserId, $email, $name): \App\Models\User {
            $byProvider = \App\Models\User::query()->where('auth_provider', 'google')
                ->where('provider_user_id', $providerUserId)->lockForUpdate()->first();
            $byEmail = \App\Models\User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            abort_if($byProvider && $byEmail && $byProvider->isNot($byEmail), 409, 'حساب جوجل هذا مرتبط بحساب ثاني. تواصل مع الدعم.');
            $user = $byEmail ?? $byProvider;
            if ($user === null) {
                $user = new \App\Models\User();
                $user->forceFill([
                    'name' => $name, 'name_ar' => $name, 'email' => $email, 'email_verified_at' => now(),
                    'auth_provider' => 'google', 'provider_user_id' => $providerUserId, 'status' => 'active',
                    'is_approved' => true, 'locale' => 'ar', 'timezone' => 'Asia/Riyadh', 'last_login_at' => now(),
                ])->save();

                return $user;
            }
            // Shops registered with phone + PIN were created «pending»; only a suspended account is refused.
            abort_if($user->suspended_at !== null || in_array($user->status, ['suspended', 'blocked', 'disabled', 'inactive'], true), 403, 'الحساب موقوف. تواصل مع الدعم.');
            abort_if(app(\App\Services\Partners\PartnerAccountService::class)->forUser($user) !== null, 409,
                'هذا حساب شريك. ادخل من «حسابي ← حساب شريك».');
            $profile = AppProfile::query()->where('user_id', $user->id)->first();
            abort_if($profile?->driver_id !== null || (bool) $user->is_platform_owner
                || (method_exists($user, 'getRoleNames') && $user->getRoleNames()->isNotEmpty()), 409,
                'هذا الإيميل مسجّل بحساب ثاني في زاد سينك (مندوب أو إدارة). سجّل الكاشير بإيميل جوجل ثاني.');
            abort_if($user->auth_provider === 'google' && filled($user->provider_user_id) && $user->provider_user_id !== $providerUserId,
                409, 'الحساب مرتبط بهوية جوجل ثانية.');
            $user->forceFill([
                'auth_provider' => 'google', 'provider_user_id' => $providerUserId,
                'email_verified_at' => $user->email_verified_at ?? now(), 'last_login_at' => now(),
            ])->save();
            if ($profile?->productive_family_id !== null && $profile->active_mode !== 'productive_family') {
                $profile->forceFill(['active_mode' => 'productive_family'])->save();
            }

            return $user->fresh();
        });

        $token = $user->createToken(
            \App\Http\Middleware\EnsureDashboardToken::appTokenName($data['device_name'] ?? 'zad-cashier-google'),
            ['*'],
            \App\Http\Middleware\EnsureDashboardToken::appSessionExpiry($user),
        )->plainTextToken;
        $profile = AppProfile::query()->where('user_id', $user->id)->first();
        $store = $profile?->productive_family_id ? \App\Models\Store::query()->where('productive_family_id', $profile->productive_family_id)->first() : null;

        return response()->json([
            'message' => $store ? 'أهلاً فيك، تم الدخول.' : 'تم الدخول بجوجل. كمّل بيانات محلك.',
            'is_new_user' => $store === null,
            'account_linked' => false,
            'token' => $token,
            'cashier_only' => \App\Services\App\CashierAccountService::isCashierOnly($store),
            'store' => $store ? ['id' => $store->id, 'name' => $store->name_ar] : null,
            'user' => [
                'id' => $user->id,
                'name' => $user->displayName('ar'),
                'email' => $user->email,
                'auth_provider' => $user->auth_provider,
                'roles' => $profile?->roles ?? [],
                'active_mode' => $store ? 'productive_family' : ($profile?->active_mode ?? 'customer'),
                'productive_family_id' => $profile?->productive_family_id,
                'driver_id' => $profile?->driver_id,
            ],
            'next_step' => $store ? 'cashier_dashboard' : 'complete_cashier_profile',
        ]);
    }

    /**
     * «مسوّق بالعمولة» with Google. Anyone may join, a family or a courier included: their own account is not
     * changed, they only get a marketer page beside it. Dashboard accounts are refused.
     */
    private function marketerGoogle(string $providerUserId, string $email, string $name, array $data): JsonResponse
    {
        $user = DB::transaction(function () use ($providerUserId, $email, $name): \App\Models\User {
            $byProvider = \App\Models\User::query()->where('auth_provider', 'google')
                ->where('provider_user_id', $providerUserId)->lockForUpdate()->first();
            $byEmail = \App\Models\User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            abort_if($byProvider && $byEmail && $byProvider->isNot($byEmail), 409, 'حساب جوجل هذا مرتبط بحساب ثاني. تواصل مع الدعم.');
            $user = $byProvider ?? $byEmail;
            if ($user === null) {
                $settings = \App\Models\MarketerSetting::current();
                abort_unless($settings->enabled && $settings->registration_open, 403, 'التسجيل مقفل حالياً.');
                $user = new \App\Models\User();
                $user->forceFill([
                    'name' => $name, 'name_ar' => $name, 'email' => $email, 'email_verified_at' => now(),
                    'auth_provider' => 'google', 'provider_user_id' => $providerUserId, 'status' => 'active',
                    'is_approved' => true, 'locale' => 'ar', 'timezone' => 'Asia/Riyadh', 'last_login_at' => now(),
                ])->save();

                return $user;
            }
            abort_if($user->suspended_at !== null || in_array($user->status, ['suspended', 'blocked', 'disabled', 'inactive'], true), 403, 'الحساب موقوف. تواصل مع الدعم.');
            abort_if((bool) $user->is_platform_owner || (method_exists($user, 'getRoleNames') && $user->getRoleNames()->isNotEmpty()), 409,
                'هذا حساب إدارة. سجّل بإيميل جوجل ثاني.');
            abort_if($user->auth_provider === 'google' && filled($user->provider_user_id) && $user->provider_user_id !== $providerUserId,
                409, 'الحساب مرتبط بهوية جوجل ثانية.');
            // An account somebody else opened with this email, never proven, is not handed over.
            abort_if($user->auth_provider !== 'google' && $user->email_verified_at === null, 409, 'هذا الإيميل مسجّل بحساب ثاني. تواصل مع الدعم.');
            $user->forceFill(['last_login_at' => now()])->save();

            return $user;
        });
        $token = $user->createToken(
            \App\Http\Middleware\EnsureDashboardToken::appTokenName($data['device_name'] ?? 'zad-marketer-google'),
            ['*'],
            \App\Http\Middleware\EnsureDashboardToken::appSessionExpiry($user),
        )->plainTextToken;
        $profile = AppProfile::query()->where('user_id', $user->id)->first();
        $marketer = \App\Models\Marketer::query()->where('user_id', $user->id)->first();

        return response()->json([
            'message' => $marketer ? 'أهلاً فيك، تم الدخول.' : 'تم الدخول بجوجل. كمّل بياناتك.',
            'is_new_user' => $marketer === null,
            'account_linked' => false,
            'token' => $token,
            'user' => [
                'id' => $user->id, 'name' => $user->displayName('ar'), 'email' => $user->email, 'auth_provider' => $user->auth_provider,
                'roles' => $profile?->roles ?? [], 'active_mode' => $profile?->active_mode ?? 'marketer',
                'productive_family_id' => $profile?->productive_family_id, 'driver_id' => $profile?->driver_id,
            ],
            'next_step' => $marketer ? 'marketer_dashboard' : 'complete_marketer_profile',
        ]);
    }

    /**
     * Gmail ignores dots and "+tags": an email the admin typed as a.li@gmail.com is the same Google account
     * as ali@gmail.com. Only partners waiting to be linked (no Google identity yet) are matched this way.
     */
    private function partnerAwaitingGmail(string $email): ?\App\Models\User
    {
        $canonical = static function (string $e): ?string {
            [$local, $domain] = array_pad(explode('@', strtolower(trim($e)), 2), 2, '');
            if (! in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
                return null;
            }

            return str_replace('.', '', explode('+', $local)[0]).'@gmail.com';
        };
        $target = $canonical($email);
        if ($target === null) {
            return null;
        }
        $partners = app(\App\Services\Partners\PartnerAccountService::class);

        return \App\Models\User::query()->where('auth_provider', 'google')->whereNull('provider_user_id')
            ->where(fn ($q) => $q->where('email', 'like', '%@gmail.com')->orWhere('email', 'like', '%@googlemail.com'))
            ->lockForUpdate()->get()
            ->first(fn ($u) => $canonical((string) $u->email) === $target && $partners->forUser($u) !== null);
    }

    private function nextStep(
        ?string $activeMode,
        AppProfile $profile,
    ): string {
        if ($activeMode === 'productive_family') {
            $familyExists = $profile->productive_family_id !== null
                && ProductiveFamily::query()
                    ->whereKey($profile->productive_family_id)
                    ->whereHas('store')
                    ->exists();

            return $familyExists
                ? 'dashboard'
                : 'complete_productive_family_profile';
        }

        if ($activeMode === 'driver') {
            $driver = $profile->driver_id !== null
                ? Driver::query()->find($profile->driver_id)
                : null;

            if ($driver === null) {
                return 'complete_driver_profile';
            }

            return match ($driver->application_status) {
                Driver::APPLICATION_APPROVED => 'dashboard',
                Driver::APPLICATION_REJECTED,
                'needs_correction' => 'driver_profile_rejected',
                default => 'driver_pending_review',
            };
        }

        return 'dashboard';
    }
}
