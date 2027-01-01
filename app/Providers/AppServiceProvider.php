<?php

namespace App\Providers;

use App\Http\Middleware\DedupeCashierSale;
use App\Models\PartnerSale;
use App\Models\SaleReceipt;
use App\Contracts\OtpDeliveryProvider;
use App\Filesystems\CloudinaryStorageAdapter;
use App\Services\PhoneVerification\InternalTestOtpProvider;
use App\Services\PhoneVerification\MetaWhatsAppOtpProvider;
use Cloudinary\Cloudinary;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Filesystem\FilesystemAdapter as LaravelFilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            OtpDeliveryProvider::class,
            function (): OtpDeliveryProvider {
                return match ((string) config('phone_verification.provider')) {
                    'internal_test' => new InternalTestOtpProvider(),
                    'meta_whatsapp' => new MetaWhatsAppOtpProvider(),
                    default => throw new InvalidArgumentException(
                        'Unsupported phone verification provider.',
                    ),
                };
            },
        );
    }

    public function boot(): void
    {
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(\App\Models\PersonalAccessToken::class);
        \App\Models\Order::observe(\App\Observers\OrderReceiptObserver::class);
        \App\Models\Order::observe(\App\Observers\PartnerOrderTermsObserver::class);
        \App\Models\Order::observe(\App\Observers\FamilyOrderCommissionObserver::class);
        \App\Models\Order::observe(\App\Observers\PartnerOnlineOrderObserver::class);
        \App\Models\Order::observe(\App\Observers\OrderAlertObserver::class);
        \App\Models\Order::observe(\App\Observers\MarketerOrderObserver::class);
        \App\Models\Order::observe(\App\Observers\CourierOrderObserver::class);
        \App\Models\Driver::observe(\App\Observers\DriverWalletObserver::class);
        // P3: a closed month's original sales and returns refuse edits; only settlement linking may still be set.
        foreach ([\App\Models\PartnerSale::class, \App\Models\PartnerSaleItem::class, \App\Models\PartnerReturn::class, \App\Models\PartnerReturnItem::class] as $m) {
            $m::updating(function ($row): void {
                $parent = $row->partner_account_id !== null ? null : ($row->partner_sale_id
                    ? \Illuminate\Support\Facades\DB::table('partner_sales')->where('id', $row->partner_sale_id)->first(['partner_account_id', 'created_at'])
                    : \Illuminate\Support\Facades\DB::table('partner_returns')->where('id', $row->partner_return_id)->first(['partner_account_id', 'created_at']));
                $partnerId = $row->partner_account_id ?? $parent?->partner_account_id;
                $at = $row->getOriginal('created_at') ?? $parent?->created_at;
                $changed = array_diff(array_keys($row->getDirty()), ['partner_settlement_id', 'updated_at', 'qr', 'cashier_shift_id']);
                if ($changed !== [] && $partnerId && \App\Services\Partners\PartnerClosingService::isLocked((int) $partnerId, $at)) {
                    throw new \RuntimeException('السجل ضمن شهر مقفل. التصحيح يكون بقيد تسوية موثّق.');
                }
            });
        }
        \App\Models\OrderItem::observe(\App\Observers\PartnerOnlineItemObserver::class);
        // The online shop window follows every change of a family product (stock, price, state) and of contracts.
        \App\Models\PartnerFamilyProduct::saved(function (\App\Models\PartnerFamilyProduct $p): void {
            app(\App\Services\Partners\PartnerOnlineCatalogService::class)->sync($p);
        });
        \App\Models\PartnerAgencySignature::saved(function (\App\Models\PartnerAgencySignature $s): void {
            foreach (\App\Models\PartnerFamilyProduct::query()->where('partner_family_id', $s->partner_family_id)->get() as $p) {
                app(\App\Services\Partners\PartnerOnlineCatalogService::class)->sync($p);
            }
        });

        Storage::extend('cloudinary', function ($app, array $config): LaravelFilesystemAdapter {
            $cloudinaryUrl = trim((string) ($config['cloudinary_url'] ?? ''));

            if ($cloudinaryUrl === '') {
                throw new RuntimeException('CLOUDINARY_URL is required for the Cloudinary filesystem.');
            }

            $cloudName = parse_url($cloudinaryUrl, PHP_URL_HOST);

            if (! is_string($cloudName) || $cloudName === '') {
                throw new RuntimeException('CLOUDINARY_URL does not contain a valid cloud name.');
            }

            $adapter = new CloudinaryStorageAdapter(
                new Cloudinary($cloudinaryUrl),
                $cloudName,
                (string) ($config['cloudinary_prefix'] ?? 'zad-sync'),
                (bool) ($config['cloudinary_secure'] ?? true),
            );

            return new LaravelFilesystemAdapter(
                new Filesystem($adapter, $config),
                $adapter,
                $config,
            );
        });

        // ZAD_SQLITE_LOCAL_PRAGMAS
        if (
            app()->environment('local') &&
            config('database.default') === 'sqlite'
        ) {
            $pdo = DB::connection('sqlite')->getPdo();

            $pdo->exec('PRAGMA journal_mode=MEMORY');
            $pdo->exec('PRAGMA temp_store=MEMORY');
            $pdo->exec('PRAGMA synchronous=NORMAL');
            $pdo->exec('PRAGMA busy_timeout=15000');
            $pdo->exec('PRAGMA foreign_keys=ON');
        }

        RateLimiter::for('api', function (Request $request): array {
            $identity = $request->user()?->getAuthIdentifier() ?: $request->ip();

            // The cashier's screens (several devices on one account, some refreshing every few
            // seconds) count apart from the market, with more room.
            if ($request->is('api/v1/app/family/cashier', 'api/v1/app/family/cashier/*', 'api/v1/app/staff/*', 'api/v1/app/partner', 'api/v1/app/partner/*')) {
                return [
                    Limit::perMinute((int) config('zad_runtime.rate_limits.cashier', 600))
                        ->by('cashier|'.$identity),
                ];
            }

            return [
                Limit::perMinute((int) config('zad_runtime.rate_limits.api', 120))
                    ->by((string) $identity),
            ];
        });

        // Selling has its own counter: screens that poll can never use it up.
        RateLimiter::for('cashier-sale', fn (Request $request): array => [
            Limit::perMinute((int) config('zad_runtime.rate_limits.cashier_sale', 240))
                ->by('sale|'.DedupeCashierSale::actor($request)),
            Limit::perMinute(1200)->by('sale-ip|'.$request->ip()),
        ]);

        // Remembers what a sale request wrote, for DedupeCashierSale.
        foreach ([SaleReceipt::class, PartnerSale::class] as $saleModel) {
            $saleModel::created(function ($sale): void {
                request()->attributes->set(DedupeCashierSale::WRITTEN, [
                    ...(array) request()->attributes->get(DedupeCashierSale::WRITTEN, []),
                    [$sale::class, $sale->getKey()],
                ]);
            });
        }

        // ZAD_SPONSORED_CHECKOUT_RATE_LIMIT_V1
        RateLimiter::for('sponsored-checkout', function (Request $request): array {
            if (! $request->filled('sponsored_coupon_code')) {
                return [Limit::none()];
            }

            $guestId = trim((string) $request->input('guest_session_id', ''));
            $guestKey = $guestId !== ''
                ? hash('sha256', $guestId)
                : 'missing';

            $response = fn (Request $request, array $headers) => response()->json([
                'message' => 'Too many sponsored coupon attempts. Please try again later.',
                'code' => 'sponsored_checkout_rate_limited',
                'retry_after' => (int) ($headers['Retry-After'] ?? 60),
            ], 429, $headers);

            return [
                Limit::perMinute(5)
                    ->by('sponsored-checkout-guest:'.$guestKey)
                    ->response($response),
                Limit::perMinute(20)
                    ->by('sponsored-checkout-ip:'.$request->ip())
                    ->response($response),
            ];
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $email = strtolower(trim((string) $request->input('email')));
            $key = ($email !== '' ? $email.'|' : '').$request->ip();

            return Limit::perMinute((int) config('zad_runtime.rate_limits.login', 5))
                ->by($key)
                ->response(fn () => response()->json([
                    'message' => 'تم تجاوز عدد محاولات تسجيل الدخول المسموح بها. حاول مرة أخرى بعد دقيقة.',
                ], 429));
        });

        // Self-service ordering: each limit counts on its own, so a customer polling her
        // order page never uses up the sends, and per store so one shop can't block another.
        RateLimiter::for('job-applications', fn (Request $request) => [
            Limit::perMinute(6)->by('job:'.$request->ip()),
            Limit::perDay(20)->by('job-day:'.$request->ip()),
        ]);
        RateLimiter::for('self-order-place', fn (Request $request) => [
            Limit::perMinute(6)->by('self-order-place|'.$request->ip()),
            Limit::perMinute(60)->by('self-order-store|'.$request->route('token')),
        ]);
        // A customer's phone asking every 1.5 s whether his order is ready. Counted per order (a crowd
        // on the shop's Wi-Fi shares one address), with a wide cap per address.
        RateLimiter::for('order-status', fn (Request $request) => [
            Limit::perMinute(60)->by('order-status|'.sha1($request->path())),
            Limit::perMinute(2000)->by('order-status-ip|'.$request->ip()),
        ]);
        RateLimiter::for('self-order-read', fn (Request $request) => Limit::perMinute(90)->by('self-order-read|'.$request->ip()));

        RateLimiter::for('social-auth', function (Request $request): array {
            $joinType = trim((string) $request->input('join_type', 'unknown'));
            $idToken = trim((string) $request->input('id_token', ''));
            $accountKey = $idToken === ''
                ? 'missing'
                : hash('sha256', $idToken);

            $response = fn (Request $request, array $headers) => response()->json([
                'message' => 'جاري إكمال المحاولة السابقة. انتظر لحظات ثم اضغط مرة واحدة.',
                'code' => 'social_auth_rate_limited',
                'retry_after' => (int) ($headers['Retry-After'] ?? 1),
            ], 429, $headers);

            return [
                Limit::perMinute((int) config('zad_runtime.rate_limits.social_auth', 20))
                    ->by("social-auth-account:{$joinType}:{$accountKey}")
                    ->response($response),
                Limit::perMinute((int) config('zad_runtime.rate_limits.social_auth_ip', 60))
                    ->by('social-auth-ip:'.$request->ip())
                    ->response($response),
            ];
        });

        RateLimiter::for('order-rating', function (Request $request): Limit {
            $order = $request->route('order');
            $orderId = is_object($order) && method_exists($order, 'getKey')
                ? (string) $order->getKey()
                : (string) $order;
            $guestSession = trim((string) $request->header('X-Guest-Session', ''));
            $actor = $request->user()?->getAuthIdentifier() !== null
                ? 'user:'.$request->user()->getAuthIdentifier()
                : ($guestSession !== ''
                    ? 'guest:'.hash('sha256', $guestSession)
                    : 'ip:'.$request->ip());

            return Limit::perMinute((int) config('zad_runtime.rate_limits.order_rating', 6))
                ->by("order-rating:{$orderId}:{$actor}")
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'تم استلام طلب التقييم بالفعل، ولا حاجة للضغط مرة أخرى.',
                    'code' => 'order_rating_rate_limited',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 1),
                ], 429, $headers));
        });

        RateLimiter::for('payment-action', function (Request $request): Limit {
            $order = $request->route('order');
            $orderId = is_object($order) && method_exists($order, 'getKey')
                ? (string) $order->getKey()
                : (string) $order;
            $guestSession = trim((string) $request->header('X-Guest-Session', ''));
            $actor = $request->user()?->getAuthIdentifier() !== null
                ? 'user:'.$request->user()->getAuthIdentifier()
                : ($guestSession !== ''
                    ? 'guest:'.hash('sha256', $guestSession)
                    : 'ip:'.$request->ip());

            return Limit::perMinute((int) config('zad_runtime.rate_limits.payment_action', 30))
                ->by("payment-action:{$orderId}:{$actor}")
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'طلبات الدفع متقاربة جدًا. انتظر لحظات ثم أعد المحاولة مرة واحدة.',
                    'code' => 'payment_rate_limited',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 1),
                ], 429, $headers));
        });

        RateLimiter::for('payment-status', function (Request $request): Limit {
            $order = $request->route('order');
            $orderId = is_object($order) && method_exists($order, 'getKey')
                ? (string) $order->getKey()
                : (string) $order;
            $guestSession = trim((string) $request->header('X-Guest-Session', ''));
            $actor = $request->user()?->getAuthIdentifier() !== null
                ? 'user:'.$request->user()->getAuthIdentifier()
                : ($guestSession !== ''
                    ? 'guest:'.hash('sha256', $guestSession)
                    : 'ip:'.$request->ip());

            return Limit::perMinute((int) config('zad_runtime.rate_limits.payment_status', 120))
                ->by("payment-status:{$orderId}:{$actor}");
        });
    }
}
