<?php

use App\Http\Controllers\Api\Admin\OrderChatAdminController;
use App\Http\Controllers\Api\App\OrderChatController;
use App\Http\Controllers\Api\Admin\DriverProfileFieldController;
use App\Http\Controllers\Api\Admin\DriverController;
use App\Http\Controllers\Api\Admin\LiveBroadcastAdminController;
use App\Http\Controllers\Api\Admin\OrderJourneyAdminController;
use App\Http\Controllers\Api\Admin\ProductFieldSettingController;
use App\Http\Controllers\Api\Admin\ProductImageController;
use App\Http\Controllers\Api\Admin\ProductiveFamilyController;
use App\Http\Controllers\Api\Admin\RolePortalAdminController;
use App\Http\Controllers\Api\Admin\ControlCenterController;
use App\Http\Controllers\Api\Admin\PayoutAdminController;
use App\Http\Controllers\Api\Admin\AdminWalletController;
use App\Http\Controllers\Api\Admin\AdminPaymentController;
use App\Http\Controllers\Api\Admin\LaunchAnalyticsController;
use App\Http\Controllers\Api\Admin\CreatorCouponLinkController;
use App\Http\Controllers\Api\Admin\MarketingHubController;
use App\Http\Controllers\Api\Admin\PlatformSettingsController;
use App\Http\Controllers\Api\Admin\PolicyCenterController;
use App\Http\Controllers\Api\App\PublicPolicyController;
use App\Http\Controllers\Api\Admin\StoreController;
use App\Http\Controllers\Api\Admin\FamilyStoreSubscriptionController;
use App\Http\Controllers\Api\App\FamilyStorefrontController;
use App\Http\Controllers\Api\App\FamilyStorePurchaseController;
use App\Http\Controllers\Api\AdminResourceController;
use App\Http\Controllers\Api\App\AppOrderController;
use App\Http\Controllers\Api\App\UnpaidOrderCancellationController;
use App\Http\Controllers\Api\App\BootstrapController;
use App\Http\Controllers\Api\App\AppVersionController;
use App\Http\Controllers\Api\App\PublicMediaController;
use App\Http\Controllers\Api\App\DriverOrderController;
use App\Http\Controllers\Api\App\DriverTaskOfferController;
use App\Http\Controllers\Api\App\DriverProfileController;
use App\Http\Controllers\Api\App\FamilyOrderController;
use App\Http\Controllers\Api\App\FamilyProductController;
use App\Http\Controllers\Api\App\GuestSessionController;
use App\Http\Controllers\Api\App\OrderLiveController;
use App\Http\Controllers\Api\App\PhoneVerificationController;
use App\Http\Controllers\Api\App\PromotionTrackingController;
use App\Http\Controllers\Api\App\LaunchTrackingController;
use App\Http\Controllers\Api\App\ProductiveFamilyProfileController;
use App\Http\Controllers\Api\App\RoleDashboardController;
use App\Http\Controllers\Api\App\RolePortalController;
use App\Http\Controllers\Api\App\SocialAuthController;
use App\Http\Controllers\Api\App\StoreCatalogController;
use App\Http\Controllers\Api\ApprovalRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandingSettingController;
use App\Http\Controllers\Api\CoreResourceController;
use App\Http\Controllers\Api\DeliveryOperationsController;
use App\Http\Controllers\Api\DigitalEmployeeController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\PlatformRecordController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SystemDictionaryController;
use App\Http\Controllers\Api\WorkforceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public API Routes
|--------------------------------------------------------------------------
|
| ظ…ط³ط§ط±ط§طھ ط¹ط§ظ…ط© ظ„ط§ طھط­طھط§ط¬ ط¥ظ„ظ‰ طھط³ط¬ظٹظ„ ط§ظ„ط¯ط®ظˆظ„.
| طµظپط­ط© طھط³ط¬ظٹظ„ ط§ظ„ط¯ط®ظˆظ„ طھط³طھط®ط¯ظ… ظ‡ط°ط§ ط§ظ„ظ…ط³ط§ط± ظ„ط¬ظ„ط¨ ط§ظ„ظ‡ظˆظٹط© ط§ظ„ط¨طµط±ظٹط©.
|
*/

Route::get('/v1/app/version', AppVersionController::class)
    ->middleware('throttle:120,1')
    ->name('api.app.version');
Route::get('/branding', [BrandingSettingController::class, 'show'])
    ->name('api.branding.show');

/* ZAD_PUBLIC_MEDIA_CORS_V1 */
Route::get('/v1/app/media', [PublicMediaController::class, 'show'])
    ->middleware('throttle:300,1')
    ->name('api.app.media.show');

/*
|--------------------------------------------------------------------------
| Protected API Routes
|--------------------------------------------------------------------------
|
| ط¬ظ…ظٹط¹ ط§ظ„ظ…ط³ط§ط±ط§طھ ط§ظ„ظ…ظˆط¬ظˆط¯ط© ط¯ط§ط®ظ„ ظ‡ط°ظ‡ ط§ظ„ظ…ط¬ظ…ظˆط¹ط© طھط­طھط§ط¬ ط¥ظ„ظ‰ ظ…ط³طھط®ط¯ظ…
| ظ…ط³ط¬ظ„ ط¯ط®ظˆظ„ظ‡ ط¹ظ† ط·ط±ظٹظ‚ Laravel Sanctum.
|
*/
/*
|--------------------------------------------------------------------------
| Authentication - Bearer Token
|--------------------------------------------------------------------------
|
| ظ‡ط°ط§ ط§ظ„ظ…ط³ط§ط± ط¹ط§ظ… ظˆظ„ط§ ظٹط³طھط®ط¯ظ… CSRF ط£ظˆ ط¬ظ„ط³ط§طھ ط§ظ„ظ…طھطµظپط­.
| ط§ظ„ظˆط§ط¬ظ‡ط© طھط³طھظ‚ط¨ظ„ Sanctum Bearer Token ظˆطھظڈط±ط³ظ„ظ‡ ظپظٹ Authorization header.
|
*/

/*
|--------------------------------------------------------------------------
| ZAD Sync Public Social Links
|--------------------------------------------------------------------------
| Read-only public endpoint. Editing remains restricted to Platform Owner
| through the protected Owner Control Center.
*/

// «انضم إلينا» on the company profile: jobs, partnerships, influencers, agencies.
Route::post('/public/job-applications', [\App\Http\Controllers\Api\JobApplicationController::class, 'store'])
    ->middleware('throttle:job-applications');

Route::get('/public/social-links', function () {
    $value = \App\Models\PlatformControl::query()
        ->where('section', 'social_media')
        ->value('value');

    $value = is_array($value) ? $value : [];

    if (! array_key_exists('appWebUrl', $value)) {
        $value['appWebUrl'] = 'https://zad-sync-customer-web.onrender.com/';
    }

    $keys = [
        'appWebUrl',
        'tiktokUrl',
        'xUrl',
        'instagramUrl',
        'snapchatUrl',
    ];

    $data = [];

    foreach ($keys as $key) {
        $url = trim((string) ($value[$key] ?? ''));

        $data[$key] = filter_var(
            $url,
            FILTER_VALIDATE_URL
        ) ? $url : '';
    }

    return response()
        ->json([
            'data' => $data,
        ])
        ->header(
            'Cache-Control',
            'no-store, no-cache, must-revalidate'
        );
})
    ->middleware('throttle:60,1')
    ->name('api.public.social-links');

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1')
    ->name('api.auth.login');

Route::get('/v1/app/policies', [PublicPolicyController::class, 'index'])
    ->name('api.app.policies.index');

Route::get('/v1/app/policies/{key}', [PublicPolicyController::class, 'show'])
    ->where('key', '[a-z_]+')
    ->name('api.app.policies.show');

Route::post('/v1/app/launch/track', [LaunchTrackingController::class, 'track'])
    ->middleware('throttle:180,1')
    ->name('api.app.launch.track');

// ZAD_TRACKING_MEDIA_STREAM_V1
Route::get(
    '/v1/app/order-tracking/proofs/{proof}/media',
    [AppOrderController::class, 'trackingProofMedia'],
)
    ->middleware(['signed:relative', 'throttle:120,1'])
    ->name('api.app.order-tracking.proof-media');

Route::get(
    '/payout-evidence/{payout}/iban-proof',
    [PayoutAdminController::class, 'downloadProof'],
)
    ->middleware(['signed', 'throttle:60,1'])
    ->whereNumber('payout')
    ->name('api.admin.payout-proof.download');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    // ZAD PARTNER STAGE122 READ ONLY
    Route::get('/admin/partner/coupons', [\App\Http\Controllers\Api\Admin\MarketingPartnerReadOnlyController::class, 'index']);
    Route::get('/admin/partner/coupons/{coupon}/report', [\App\Http\Controllers\Api\Admin\MarketingPartnerReadOnlyController::class, 'report'])->whereNumber('coupon');
    // Market messages and automatic offers - owner only
    Route::prefix('admin/market-offers')->middleware(['sponsored.owner', 'throttle:60,1,admin-market-offers'])->group(function (): void {
        $c = \App\Http\Controllers\Api\Admin\MarketOfferController::class;
        Route::get('/', [$c, 'index']);
        Route::post('/', [$c, 'store']);
        Route::get('/coupon-profit', [$c, 'couponProfit']);
        Route::get('/suggestions', [$c, 'suggestions']);
        Route::patch('/settings', [$c, 'settings']);
        Route::patch('/{offer}', [$c, 'update'])->whereNumber('offer');
        Route::delete('/{offer}', [$c, 'destroy'])->whereNumber('offer');
    });
    Route::prefix('admin/marketers')->middleware(['sponsored.owner', 'throttle:60,1,admin-marketers'])->group(function (): void {
        $c = \App\Http\Controllers\Api\Admin\MarketerAdminController::class;
        Route::get('/', [$c, 'index']);
        Route::patch('/settings', [$c, 'settings']);
        Route::get('/{marketer}', [$c, 'show'])->whereNumber('marketer');
        Route::patch('/{marketer}', [$c, 'update'])->whereNumber('marketer');
        Route::post('/{marketer}/payouts', [$c, 'payout'])->whereNumber('marketer');
    });
    // ZAD SPONSORED CREATOR COUPONS - OWNER ONLY
    Route::prefix('admin/sponsored-creator-coupons')
        ->middleware(['sponsored.owner', 'throttle:10,1'])
        ->group(function (): void {
            Route::get(
                '/',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'index']
            );
            Route::post(
                '/',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'store']
            );

            Route::post(
                '/{coupon}/activate',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'activate']
            )->whereNumber('coupon');

            Route::patch('/{coupon}/cap', [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'updateCap'])->whereNumber('coupon');

            Route::post(
                '/{coupon}/pause',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'pause']
            )->whereNumber('coupon');

            Route::post(
                '/{coupon}/resume',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'resume']
            )->whereNumber('coupon');

            Route::post(
                '/{coupon}/extend',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'extend']
            )->whereNumber('coupon');
            Route::post(
                '/{coupon}/archive',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'archive']
            )->whereNumber('coupon');
            Route::post(
                '/{coupon}/revoke',
                [\App\Http\Controllers\Api\Admin\SponsoredCreatorCouponController::class, 'revoke']
            )->whereNumber('coupon');
        });


    Route::post('/v1/app/launch/claim', [LaunchTrackingController::class, 'claim'])
        ->middleware('throttle:30,1')
        ->name('api.app.launch.claim');

    Route::get('/admin/control-center', [ControlCenterController::class, 'index']);
    Route::get('/admin/sale-receipts', [\App\Http\Controllers\Api\Receipts\AdminSaleReceiptController::class, 'index'])->middleware('permission:orders.view');
    Route::get('/admin/sale-receipts/export', [\App\Http\Controllers\Api\Receipts\AdminSaleReceiptController::class, 'export'])->middleware(['permission:orders.view', 'throttle:30,1']);
    Route::get('/admin/sale-receipts/zip', [\App\Http\Controllers\Api\Receipts\AdminSaleReceiptController::class, 'zip'])->middleware(['permission:orders.view', 'throttle:30,1']);
    Route::get('/admin/sale-receipts/{receipt}', [\App\Http\Controllers\Api\Receipts\AdminSaleReceiptController::class, 'show'])->whereNumber('receipt')->middleware('permission:orders.view');
    Route::get('/admin/sale-receipts/{receipt}/pdf', [\App\Http\Controllers\Api\Receipts\AdminSaleReceiptController::class, 'pdf'])->whereNumber('receipt')->middleware('permission:orders.view');
    Route::get('/admin/cashier-zad/settings', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'settings']);
    Route::patch('/admin/cashier-zad/settings', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'updateSettings']);
    Route::post('/admin/cashier-zad/purge-media', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'purgeMedia'])->middleware('throttle:10,1');
    Route::get('/admin/cashier-zad/subscribers', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'subscribers']);
    Route::get('/admin/cashier-zad/accounts', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'accounts'])->middleware('throttle:60,1');
    Route::post('/admin/cashier-zad/accounts/{store}/reset-pin', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'resetPin'])->whereNumber('store')->middleware('throttle:20,1');
    Route::get('/admin/cashier-zad/accounts/{store}/menu-link', [\App\Http\Controllers\Api\Admin\CashierStoreAccessController::class, 'menuLink'])->whereNumber('store')->middleware('throttle:60,1');
    Route::post('/admin/cashier-zad/accounts/{store}/screen-link', [\App\Http\Controllers\Api\Admin\CashierStoreAccessController::class, 'screenLink'])->whereNumber('store')->middleware('throttle:20,1');
    Route::post('/admin/cashier-zad/grants', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'grant'])->middleware('throttle:20,1');
    Route::post('/admin/cashier-zad/manual-invoices', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'manualInvoice'])->middleware('throttle:20,1');
    Route::post('/admin/cashier-zad/grants/{grant}/revoke', [\App\Http\Controllers\Api\Admin\CashierZadController::class, 'revoke'])->whereNumber('grant')->middleware('throttle:20,1');
    // New features: closed, on trial with chosen stores, or open for everyone.
    Route::get('/admin/feature-rollout', [\App\Http\Controllers\Api\Admin\FeatureRolloutController::class, 'index']);
    Route::get('/admin/feature-rollout/stores', [\App\Http\Controllers\Api\Admin\FeatureRolloutController::class, 'stores'])->middleware('throttle:60,1');
    Route::put('/admin/feature-rollout/{feature}', [\App\Http\Controllers\Api\Admin\FeatureRolloutController::class, 'update'])->where('feature', '[a-z_]+')->middleware('throttle:30,1');
    Route::post('/admin/founder-pages/{store}/grant', [\App\Http\Controllers\Api\Admin\FeatureRolloutController::class, 'grantFounder'])->whereNumber('store')->middleware('throttle:30,1');
    Route::post('/admin/founder-pages/{store}/block', [\App\Http\Controllers\Api\Admin\FeatureRolloutController::class, 'blockFounder'])->whereNumber('store')->middleware('throttle:30,1');
    Route::get('/admin/family-store-plans', [FamilyStoreSubscriptionController::class, 'plans']);
    Route::get('/admin/family-store-purchases', [FamilyStoreSubscriptionController::class, 'purchases']);
    Route::get('/admin/family-store-purchases/lookup', [FamilyStoreSubscriptionController::class, 'lookup']);
    Route::get('/admin/family-store-receipt-settings', [FamilyStoreSubscriptionController::class, 'receiptSettings']);
    Route::patch('/admin/family-store-receipt-settings', [FamilyStoreSubscriptionController::class, 'updateReceiptSettings']);
    Route::post('/admin/family-store-receipt-settings/images/{kind}', [FamilyStoreSubscriptionController::class, 'uploadReceiptImage'])->where('kind', 'logo|image|stamp');
    Route::get('/admin/family-store-receipt-settings/images/{kind}', [FamilyStoreSubscriptionController::class, 'receiptImage'])->where('kind', 'logo|image|stamp');
    Route::post('/admin/family-store-purchases/{purchase}/verify', [FamilyStoreSubscriptionController::class, 'verifyPurchase'])->whereNumber('purchase')->middleware('throttle:10,1');
    Route::get('/admin/family-store-purchases/{purchase}/receipt', [FamilyStoreSubscriptionController::class, 'receipt'])->whereNumber('purchase')->middleware('throttle:10,1');
    Route::patch('/admin/family-store-plans/{code}', [FamilyStoreSubscriptionController::class, 'updatePlan'])->where('code', 'free|silver|gold');
    Route::get('/admin/families/{family}/subscription', [FamilyStoreSubscriptionController::class, 'family'])->whereNumber('family');
    Route::post('/admin/families/{family}/subscription/grants', [FamilyStoreSubscriptionController::class, 'grant'])->whereNumber('family')->middleware('throttle:10,1');
    Route::post('/admin/families/{family}/subscription/grants/{grant}/revoke', [FamilyStoreSubscriptionController::class, 'revoke'])->whereNumber('family')->whereNumber('grant')->middleware('throttle:10,1');
    Route::post('/admin/families/{family}/subscription/cancel', [FamilyStoreSubscriptionController::class, 'cancelFamily'])->whereNumber('family')->middleware('throttle:10,1');
    Route::get('/admin/family-store-families', [FamilyStoreSubscriptionController::class, 'families']);
    Route::get('/admin/family-subscription-coupons', [FamilyStoreSubscriptionController::class, 'coupons']);
    Route::post('/admin/family-subscription-coupons', [FamilyStoreSubscriptionController::class, 'storeCoupon'])->middleware('throttle:20,1');
    Route::patch('/admin/family-subscription-coupons/{coupon}', [FamilyStoreSubscriptionController::class, 'updateCoupon'])->whereNumber('coupon')->middleware('throttle:20,1');
    Route::get('/admin/family-subscription-coupons/{coupon}/redemptions', [FamilyStoreSubscriptionController::class, 'couponRedemptions'])->whereNumber('coupon');

    // «إدارة الشركاء»: partner accounts, the partner plan, and two separate coupon systems.
    Route::prefix('admin/partners')->group(function (): void {
        $c = \App\Http\Controllers\Api\Admin\PartnerAdminController::class;
        Route::get('/overview', [$c, 'overview']);
        Route::get('/accounts', [$c, 'accounts']);
        Route::get('/archives', [$c, 'archives']);
        Route::patch('/accounts/{partner}', [$c, 'updateAccount'])->whereNumber('partner')->middleware('throttle:30,1');
        Route::get('/accounts/{partner}', [$c, 'showAccount'])->whereNumber('partner');
        Route::patch('/accounts/{partner}/profile', [$c, 'updateProfile'])->whereNumber('partner')->middleware('throttle:30,1');
        Route::post('/accounts/{partner}/extend', [$c, 'extendSubscription'])->whereNumber('partner')->middleware('throttle:20,1');
        Route::post('/accounts/{partner}/reset-cashier-pin', [$c, 'resetCashierPin'])->whereNumber('partner')->middleware('throttle:10,1');
        Route::post('/accounts/{partner}/logout-all', [$c, 'logoutAll'])->whereNumber('partner')->middleware('throttle:10,1');
        Route::get('/subscriptions', [$c, 'subscriptions']);
        Route::get('/plan', [$c, 'plan']);
        Route::patch('/plan', [$c, 'updatePlan'])->middleware('throttle:20,1');
        Route::get('/subscription-coupons', [$c, 'subscriptionCoupons']);
        Route::post('/subscription-coupons', [$c, 'storeSubscriptionCoupon'])->middleware('throttle:20,1');
        Route::patch('/subscription-coupons/{coupon}', [$c, 'updateSubscriptionCoupon'])->whereNumber('coupon')->middleware('throttle:30,1');
        Route::post('/subscription-coupons/{coupon}/status', [$c, 'subscriptionCouponStatus'])->whereNumber('coupon')->middleware('throttle:30,1');
        Route::get('/subscription-coupons/{coupon}/redemptions', [$c, 'subscriptionCouponRedemptions'])->whereNumber('coupon');
        Route::get('/store-coupons', [$c, 'storeCoupons']);
        Route::get('/store-coupons/{coupon}', [$c, 'showStoreCoupon'])->whereNumber('coupon');
        Route::post('/store-coupons/{coupon}/{action}', [$c, 'storeCouponAction'])->whereNumber('coupon')
            ->where('action', 'approve|edit|reject|request_changes|suspend|reactivate|archive')->middleware('throttle:60,1');
        Route::get('/audits', [$c, 'audits']);
        // Governance: the agency contracts each partner issues to its families.
        Route::get('/agency', [$c, 'agencyOverview']);
        Route::get('/agency/{partner}', [$c, 'agencyForPartner'])->whereNumber('partner');
        Route::get('/agency/signatures/{signature}', [$c, 'agencySignature'])->whereNumber('signature');
    });
    // «على كيفك» operations.
    $kefAdmin = \App\Http\Controllers\Api\Admin\CustomRequestAdminController::class;
    Route::get('/admin/custom-requests', [$kefAdmin, 'index'])->middleware('permission:orders.view');
    Route::match(['get', 'patch'], '/admin/custom-requests/settings', [$kefAdmin, 'settings'])->middleware('permission:orders.edit');
    Route::get('/admin/custom-requests/{customRequest}', [$kefAdmin, 'show'])->whereNumber('customRequest')->middleware('permission:orders.view');
    Route::get('/admin/custom-requests/{customRequest}/candidates', [$kefAdmin, 'candidates'])->whereNumber('customRequest')->middleware('permission:orders.edit');
    Route::post('/admin/custom-requests/{customRequest}/stores', [$kefAdmin, 'addStore'])->whereNumber('customRequest')->middleware('permission:orders.edit');
    Route::post('/admin/custom-requests/{customRequest}/stores/{store}/remove', [$kefAdmin, 'removeStore'])->whereNumber('customRequest')->whereNumber('store')->middleware('permission:orders.edit');
    Route::post('/admin/custom-requests/{customRequest}/replace-store', [$kefAdmin, 'replaceStore'])->whereNumber('customRequest')->middleware('permission:orders.edit');
    Route::post('/admin/custom-requests/{customRequest}/close', [$kefAdmin, 'close'])->whereNumber('customRequest')->middleware('permission:orders.edit');
    Route::post('/admin/custom-requests/{customRequest}/adjustments/{index}/done', [$kefAdmin, 'adjustmentDone'])->whereNumber('customRequest')->whereNumber('index')->middleware('permission:orders.edit');
    Route::post('/admin/custom-requests/{customRequest}/external-driver', [$kefAdmin, 'externalDriver'])->whereNumber('customRequest')->middleware('permission:orders.edit');
    Route::get('/admin/orders/{order}/schedule-contacts', [\App\Http\Controllers\Api\Admin\OrderScheduleContactController::class, 'index'])->middleware('permission:orders.view');
    Route::post('/admin/orders/{order}/schedule-contacts', [\App\Http\Controllers\Api\Admin\OrderScheduleContactController::class, 'store'])->middleware('permission:orders.edit');
    Route::post('/admin/orders/{order}/family-apology/withdraw', [\App\Http\Controllers\Api\App\OrderPreparationDecisionController::class, 'adminWithdraw'])->whereNumber('order')->middleware('permission:orders.edit');
    Route::patch('/admin/orders/{order}/schedule', [\App\Http\Controllers\Api\Admin\OrderScheduleContactController::class, 'updateSchedule'])->middleware('permission:orders.edit');
    Route::patch('/admin/control-center/{section}', [ControlCenterController::class, 'update']);
    Route::post('/admin/control-center/actions/{action}', [ControlCenterController::class, 'action']);

    /*
    |--------------------------------------------------------------------------
    | Current Authenticated User
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/v1/app/driver/dashboard',
        [RoleDashboardController::class, 'driver'],
    );

    Route::get(
        '/v1/app/family/dashboard',
        [RoleDashboardController::class, 'family'],
    );

    Route::patch(
        '/v1/app/family/availability',
        [RoleDashboardController::class, 'familyAvailability'],
    )->middleware('throttle:20,1');

    Route::get(
        '/v1/app/{role}/portal/contract/pdf',
        [RolePortalController::class, 'contractPdf'],
    )->whereIn('role', ['family', 'driver', 'partner', 'marketer']);

    Route::post(
        '/v1/app/{role}/portal/contract/pdf',
        [RolePortalController::class, 'archiveContractPdf'],
    )
        ->whereIn('role', ['family', 'driver', 'partner', 'marketer'])
        ->middleware('throttle:10,1');

    Route::get(
        '/v1/app/{role}/portal/{module}',
        [RolePortalController::class, 'show'],
    )->whereIn('role', ['family', 'driver', 'partner', 'marketer']);

    Route::post(
        '/v1/app/{role}/portal/{module}',
        [RolePortalController::class, 'store'],
    )
        ->whereIn('role', ['family', 'driver', 'partner', 'marketer'])
        ->middleware('throttle:10,1');

    Route::prefix('admin/role-portal')->group(function (): void {
        Route::get('/', [RolePortalAdminController::class, 'index'])
            ->middleware('permission:governance.view');
        Route::post('/', [RolePortalAdminController::class, 'store'])
            ->middleware('permission:governance.approve');
        Route::patch('/{record}', [RolePortalAdminController::class, 'update'])
            ->middleware('permission:governance.approve');
        Route::delete('/{record}', [RolePortalAdminController::class, 'destroy'])
            ->middleware('permission:governance.approve');
    });

    Route::get(
        '/delivery/orders/{order}/journey',
        [OrderJourneyAdminController::class, 'journey'],
    );

    /* ZAD_FINAL_DELIVERY_V2 */
    Route::patch(
        '/delivery/orders/{order}/feedback/{feedback}',
        [OrderJourneyAdminController::class, 'updateFeedback'],
    )->middleware('throttle:30,1');

    Route::get(
        '/admin/journey-retention-settings',
        [OrderJourneyAdminController::class, 'settings'],
    );

    Route::put(
        '/admin/journey-retention-settings',
        [OrderJourneyAdminController::class, 'updateSettings'],
    );

    Route::post(
        '/delivery/orders/{order}/retention/hold',
        [OrderJourneyAdminController::class, 'hold'],
    );

    Route::post(
        '/delivery/orders/{order}/retention/release',
        [OrderJourneyAdminController::class, 'release'],
    );

    Route::post(
        '/delivery/orders/{order}/retention/extend',
        [OrderJourneyAdminController::class, 'extend'],
    );

    Route::post(
        '/delivery/orders/{order}/retention/schedule-at',
        [OrderJourneyAdminController::class, 'scheduleAt'],
    );

    Route::post(
        '/delivery/orders/{order}/retention/purge',
        [OrderJourneyAdminController::class, 'purge'],
    );

    Route::post(
        '/delivery/orders/retention/bulk',
        [OrderJourneyAdminController::class, 'bulk'],
    );
    
    Route::prefix('v1/app/family')->middleware(\App\Http\Middleware\KeepCashierSession::class)->group(function (): void {
        Route::get('/overview', [FamilyOrderController::class, 'overview']);
        // «على كيفك»: family side.
        $fk = \App\Http\Controllers\Api\App\FamilyCustomRequestController::class;
        Route::get('/custom-requests', [$fk, 'index']);
        Route::match(['get', 'patch'], '/custom-requests/settings', [$fk, 'settings']);
        Route::get('/custom-requests/{customRequest}', [$fk, 'show'])->whereNumber('customRequest');
        Route::post('/custom-requests/{customRequest}/offer', [$fk, 'offer'])->whereNumber('customRequest')->middleware('throttle:30,1');
        Route::post('/custom-requests/{customRequest}/decline', [$fk, 'decline'])->whereNumber('customRequest');
        Route::post('/custom-requests/{customRequest}/messages', [$fk, 'send'])->whereNumber('customRequest')->middleware('throttle:40,1');
        Route::get('/orders', [FamilyOrderController::class, 'index']);
        // Family answers besides «ready» and «live»: switched from the dashboard (orders_sales).
        Route::get('/preparation-options',
            [\App\Http\Controllers\Api\App\OrderPreparationDecisionController::class, 'options']);
        Route::post('/orders/{order}/preparation-decision',
            [\App\Http\Controllers\Api\App\OrderPreparationDecisionController::class, 'familyRequest'])
            ->middleware('throttle:10,1,family-decision');

        Route::get('/orders/{order}', [FamilyOrderController::class, 'show']);
        Route::get('/receipts', [\App\Http\Controllers\Api\Receipts\FamilySaleReceiptController::class, 'index']);
        Route::get('/cashier/screens', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'index']);
        Route::post('/cashier/screens/claim', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'claim'])->middleware('throttle:20,1');
        Route::patch('/cashier/screens/{device}', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'update'])->whereNumber('device');
        Route::delete('/cashier/screens/{device}', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'destroy'])->whereNumber('device');
        Route::get('/cashier/tax', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'tax']);
        Route::put('/cashier/tax', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'saveTax'])->middleware('throttle:20,1');
        Route::get('/cashier/menu', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'menu']);
        Route::put('/cashier/menu', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'saveMenu'])->middleware('throttle:30,1');
        Route::get('/cashier/staff', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'index']);
        Route::post('/cashier/staff', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'store'])->middleware('throttle:20,1');
        Route::patch('/cashier/staff/{member}', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'update'])->whereNumber('member')->middleware('throttle:30,1');
        Route::delete('/cashier/staff/{member}', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'destroy'])->whereNumber('member');
        Route::post('/cashier/staff/{member}/invite', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'invite'])->whereNumber('member')->middleware('throttle:20,1');
        Route::post('/cashier/devices', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'linkDevice'])->middleware('throttle:10,1');
        Route::post('/cashier/link-codes', [\App\Http\Controllers\Api\App\DeviceLinkController::class, 'create'])->middleware('throttle:20,1');
        Route::get('/cashier/link-codes/{code}', [\App\Http\Controllers\Api\App\DeviceLinkController::class, 'status'])->middleware('throttle:120,1');
        Route::delete('/cashier/devices/{device}', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'unlinkDevice'])->whereNumber('device');
        Route::get('/cashier/product-sales', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'productSales'])->middleware('throttle:30,1');
        Route::get('/cashier/staff-sales', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'sales'])->middleware('throttle:30,1');
        Route::get('/cashier/products', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'products']);
        Route::get('/cashier/family-goods', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'index']);
        Route::post('/cashier/family-goods/sales', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'sell'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
        Route::post('/cashier/family-goods/merged-sales', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'sellMerged'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
        Route::post('/cashier/family-goods/company-sales', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'sellCompany'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
        Route::get('/cashier/family-goods/merged', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'mergedIndex'])->middleware('throttle:60,1');
        Route::get('/cashier/family-goods/merged/{key}', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'mergedShow'])->middleware('throttle:60,1');
        Route::post('/cashier/family-goods/merged/{merged}/returns', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'mergedReturn'])->whereNumber('merged')->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
        Route::get('/cashier/family-goods/invoice', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'cashierFind']);
        Route::post('/cashier/family-goods/sales/{sale}/returns', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'cashierStore'])->whereNumber('sale')->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
        Route::get('/cashier/shift', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'currentShift']);
        Route::post('/cashier/shift/open', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'openShift'])->middleware('throttle:20,1');
        Route::post('/cashier/shift/close', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'closeShift'])->middleware('throttle:20,1');
        Route::get('/cashier', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'status']);
        Route::post('/cashier/launch-offer', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'claimLaunchOffer'])->middleware('throttle:5,1');
        Route::get('/cashier/owner-dashboard', \App\Http\Controllers\Api\App\OwnerDashboardController::class)->middleware('throttle:60,1');
        // «زاد AI»: the owner's assistant (store from the signed-in context only).
        Route::get('/cashier/zad-ai', [\App\Http\Controllers\Api\App\ZadAiController::class, 'index'])->middleware('throttle:60,1');
        Route::post('/cashier/zad-ai/ask', [\App\Http\Controllers\Api\App\ZadAiController::class, 'ask'])->middleware('throttle:30,1');
        Route::delete('/cashier/zad-ai', [\App\Http\Controllers\Api\App\ZadAiController::class, 'clear'])->middleware('throttle:10,1');
        Route::post('/cashier/zad-ai/unlock', [\App\Http\Controllers\Api\App\ZadAiController::class, 'unlock'])->middleware('throttle:10,1');
        Route::get('/cashier/zad-ai/receipts', [\App\Http\Controllers\Api\App\ZadAiController::class, 'receipts'])->middleware('throttle:30,1');
        Route::match(['get', 'put'], '/cashier/zad-ai/settings', [\App\Http\Controllers\Api\App\ZadAiController::class, 'settings'])->middleware('throttle:30,1');
        Route::post('/cashier/zad-ai/offer', [\App\Http\Controllers\Api\App\ZadAiController::class, 'offer'])->middleware('throttle:20,1');
        Route::get('/cashier/zatca', [\App\Http\Controllers\Api\App\ZatcaController::class, 'show']);
        Route::put('/cashier/zatca/profile', [\App\Http\Controllers\Api\App\ZatcaController::class, 'saveProfile'])->middleware('throttle:20,1');
        Route::post('/cashier/zatca/onboard', [\App\Http\Controllers\Api\App\ZatcaController::class, 'onboard'])->middleware('throttle:6,1');
        Route::post('/cashier/zatca/retry', [\App\Http\Controllers\Api\App\ZatcaController::class, 'retry'])->middleware('throttle:10,1');
        // «دفتر الآجل».
        Route::get('/cashier/couriers', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'show'])->middleware('throttle:120,1');
        Route::post('/cashier/couriers/quote', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'quote'])->middleware('throttle:60,1');
        Route::put('/cashier/couriers/place', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'place'])->middleware('throttle:20,1');
        Route::post('/cashier/couriers/topups', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'topup'])->middleware('throttle:10,1');
        Route::post('/cashier/couriers/{job}/release', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'release'])->whereNumber('job')->middleware('throttle:30,1');
        Route::post('/cashier/couriers/{job}/cancel', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'cancel'])->whereNumber('job')->middleware('throttle:30,1');
        Route::get('/cashier/customers', [\App\Http\Controllers\Api\App\CashierCustomerController::class, 'index'])->middleware('throttle:240,1');
        Route::post('/cashier/places/resolve', [\App\Http\Controllers\Api\App\CashierCustomerController::class, 'place'])->middleware('throttle:30,1');
        Route::get('/cashier/credit', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'index'])->middleware('throttle:120,1');
        Route::post('/cashier/credit/customers', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'save'])->middleware('throttle:30,1');
        Route::get('/cashier/credit/customers/{customer}', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'show'])->whereNumber('customer')->middleware('throttle:120,1');
        Route::patch('/cashier/credit/customers/{customer}', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'save'])->whereNumber('customer')->middleware('throttle:30,1');
        Route::post('/cashier/credit/customers/{customer}/payments', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'pay'])->whereNumber('customer')->middleware('throttle:60,1');
        Route::post('/cashier/credit/customers/{customer}/adjust', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'adjust'])->whereNumber('customer')->middleware('throttle:30,1');
        Route::post('/cashier/credit/entries/{entry}/reverse', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'reverse'])->whereNumber('entry')->middleware('throttle:30,1');
        // «وضع المعارض».
        Route::get('/cashier/bazaars', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'index'])->middleware('throttle:120,1');
        Route::post('/cashier/bazaars', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/cashier/bazaars/{bazaar}', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'show'])->whereNumber('bazaar')->middleware('throttle:120,1');
        Route::post('/cashier/bazaars/{bazaar}/costs', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'cost'])->whereNumber('bazaar')->middleware('throttle:30,1');
        Route::post('/cashier/bazaars/{bazaar}/close', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'close'])->whereNumber('bazaar')->middleware('throttle:20,1');
        // «طبخة اليوم».
        Route::get('/cashier/daily-cook', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'index'])->middleware('throttle:120,1');
        Route::post('/cashier/daily-cook', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'store'])->middleware('throttle:60,1');
        Route::post('/cashier/daily-cook/close', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'close'])->middleware('throttle:20,1');
        Route::patch('/cashier/daily-cook/{cook}', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'update'])->whereNumber('cook')->middleware('throttle:60,1');
        Route::delete('/cashier/daily-cook/products/{product}', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'release'])->whereNumber('product')->middleware('throttle:60,1');
        // «طلبات الكميات».
        Route::get('/cashier/bulk-orders', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'index'])->middleware('throttle:120,1');
        Route::post('/cashier/bulk-orders', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'store'])->middleware('throttle:30,1');
        Route::post('/cashier/bulk-orders/{order}/payments', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'pay'])->whereNumber('order')->middleware('throttle:60,1');
        Route::post('/cashier/bulk-orders/{order}/deliver', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'deliver'])->whereNumber('order')->middleware('throttle:30,1');
        Route::post('/cashier/bulk-orders/{order}/cancel', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'cancel'])->whereNumber('order')->middleware('throttle:30,1');
        Route::get('/cashier/recent-sales', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'recent'])->middleware('throttle:60,1');
        Route::get('/cashier/returns-report', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'report'])->middleware('throttle:30,1');
        Route::get('/cashier/receipts/{receipt}/returnable', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'returnable'])->whereNumber('receipt');
        Route::post('/cashier/receipts/{receipt}/returns', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'store'])->whereNumber('receipt')->middleware('throttle:30,1');
        Route::match(['get', 'put'], '/cashier/owner-title', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'ownerTitle'])->middleware('throttle:60,1');
        Route::get('/cashier/receipt-style', [\App\Http\Controllers\Api\App\ReceiptStyleController::class, 'show']);
        Route::put('/cashier/receipt-style', [\App\Http\Controllers\Api\App\ReceiptStyleController::class, 'save'])->middleware('throttle:30,1');
        Route::get('/cashier/batches', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'index']);
        Route::post('/cashier/batches', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'store'])->middleware('throttle:60,1');
        Route::get('/cashier/batches/live', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'live'])->middleware('throttle:240,1,cashier-live');
        Route::post('/cashier/batches/{batch}/approve', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'approve'])->whereNumber('batch');
        Route::post('/cashier/batches/{batch}/reject', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'reject'])->whereNumber('batch');
        Route::get('/cashier/batches/{batch}/photo', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'photo'])->whereNumber('batch');
        Route::get('/cashier/operations-settings', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'settings']);
        Route::put('/cashier/operations-settings', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'saveSettings']);
        Route::post('/cashier/sales', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'sell'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
        Route::get('/cashier/display', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'display'])->middleware('throttle:90,1');
        Route::get('/cashier/day', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'day']);
        Route::get('/cashier/inventory', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'inventory']);
        Route::get('/cashier/inventory/export', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'exportInventory'])->middleware('throttle:10,1');
        Route::patch('/cashier/products/{product}/stock', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'updateStock'])->whereNumber('product');
        Route::put('/cashier/products/{product}/pricing', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'savePricing'])->whereNumber('product')->middleware('throttle:60,1');
        Route::put('/cashier/products/{product}/recipe', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'saveRecipe'])->whereNumber('product');
        Route::post('/cashier/materials', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'saveMaterial']);
        Route::patch('/cashier/materials/{material}', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'saveMaterial'])->whereNumber('material');
        Route::delete('/cashier/materials/{material}', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'deleteMaterial'])->whereNumber('material');
        Route::get('/cashier/materials/{material}/prices', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'materialPrices'])->whereNumber('material');
        Route::post('/cashier/productions', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'produce'])->middleware('throttle:60,1');
        Route::get('/cashier/waste', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'waste']);
        Route::put('/cashier/waste', [\App\Http\Controllers\Api\App\FamilyCashierController::class, 'saveWasteTolerance']);
        Route::get('/cashier/loyalty', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'loyalty']);
        Route::put('/cashier/loyalty', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'saveLoyalty'])->middleware('throttle:30,1');
        Route::get('/cashier/loyalty/lookup', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'lookup'])->middleware('throttle:120,1');
        Route::match(['get', 'put'], '/cashier/loyalty/card', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'loyaltyCard'])->middleware('throttle:60,1');
        Route::get('/cashier/orders', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'orders'])->middleware('throttle:120,1');
        Route::match(['get', 'put'], '/cashier/google-reviews', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'reviews'])->middleware('throttle:30,1');
        Route::match(['get', 'put'], '/cashier/pager/tone', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'pagerTone'])->middleware('throttle:30,1');
        Route::patch('/cashier/orders/{receipt}', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'orderStatus'])->whereNumber('receipt')->middleware('throttle:120,1');
        Route::get('/cashier/self-orders', [\App\Http\Controllers\Api\App\CashierSelfOrderController::class, 'index'])->middleware('throttle:240,1');
        Route::patch('/cashier/self-orders/{order}', [\App\Http\Controllers\Api\App\CashierSelfOrderController::class, 'update'])->whereNumber('order')->middleware('throttle:120,1');
        Route::put('/cashier/self-orders/settings', [\App\Http\Controllers\Api\App\CashierSelfOrderController::class, 'settings'])->middleware('throttle:30,1');
        Route::get('/cashier/attendance', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'attendance']);
        Route::get('/cashier/expenses', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'expenses']);
        Route::post('/cashier/expenses', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'storeExpense'])->middleware('throttle:60,1');
        Route::delete('/cashier/expenses/{expense}', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'deleteExpense'])->whereNumber('expense');
        Route::post('/cashier/expenses/{expense}/finish', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'finishExpense'])->whereNumber('expense')->middleware('throttle:30,1');
        Route::get('/cashier/profit', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'profit'])->middleware('throttle:30,1');
        // «فواتير المشتريات والمصروفات» (photographed) and «الملف الضريبي والمحاسبي».
        Route::get('/cashier/bills', [\App\Http\Controllers\Api\App\CashierBillController::class, 'index']);
        Route::post('/cashier/bills', [\App\Http\Controllers\Api\App\CashierBillController::class, 'store'])->middleware('throttle:60,1');
        Route::put('/cashier/bills/settings', [\App\Http\Controllers\Api\App\CashierBillController::class, 'settings'])->middleware('throttle:20,1');
        Route::post('/cashier/bills/{bill}/decision', [\App\Http\Controllers\Api\App\CashierBillController::class, 'decide'])->whereNumber('bill')->middleware('throttle:60,1');
        Route::get('/cashier/bills/{bill}/photo', [\App\Http\Controllers\Api\App\CashierBillController::class, 'photo'])->whereNumber('bill')->middleware('throttle:240,1');
        // «شاشتك في جوالك»: the counters' QR stickers (owner) and the live cart.
        Route::get('/cashier/mirror/stations', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'index']);
        Route::post('/cashier/mirror/stations', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'create'])->middleware('throttle:20,1');
        Route::patch('/cashier/mirror/stations/{station}', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'update'])->whereNumber('station')->middleware('throttle:30,1');
        Route::delete('/cashier/mirror/stations/{station}', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'destroy'])->whereNumber('station');
        Route::get('/cashier/mirror/stations/{station}/sticker', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'sticker'])->whereNumber('station')->middleware('throttle:20,1');
        Route::put('/cashier/mirror/stations/{station}/cart', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'cart'])->whereNumber('station')->middleware('throttle:240,1');
        Route::get('/cashier/tax-file', [\App\Http\Controllers\Api\App\CashierArchiveController::class, 'status']);
        Route::post('/cashier/tax-file/jobs', [\App\Http\Controllers\Api\App\CashierArchiveController::class, 'request'])->middleware('throttle:10,1');
        Route::get('/cashier/tax-file/jobs/{job}', [\App\Http\Controllers\Api\App\CashierArchiveController::class, 'job'])->whereNumber('job');
        Route::get('/cashier/tax-file/jobs/{job}/link', [\App\Http\Controllers\Api\App\CashierArchiveController::class, 'link'])->whereNumber('job')->middleware('throttle:30,1');
        Route::get('/cashier/tax-file/jobs/{job}/file', [\App\Http\Controllers\Api\App\CashierArchiveController::class, 'file'])->whereNumber('job')->middleware('throttle:10,1');
        Route::get('/cashier/supply', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'overview']);
        Route::post('/cashier/suppliers', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveSupplier'])->middleware('throttle:60,1');
        Route::patch('/cashier/suppliers/{supplier}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveSupplier'])->whereNumber('supplier');
        Route::delete('/cashier/suppliers/{supplier}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'deleteSupplier'])->whereNumber('supplier');
        Route::get('/cashier/suppliers/{supplier}/statement', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'statement'])->whereNumber('supplier');
        Route::post('/cashier/suppliers/{supplier}/payments', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'pay'])->whereNumber('supplier')->middleware('throttle:60,1');
        Route::get('/cashier/purchases', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'purchases']);
        Route::post('/cashier/purchases', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'storePurchase'])->middleware('throttle:60,1');
        Route::patch('/cashier/purchases/{purchase}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'updatePurchase'])->whereNumber('purchase');
        Route::post('/cashier/purchases/{purchase}/receive', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'receive'])->whereNumber('purchase')->middleware('throttle:60,1');
        Route::post('/cashier/purchases/{purchase}/cancel', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'cancelPurchase'])->whereNumber('purchase');
        Route::get('/cashier/reorder', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'reorder']);
        Route::post('/cashier/reorder', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'reorder'])->middleware('throttle:20,1');
        Route::patch('/cashier/materials/{material}/supply', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'materialSupply'])->whereNumber('material');
        Route::post('/cashier/branches', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveBranch'])->middleware('throttle:30,1');
        Route::patch('/cashier/branches/{branch}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveBranch'])->whereNumber('branch');
        Route::delete('/cashier/branches/{branch}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'deleteBranch'])->whereNumber('branch');
        Route::get('/cashier/branches/{branch}/stock', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'branchStock'])->whereNumber('branch');
        Route::put('/cashier/branches/{branch}/par-levels', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'parLevels'])->whereNumber('branch');
        Route::patch('/cashier/devices/{device}/branch', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'assignDevice'])->whereNumber('device');
        Route::get('/cashier/transfers', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'transfers']);
        Route::post('/cashier/transfers', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'storeTransfer'])->middleware('throttle:60,1');
        Route::post('/cashier/transfers/{transfer}/complete', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'completeTransfer'])->whereNumber('transfer')->middleware('throttle:60,1');
        Route::post('/cashier/transfers/{transfer}/cancel', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'cancelTransfer'])->whereNumber('transfer');
        Route::get('/cashier/refill', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'refill']);
        Route::post('/cashier/refill', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'refill'])->middleware('throttle:20,1');
        Route::get('/receipts/{receipt}/pdf', [\App\Http\Controllers\Api\Receipts\FamilySaleReceiptController::class, 'pdf'])->whereNumber('receipt')->middleware('throttle:30,1');
        Route::post('/orders/{order}/transition', [FamilyOrderController::class, 'transition']);
        Route::post('/orders/{order}/schedule-decision', [FamilyOrderController::class, 'scheduleDecision']);
        Route::post(
            '/orders/{order}/ready-proof',
            [FamilyOrderController::class, 'readyProof'],
        )->middleware('throttle:10,1');

        Route::get('/sales', [\App\Http\Controllers\Api\App\FamilySalesController::class, 'show']);
        Route::get('/sales/export', [\App\Http\Controllers\Api\App\FamilySalesController::class, 'export'])->middleware('throttle:10,1');
        Route::get('/products', [FamilyProductController::class, 'index']);
        Route::post('/products', [FamilyProductController::class, 'store'])
            ->middleware('throttle:10,1');
        Route::put('/products/{product}', [FamilyProductController::class, 'update']);
        Route::post('/products/{product}/featured', [FamilyProductController::class, 'featured'])->middleware('throttle:30,1');
        Route::patch(
            '/products/{product}/availability',
            [FamilyProductController::class, 'availability'],
        );
        Route::get(
                    '/orders/{order}/messages',
                   [OrderChatController::class, 'familyIndex'],
       );

        Route::post(
               '/orders/{order}/messages',
              [OrderChatController::class, 'familyStore'],
            )->middleware('throttle:30,1');

        Route::post(
            '/products/{product}/image',
            [FamilyProductController::class, 'uploadImage'],
        )->middleware('throttle:10,1');
        Route::post('/products/{product}/video', [FamilyProductController::class, 'uploadVideo'])->middleware('throttle:10,1');
        Route::post('/products/{product}/video/publish', [FamilyProductController::class, 'publishVideo'])->middleware('throttle:20,1');
        Route::delete('/products/{product}/video', [FamilyProductController::class, 'deleteVideo']);
        Route::delete('/products/{product}', [FamilyProductController::class, 'destroy']);

        Route::post(
            '/orders/{order}/live/start',
            [OrderLiveController::class, 'start'],
        );

        Route::post(
            '/orders/{order}/live/pause',
            [OrderLiveController::class, 'pause'],
        );

        Route::post(
            '/orders/{order}/live/resume',
            [OrderLiveController::class, 'resume'],
        );

        Route::post(
            '/orders/{order}/live/finish',
            [OrderLiveController::class, 'finish'],
        );
    });

    Route::prefix('v1/app/driver')->group(function (): void {
    /*
    |--------------------------------------------------------------------------
    | ظ…ظ„ظپ ط§ظ„ظ…ظ†ط¯ظˆط¨
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/profile',
        [DriverProfileController::class, 'show'],
    );

    Route::get(
             '/orders/{order}/messages',
        [OrderChatController::class, 'driverIndex'],
    );

    Route::post(
         '/orders/{order}/messages',
       [OrderChatController::class, 'driverStore'],
     )->middleware('throttle:30,1');

    Route::post(
        '/profile',
        [DriverProfileController::class, 'store'],
    )->middleware('throttle:5,1');

    Route::get(
        '/profile-fields',
        [DriverProfileController::class, 'fields'],
    );

    /*
    |--------------------------------------------------------------------------
    | ط§ظ„طھظˆظپط± ظˆط§ظ„ظ…ظˆظ‚ط¹
    |--------------------------------------------------------------------------
    */

    Route::patch(
        '/availability',
        [DriverOrderController::class, 'availability'],
    )->middleware('throttle:20,1');

    Route::post(
        '/location',
        [DriverOrderController::class, 'location'],
    )->middleware('throttle:60,1');

    /*
    |--------------------------------------------------------------------------
    | ظ…ظ‡ط§ظ… ط§ظ„ظ…ظ†ط¯ظˆط¨
    |--------------------------------------------------------------------------
    */

    // ZAD_DRIVER_TASK_FIRST_ACCEPT_V1
    Route::get(
        '/task-offers',
        [DriverTaskOfferController::class, 'index'],
    )->middleware('throttle:30,1');
    Route::post(
        '/task-offers/{order}/accept',
        [DriverTaskOfferController::class, 'accept'],
    )->middleware('throttle:20,1');
    Route::post(
        '/task-offers/{order}/decline',
        [DriverTaskOfferController::class, 'decline'],
    )->middleware('throttle:20,1');

    Route::get(
        '/orders',
        [DriverOrderController::class, 'index'],
    );

    Route::get(
        '/orders/{order}',
        [DriverOrderController::class, 'show'],
    );

    Route::post(
        '/orders/{order}/pickup',
        [DriverOrderController::class, 'pickup'],
    )->middleware('throttle:10,1');

    Route::post(
        '/orders/{order}/start-delivery',
        [DriverOrderController::class, 'startDelivery'],
    )->middleware('throttle:20,1');

    Route::post(
        '/orders/{order}/arrive-customer',
        [DriverOrderController::class, 'arriveAtCustomer'],
    )->middleware('throttle:10,1');

    Route::post(
        '/orders/{order}/deliver',
        [DriverOrderController::class, 'deliver'],
    )->middleware('throttle:10,1');

    /* ZAD_DELIVERY_OTP_DRIVER_ROUTE_V1 */
    Route::post(
        '/orders/{order}/verify-delivery-code',
        [DriverOrderController::class, 'verifyDeliveryCode'],
    )->middleware('throttle:5,1');
    });


    Route::get('/me', [AuthController::class, 'me'])
        ->name('api.auth.me');

    Route::post('/auth/logout', [AuthController::class, 'logout'])
        ->name('api.auth.logout');

    Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])
        ->name('api.auth.logout-all');

    Route::put('/profile', [AuthController::class, 'updateProfile'])
        ->name('api.profile.update');

    Route::put('/profile/password', [AuthController::class, 'changePassword'])
        ->name('api.profile.password');

    Route::post('/profile/photo', [AuthController::class, 'uploadProfilePhoto'])
        ->name('api.profile.photo.store');

    Route::delete('/profile/photo', [AuthController::class, 'removeProfilePhoto'])
        ->name('api.profile.photo.destroy');

    Route::get('/system/dictionaries', [SystemDictionaryController::class, 'index']);

    Route::prefix('delivery')->group(function () {
        Route::get('/dashboard', [DeliveryOperationsController::class, 'dashboard']);
        Route::get('/drivers/available', [DeliveryOperationsController::class, 'availableDrivers']);
        Route::post('/drivers/{driver}/location', [DeliveryOperationsController::class, 'updateDriverLocation']);
        Route::post('/orders/{order}/transition', [DeliveryOperationsController::class, 'transition']);
        Route::post('/orders/{order}/assign', [DeliveryOperationsController::class, 'assign']);
        Route::post('/orders/{order}/auto-assign', [DeliveryOperationsController::class, 'autoAssign']);
        Route::get('/orders/{order}/timeline', [DeliveryOperationsController::class, 'timeline']);
        Route::get('/orders/{order}/assignments', [DeliveryOperationsController::class, 'assignments']);
        Route::post('/quote', [DeliveryOperationsController::class, 'quote']);
    });

    Route::get('/job-applications', [\App\Http\Controllers\Api\JobApplicationController::class, 'index'])->middleware('permission:hr.view');
    Route::patch('/job-applications/{application}', [\App\Http\Controllers\Api\JobApplicationController::class, 'update'])->whereNumber('application')->middleware('permission:hr.edit');

    Route::prefix('workforce')->group(function () {
        Route::get('/dashboard', [WorkforceController::class, 'dashboard']);
        Route::get('/employees', [WorkforceController::class, 'employees']);
        Route::post('/employees', [WorkforceController::class, 'storeEmployee']);
        Route::put('/employees/{employee}', [WorkforceController::class, 'updateEmployee']);
        Route::delete('/employees/{employee}', [WorkforceController::class, 'destroyEmployee']);
        Route::get('/tasks', [WorkforceController::class, 'tasks']);
        Route::get('/tasks/{task}/timeline', [WorkforceController::class, 'taskTimeline']);
        Route::post('/tasks/{task}/cancel', [WorkforceController::class, 'cancelTask']);
        Route::post('/tasks/{task}/retry', [WorkforceController::class, 'retryTask']);
        Route::get('/rules', [WorkforceController::class, 'rules']);
        Route::post('/rules/{rule}/run', [WorkforceController::class, 'runRule']);
        Route::get('/events', [WorkforceController::class, 'events']);
    });

    Route::prefix('reports')->group(function () {
        Route::get('/catalog', [ReportController::class, 'catalog']);
        Route::get('/dashboard', [ReportController::class, 'dashboard']);
        Route::get('/{report}', [ReportController::class, 'data']);
        Route::get('/{report}/export', [ReportController::class, 'export']);
    });

    Route::prefix('finance')->group(function () {
        Route::get('/summary', [FinanceController::class, 'summary']);
        Route::get('/providers', [FinanceController::class, 'providers']);
        Route::post('/providers', [FinanceController::class, 'storeProvider']);
        Route::put('/providers/{provider}', [FinanceController::class, 'updateProvider']);
        Route::get('/payments', [FinanceController::class, 'payments']);
        Route::post('/payments', [FinanceController::class, 'storePayment']);
        Route::post('/payments/{payment}/refund', [FinanceController::class, 'refund']);
        Route::get('/commission-rules', [FinanceController::class, 'commissionRules']);
        Route::post('/commission-rules', [FinanceController::class, 'storeCommissionRule']);
        Route::put('/commission-rules/{rule}', [FinanceController::class, 'updateCommissionRule']);
        Route::get('/wallets', [FinanceController::class, 'wallets']);
        Route::post('/wallets/{wallet}/credit', [FinanceController::class, 'creditWallet']);
        Route::post('/wallets/{wallet}/freeze', [FinanceController::class, 'freezeWallet']);
        Route::get('/transactions', [FinanceController::class, 'walletTransactions']);
        Route::get('/payouts', [FinanceController::class, 'payouts']);
        Route::post('/wallets/{wallet}/payouts', [FinanceController::class, 'requestPayout']);
        Route::post('/payouts/{payout}/decision', [FinanceController::class, 'decidePayout']);
        Route::get('/ledger', [FinanceController::class, 'ledger']);
        Route::get('/settlements/settings', [FinanceController::class, 'settlementSettings']);
        Route::put('/settlements/settings', [FinanceController::class, 'updateSettlementSettings']);
        Route::get('/settlements/export', [FinanceController::class, 'exportSettlements']);
        Route::get('/settlements', [FinanceController::class, 'settlements']);
        Route::post('/settlements/{settlement}/release', [FinanceController::class, 'releaseSettlement']);
        Route::post('/settlements/{settlement}/hold', [FinanceController::class, 'holdSettlement']);
        Route::get('/settlements/{settlement}/couriers', [FinanceController::class, 'settlementCouriers']);
        Route::post('/settlements/{settlement}/courier', [FinanceController::class, 'attachSettlementCourier']);
    });
     
    Route::prefix('admin/drivers')->middleware('permission:drivers.manage')->group(function (): void {
        Route::post('/document-upload', [DriverController::class, 'uploadDocument'])
            ->middleware('throttle:30,1');
        Route::get('/stats', [DriverController::class, 'stats']);
        Route::get('/export', [DriverController::class, 'export']);

        Route::get('/', [DriverController::class, 'index']);
        Route::post('/', [DriverController::class, 'store']);

        Route::get(
            '/{driver}',
            [DriverController::class, 'show'],
        );

        Route::match(
            ['put', 'patch'],
            '/{driver}',
            [DriverController::class, 'update'],
        );

        Route::patch(
            '/{driver}/status',
            [DriverController::class, 'changeStatus'],
        );

        Route::delete(
            '/{driver}',
            [DriverController::class, 'destroy'],
        );
    });

    Route::prefix('core')->middleware(\App\Http\Middleware\DenyMarketingPartnerLegacyAccess::class)->group(function () {
        Route::post('/{resource}/bulk', [CoreResourceController::class, 'bulk']);
        Route::post('/{resource}/upload', [CoreResourceController::class, 'upload']);
        Route::get('/{resource}', [CoreResourceController::class, 'index']);
        Route::post('/{resource}', [CoreResourceController::class, 'store']);
        Route::get('/{resource}/{id}', [CoreResourceController::class, 'show'])->whereNumber('id');
        Route::match(['put', 'patch'], '/{resource}/{id}', [CoreResourceController::class, 'update'])->whereNumber('id');
        Route::delete('/{resource}/{id}', [CoreResourceController::class, 'destroy'])->whereNumber('id');
    });

    Route::get('/approvals', [ApprovalRequestController::class, 'index'])->middleware('permission:governance.view');
    Route::post('/approvals', [ApprovalRequestController::class, 'store']);
    Route::post('/approvals/{approvalRequest}/decision', [ApprovalRequestController::class, 'decide'])->middleware('permission:governance.approve');

    Route::post('/platform/{resource}/bulk', [PlatformRecordController::class, 'bulk'])->middleware(\App\Http\Middleware\DenyMarketingPartnerLegacyAccess::class);
    Route::apiResource('/platform/{resource}', PlatformRecordController::class)->parameters(['{resource}' => 'record'])->middleware(\App\Http\Middleware\DenyMarketingPartnerLegacyAccess::class);

    Route::get('/digital-employees', [DigitalEmployeeController::class, 'index']);
    Route::post('/digital-employees', [DigitalEmployeeController::class, 'store']);
    Route::get('/digital-employees/{digitalEmployee}', [DigitalEmployeeController::class, 'show']);
    Route::put('/digital-employees/{digitalEmployee}', [DigitalEmployeeController::class, 'update']);
    Route::delete('/digital-employees/{digitalEmployee}', [DigitalEmployeeController::class, 'destroy']);
    Route::post('/digital-employees/{digitalEmployee}/tasks', [DigitalEmployeeController::class, 'addTask']);
    Route::post('/digital-employee-tasks/{task}/run', [DigitalEmployeeController::class, 'runTask']);
    Route::post('/digital-employee-tasks/{task}/approval', [DigitalEmployeeController::class, 'approveTask']);
    Route::post('/digital-employees/{digitalEmployee}/rules', [DigitalEmployeeController::class, 'addRule']);
    Route::post('/automation-rules/{rule}/toggle', [DigitalEmployeeController::class, 'toggleRule']);

    Route::prefix('admin/ideas')->middleware(['sponsored.owner', 'throttle:60,1,admin-ideas'])->group(function (): void {
        $c = \App\Http\Controllers\Api\Admin\PlatformIdeaController::class;
        Route::get('/', [$c, 'index']);
        Route::post('/', [$c, 'store']);
        Route::patch('/{idea}', [$c, 'update'])->whereNumber('idea');
    });
    Route::prefix('admin/company')->middleware(['sponsored.owner', 'throttle:90,1,admin-company'])->group(function (): void {
        $c = \App\Http\Controllers\Api\Admin\CompanyBrainController::class;
        Route::get('/', [$c, 'index']);
        Route::patch('/', [$c, 'update']);
        Route::get('/brief', [$c, 'brief']);
        Route::post('/ask', [$c, 'ask']);
        Route::patch('/findings/{finding}', [$c, 'decide'])->whereNumber('finding');
        Route::post('/leads', [$c, 'storeLeads']);
        Route::patch('/leads/{lead}', [$c, 'updateLead'])->whereNumber('lead');
        Route::post('/news/read', [$c, 'readNews'])->middleware('throttle:6,1,admin-company-news');
        Route::delete('/news/{news}', [$c, 'hideNews'])->whereNumber('news');
    });

    Route::prefix('digital-workgroup')->middleware(\App\Http\Middleware\RequireSponsoredCouponOwner::class)
        ->controller(\App\Http\Controllers\Api\DigitalWorkgroupController::class)
        ->group(function (): void {
            Route::get('/', 'index');
            Route::post('/messages', 'store');
            Route::post('/replies', 'reply')->middleware('throttle:12,1');
            Route::post('/tasks/{digitalEmployee}', 'createTask')->whereNumber('digitalEmployee');
        });

    /*
    |--------------------------------------------------------------------------
    | Product Image Upload
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/admin/products/{product}/image',
        [ProductImageController::class, 'store'],
    )->name('api.admin.products.image.store');

    Route::delete(
        '/admin/products/{product}/image',
        [ProductImageController::class, 'destroy'],
    )->name('api.admin.products.image.destroy');

    // The platform's own clip for a family's product: uploaded, watched, then published in «يتجهز الحين».
    Route::controller(\App\Http\Controllers\Api\Admin\ProductVideoController::class)
        ->prefix('/admin/products/{product}/video')->whereNumber('product')->group(function (): void {
            Route::post('/', 'store')->middleware('throttle:20,1');
            Route::post('/publish', 'publish');
            Route::delete('/', 'destroy');
        });


    /*
    |--------------------------------------------------------------------------
    | Product Field Settings
    |--------------------------------------------------------------------------
    |
    | ط¥ط¯ط§ط±ط© ط§ظ„ط­ظ‚ظˆظ„ ظ…طھط§ط­ط© ظپظ‚ط· ظ„ظ„ظ…ط³طھط®ط¯ظ… ط§ظ„ظ…طµط§ط¯ظ‚ ط¹ظ„ظٹظ‡طŒ ظˆظٹظ…ظƒظ† ظ„ط§ط­ظ‚ظ‹ط§
    | ط±ط¨ط·ظ‡ط§ ط¨طµظ„ط§ط­ظٹط© products.fields.manage ط£ظˆ products.fields.view.
    |
    */

    Route::get(
        '/admin/product-fields',
        [ProductFieldSettingController::class, 'index'],
    )->name('api.admin.product-fields.index');

    Route::put(
        '/admin/product-fields',
        [ProductFieldSettingController::class, 'update'],
    )
        ->middleware('permission:products.fields.manage')
        ->name('api.admin.product-fields.update');

    /*
    |--------------------------------------------------------------------------
    | Productive Families Management
    |--------------------------------------------------------------------------
    |
    | ظ…ط³ط§ط±ط§طھ ط¥ط¯ط§ط±ط© ط§ظ„ط£ط³ط± ط§ظ„ظ…ظ†طھط¬ط© ط§ظ„ظ…طھظˆط§ظپظ‚ط© ظ…ط¹ طµظپط­ط© React.
    |
    */

    Route::prefix('admin/families')->group(function () {
        Route::get('/stats', [ProductiveFamilyController::class, 'stats'])->middleware('permission:families.view');
        Route::get('/export', [ProductiveFamilyController::class, 'export'])->middleware('permission:families.view');

        Route::get('/', [ProductiveFamilyController::class, 'index'])->middleware('permission:families.view');
        Route::post('/', [ProductiveFamilyController::class, 'store'])->middleware('permission:families.create');
        Route::get('/{family}/contract', [ProductiveFamilyController::class, 'contract'])->middleware('permission:families.view');
        Route::get('/{family}/contract/pdf', [ProductiveFamilyController::class, 'downloadContractPdf'])->middleware('permission:families.view');
        Route::match(
            ['put', 'patch'],
            '/{family}',
            [ProductiveFamilyController::class, 'update'],
        )->middleware('permission:families.edit');

        Route::patch(
            '/{family}/status',
            [ProductiveFamilyController::class, 'changeStatus'],
        )->middleware('permission:families.edit');

        Route::delete(
            '/{family}',
            [ProductiveFamilyController::class, 'destroy'],
        )->middleware('permission:families.edit');
    });

    /*
    |--------------------------------------------------------------------------
    | Stores Management
    |--------------------------------------------------------------------------
    */

    Route::prefix('admin/stores')->group(function () {
        Route::get('/', [StoreController::class, 'index'])->middleware('permission:stores.view');
        Route::post('/', [StoreController::class, 'store'])->middleware('permission:stores.create');

        Route::post('/logo', [StoreController::class, 'uploadLogo'])->middleware('permission:stores.edit');

        Route::get('/{store}', [StoreController::class, 'show'])->middleware('permission:stores.view');

        Route::match(
            ['put', 'patch'],
            '/{store}',
            [StoreController::class, 'update'],
        )->middleware('permission:stores.edit');

        Route::patch(
            '/{store}/status',
            [StoreController::class, 'changeStatus'],
        )->middleware('permission:stores.edit');

        Route::patch(
            '/{store}/open-status',
            [StoreController::class, 'updateOpenStatus'],
        )->middleware('permission:stores.edit');

        Route::delete(
            '/{store}',
            [StoreController::class, 'destroy'],
        )->middleware('permission:stores.edit');
    });

    /*
    |--------------------------------------------------------------------------
    | Branding Management
    |--------------------------------------------------------------------------
    |
    | ط¥ط¯ط§ط±ط© ظ‡ظˆظٹط© ط§ظ„ظ…ظ†طµط© ظˆطµظپط­ط© طھط³ط¬ظٹظ„ ط§ظ„ط¯ط®ظˆظ„.
    |
    */

    Route::prefix('branding')
        ->name('api.branding.')
        ->group(function () {
            Route::put('/', [BrandingSettingController::class, 'update'])
                ->name('update');

            Route::post('/logo', [BrandingSettingController::class, 'uploadLogo'])
                ->name('logo.upload');

            Route::delete('/logo', [BrandingSettingController::class, 'removeLogo'])
                ->name('logo.remove');

            Route::post('/login-background', [
                BrandingSettingController::class,
                'uploadLoginBackground',
            ])->name('login-background.upload');

            Route::delete('/login-background', [
                BrandingSettingController::class,
                'removeLoginBackground',
            ])->name('login-background.remove');

            Route::post('/favicon', [
                BrandingSettingController::class,
                'uploadFavicon',
            ])->name('favicon.upload');

            Route::delete('/favicon', [
                BrandingSettingController::class,
                'removeFavicon',
            ])->name('favicon.remove');

            Route::post('/reset', [
                BrandingSettingController::class,
                'resetToDefault',
            ])->name('reset');

            Route::get('/history', [
                BrandingSettingController::class,
                'history',
            ])->name('history');

            Route::post('/history/{version}/restore', [
                BrandingSettingController::class,
                'restoreVersion',
            ])->name('history.restore');
        });

    /*
    |--------------------------------------------------------------------------
    | Admin Dashboard Compatibility API
    |--------------------------------------------------------------------------
    */

    Route::prefix('admin')->middleware(\App\Http\Middleware\DenyMarketingPartnerLegacyAccess::class)->group(function () {
        Route::get('/users/{record}/permission-details', \App\Http\Controllers\Api\AdminUserPermissionDetailsController::class)->whereNumber('record');
        Route::get('/role-permissions', [\App\Http\Controllers\Api\AdminRolePermissionController::class, 'index']);
        Route::put('/role-permissions/{role}', [\App\Http\Controllers\Api\AdminRolePermissionController::class, 'update'])->whereNumber('role');
        Route::any('/{identity}/{record?}/{action?}', \App\Http\Controllers\Api\AdminIdentityController::class)
            ->where('identity', 'users|roles')->whereNumber('record')
            ->name('api.admin.identity');

        /*
        |------------------------------------------------------------------
        | Real Wallet Operations
        |------------------------------------------------------------------
        |
        | These routes must remain above the generic /{resource} routes.
        | They read the real wallets, transactions and order settlements.
        |
        */
        Route::get('/wallets/topups', [\App\Http\Controllers\Api\Admin\ShopWalletAdminController::class, 'index']);
        Route::put('/wallets/topups/bank', [\App\Http\Controllers\Api\Admin\ShopWalletAdminController::class, 'saveBank'])->middleware(['sponsored.owner', 'throttle:10,1']);
        Route::post('/wallets/topups/{topup}/confirm', [\App\Http\Controllers\Api\Admin\ShopWalletAdminController::class, 'confirm'])->whereNumber('topup')->middleware(['sponsored.owner', 'throttle:30,1']);
        Route::post('/wallets/topups/{topup}/reject', [\App\Http\Controllers\Api\Admin\ShopWalletAdminController::class, 'reject'])->whereNumber('topup')->middleware(['sponsored.owner', 'throttle:30,1']);
        Route::get('/wallets/overview', [AdminWalletController::class, 'overview']);
        Route::get('/wallets', [AdminWalletController::class, 'index']);
        Route::get('/wallets/{wallet}', [AdminWalletController::class, 'show'])
            ->whereNumber('wallet');
        Route::get('/wallets/{wallet}/transactions', [AdminWalletController::class, 'transactions'])
            ->whereNumber('wallet');
        Route::post('/wallets/{wallet}/adjust', [AdminWalletController::class, 'adjust'])
            ->whereNumber('wallet');
        Route::patch('/wallets/{wallet}/status', [AdminWalletController::class, 'updateStatus'])
            ->whereNumber('wallet');

        /* Standalone payments register. Keep separate from wallets. */
        Route::get('/payments/export', [AdminPaymentController::class, 'export']);
        Route::get('/payments', [AdminPaymentController::class, 'index']);
        Route::post('/payments/manual', [AdminPaymentController::class, 'storeManual']);
        Route::patch('/payments/{payment}/refund', [AdminPaymentController::class, 'refund'])
            ->whereNumber('payment');
        Route::get('/payment-gateways', [AdminPaymentController::class, 'gateways']);
        Route::patch('/payment-gateways/{provider}/status', [AdminPaymentController::class, 'updateGatewayStatus'])
            ->whereNumber('provider');

        /* Launch analytics: keep above the generic admin resource routes. */
        Route::prefix('launch-analytics')->group(function (): void {
            Route::middleware('permission:view_launch_analytics')->group(function (): void {
                Route::get('/summary', [LaunchAnalyticsController::class, 'summary']);
                Route::get('/timeseries', [LaunchAnalyticsController::class, 'timeseries']);
                Route::get('/funnel', [LaunchAnalyticsController::class, 'funnel']);
                Route::get('/creators', [LaunchAnalyticsController::class, 'creators']);
                Route::get('/families', [LaunchAnalyticsController::class, 'families']);
                Route::get('/campaigns', [LaunchAnalyticsController::class, 'campaigns']);
                Route::get('/links', [LaunchAnalyticsController::class, 'links']);
                Route::get('/realtime', [LaunchAnalyticsController::class, 'realtime']);
                Route::get('/options', [LaunchAnalyticsController::class, 'options']);
                // Campaign analytics by ad platform (TikTok, Snapchat, Meta, Google, bio link).
                Route::get('/platforms', [\App\Http\Controllers\Api\Admin\CampaignInsightsController::class, 'platforms']);
                Route::get('/campaigns/{campaign}/report', [\App\Http\Controllers\Api\Admin\CampaignInsightsController::class, 'report'])->whereNumber('campaign');
                // Read-only coupon options and dated attribution history.
                Route::get('/coupon-options', [CreatorCouponLinkController::class, 'coupons']);
                Route::get('/marketing-hub/partners', [MarketingHubController::class, 'partners']);
                Route::get('/marketing-hub/coupon-options', [MarketingHubController::class, 'couponOptions']);
                Route::get('/marketing-hub/links', [MarketingHubController::class, 'links']);
                Route::get('/marketing-hub/coupon-reports/{coupon}', [MarketingHubController::class, 'couponReport'])->whereNumber('coupon');
                Route::get('/creator-coupon-links', [CreatorCouponLinkController::class, 'index']);
                Route::get('/export', [LaunchAnalyticsController::class, 'export']);
            });

            Route::middleware('permission:manage_launch_campaigns')->group(function (): void {
                Route::post('/campaigns', [LaunchAnalyticsController::class, 'storeCampaign']);
                Route::post('/campaigns/{campaign}/ad-stats', [\App\Http\Controllers\Api\Admin\CampaignInsightsController::class, 'storeStats'])->whereNumber('campaign');
                Route::match(['put', 'patch'], '/campaigns/{campaign}', [LaunchAnalyticsController::class, 'updateCampaign']);
                Route::delete('/campaigns/{campaign}', [LaunchAnalyticsController::class, 'destroyCampaign']);
                Route::post('/creators', [LaunchAnalyticsController::class, 'storeCreator']);
                Route::match(['put', 'patch'], '/creators/{creator}', [LaunchAnalyticsController::class, 'updateCreator']);
                Route::delete('/creators/{creator}', [LaunchAnalyticsController::class, 'destroyCreator']);
                Route::post('/campaigns/{campaign}/creators', [LaunchAnalyticsController::class, 'assignCreator']);
                Route::post('/creator-coupon-links', [CreatorCouponLinkController::class, 'store']);
                Route::post('/marketing-hub/links', [MarketingHubController::class, 'storeLink']);
                Route::patch('/marketing-hub/links/{link}/signature', [MarketingHubController::class, 'updateSignature'])->whereNumber('link');
                Route::patch('/marketing-hub/links/{link}/close', [MarketingHubController::class, 'closeLink'])->whereNumber('link');
                Route::patch('/creator-coupon-links/{link}/signature', [CreatorCouponLinkController::class, 'signature'])->whereNumber('link');
                Route::patch('/creator-coupon-links/{link}/close', [CreatorCouponLinkController::class, 'close'])->whereNumber('link');

                Route::match(
                    ['put', 'patch'],
                    '/creator-assignments/{assignment}/contract',
                    [LaunchAnalyticsController::class, 'updateCreatorContract']
                );

                Route::get(
                    '/creator-assignments/{assignment}/contract/download',
                    [LaunchAnalyticsController::class, 'downloadCreatorContract']
                );

                Route::delete('/creator-assignments/{assignment}', [LaunchAnalyticsController::class, 'removeCreatorAssignment']);
                Route::post('/campaigns/{campaign}/families', [LaunchAnalyticsController::class, 'assignFamily']);
                Route::delete('/family-assignments/{assignment}', [LaunchAnalyticsController::class, 'removeFamilyAssignment']);
            });
        });

        Route::get('/payout-requests', [PayoutAdminController::class, 'index']);
        Route::get('/payout-requests/{payout}', [PayoutAdminController::class, 'show'])->whereNumber('payout');
        Route::patch('/payout-requests/{payout}/decision', [PayoutAdminController::class, 'decide'])->whereNumber('payout');
        Route::patch('/payout-requests/{payout}/start-processing', [PayoutAdminController::class, 'startProcessing'])->whereNumber('payout');
        Route::patch('/payout-requests/{payout}/complete', [PayoutAdminController::class, 'complete'])->whereNumber('payout');
        Route::get('/payout-requests/{payout}/transfer-proof', [PayoutAdminController::class, 'downloadTransferProof'])->whereNumber('payout')->name('api.admin.payout-transfer-proof.download');
        Route::delete('/payout-requests/{payout}/iban-proof', [PayoutAdminController::class, 'deleteProof'])->whereNumber('payout');
        Route::get('/dashboard', [AdminResourceController::class, 'dashboard']);
        Route::get('/dashboard/export', [AdminResourceController::class, 'dashboardExport']);

        Route::get('/settings', [AdminResourceController::class, 'settings']);
        Route::put('/settings', [AdminResourceController::class, 'saveSettings']);

        /*
        |--------------------------------------------------------------------------
        | Driver Registration Field Settings
        |--------------------------------------------------------------------------
        |
        | ط¥ط¯ط§ط±ط© ط§ظ„ط£ط³ط¦ظ„ط© ط§ظ„ط¥ط¶ط§ظپظٹط© ظپظٹ ظ†ظ…ظˆط°ط¬ ط§ظ„ظ…ظ†ط¯ظˆط¨. ظٹط¬ط¨ ط£ظ† طھط¨ظ‚ظ‰ ظ‡ط°ظ‡ ط§ظ„ظ…ط³ط§ط±ط§طھ
        | ظ‚ط¨ظ„ ظ…ط³ط§ط±ط§طھ /{resource} ط§ظ„ط¯ظٹظ†ط§ظ…ظٹظƒظٹط© ط§ظ„ظ…ظˆط¬ظˆط¯ط© ظپظٹ ط£ط³ظپظ„ ط§ظ„ظ…ط¬ظ…ظˆط¹ط©.
        |
        */

        Route::prefix('driver-profile-fields')->group(function (): void {
            Route::get(
                '/',
                [DriverProfileFieldController::class, 'index'],
            )->name('api.admin.driver-profile-fields.index');

            Route::post(
                '/',
                [DriverProfileFieldController::class, 'store'],
            )->name('api.admin.driver-profile-fields.store');

            Route::match(
                ['put', 'patch'],
                '/{field}',
                [DriverProfileFieldController::class, 'update'],
            )->name('api.admin.driver-profile-fields.update');

            Route::delete(
                '/{field}',
                [DriverProfileFieldController::class, 'destroy'],
            )->name('api.admin.driver-profile-fields.destroy');
        });

        /*
        |--------------------------------------------------------------------------
        | Live Broadcast Owner Control
        |--------------------------------------------------------------------------
        |
        | ظ‡ط°ظ‡ ط§ظ„ظ…ط³ط§ط±ط§طھ ظ…ط­ظ…ظٹط© ط¯ط§ط®ظ„ LiveBroadcastAdminControllerطŒ ظˆظ„ط§ ظٹط³ظ…ط­
        | ط¨طھظ†ظپظٹط°ظ‡ط§ ط¥ظ„ط§ ظ„ظ…ط§ظ„ظƒ ط§ظ„ظ…ظ†طµط©. ظٹط¬ط¨ ط£ظ† طھط¨ظ‚ظ‰ ظ‚ط¨ظ„ ظ…ط³ط§ط±ط§طھ {resource}
        | ط§ظ„ط¯ظٹظ†ط§ظ…ظٹظƒظٹط© ط§ظ„ظ…ظˆط¬ظˆط¯ط© ظپظٹ ط£ط³ظپظ„ ظ‡ط°ظ‡ ط§ظ„ظ…ط¬ظ…ظˆط¹ط©.
        |
        */

        Route::get(
            '/live-broadcasts',
            [LiveBroadcastAdminController::class, 'index'],
        )->name('api.admin.live-broadcasts.index');

        Route::post(
            '/live-broadcasts/{session}/extend',
            [LiveBroadcastAdminController::class, 'extend'],
        )->name('api.admin.live-broadcasts.extend');

        Route::post(
            '/live-broadcasts/{session}/end',
            [LiveBroadcastAdminController::class, 'end'],
        )->name('api.admin.live-broadcasts.end');

        Route::put(
            '/live-broadcast-settings',
            [LiveBroadcastAdminController::class, 'updateSettings'],
        )->name('api.admin.live-broadcast-settings.update');

        /*
        |--------------------------------------------------------------------------
        | Governed Platform Settings
        |--------------------------------------------------------------------------
        */

        // «العروض التجارية» (platform owner only; enforced in the controller).
        Route::get('/business-presentations', [\App\Http\Controllers\Api\Admin\BusinessPresentationController::class, 'index']);
        Route::post('/business-presentations', [\App\Http\Controllers\Api\Admin\BusinessPresentationController::class, 'store'])->middleware('throttle:30,1');
        Route::post('/business-presentations/{presentation}/revoke', [\App\Http\Controllers\Api\Admin\BusinessPresentationController::class, 'revoke'])->whereNumber('presentation');
        Route::get('/business-presentations/{presentation}/views', [\App\Http\Controllers\Api\Admin\BusinessPresentationController::class, 'views'])->whereNumber('presentation');
        Route::post('/business-presentations/{presentation}/reset-devices', [\App\Http\Controllers\Api\Admin\BusinessPresentationController::class, 'resetDevices'])->whereNumber('presentation');
        Route::get('/business-presentations/decks/{deck}', [\App\Http\Controllers\Api\Admin\BusinessPresentationController::class, 'preview'])->where('deck', 'investor|partner|cashier');

        Route::get('/policy-center', [PolicyCenterController::class, 'index'])
            ->name('api.admin.policy-center.index');

        Route::put('/policy-center/contact', [PolicyCenterController::class, 'updateContact'])
            ->name('api.admin.policy-center.contact.update');

        Route::put('/policy-center/{document}/draft', [PolicyCenterController::class, 'saveDraft'])
            ->whereNumber('document')
            ->name('api.admin.policy-center.draft');

        Route::post('/policy-center/{document}/versions/{version}/publish', [PolicyCenterController::class, 'publish'])
            ->whereNumber('document')
            ->whereNumber('version')
            ->name('api.admin.policy-center.publish');

        Route::get(
            '/platform-settings/meta',
            [PlatformSettingsController::class, 'meta'],
        )->name('api.admin.platform-settings.meta');
        Route::get(
            '/order-chat-retention',
            [OrderChatAdminController::class, 'show'],
             )->name('api.admin.order-chat-retention.show');

        Route::put(
            '/order-chat-retention',
            [OrderChatAdminController::class, 'update'],
              )->name('api.admin.order-chat-retention.update');

        Route::post(
            '/order-chat-retention/purge',
           [OrderChatAdminController::class, 'purge'],
              )->name('api.admin.order-chat-retention.purge');

        Route::get(
            '/platform-settings/audits',
            [PlatformSettingsController::class, 'audits'],
        )->name('api.admin.platform-settings.audits');

        Route::post(
            '/platform-settings/audits/{audit}/rollback',
            [PlatformSettingsController::class, 'rollback'],
        )->name('api.admin.platform-settings.rollback');

        Route::get(
            '/platform-settings',
            [PlatformSettingsController::class, 'index'],
        )->name('api.admin.platform-settings.index');

        Route::put(
            '/platform-settings',
            [PlatformSettingsController::class, 'update'],
        )->name('api.admin.platform-settings.update');

        /* Dedicated notification center. Keep above generic admin resources. */
        Route::middleware('permission:notifications.view')->group(function (): void {
            Route::get('/notification-recipients', \App\Http\Controllers\Api\Admin\NotificationRecipientOptionController::class);
            Route::get('/notification-templates', [\App\Http\Controllers\Api\Admin\NotificationTemplateController::class, 'index']);
            Route::get('/notification-templates/{notificationTemplate}', [\App\Http\Controllers\Api\Admin\NotificationTemplateController::class, 'show'])->whereNumber('notificationTemplate');
            Route::get('/notifications', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'index']);
            Route::get('/notifications/{notification}', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'show'])->whereNumber('notification');
            Route::get('/notifications/{notification}/history', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'history'])->whereNumber('notification');
        });

        Route::middleware('permission:notifications.manage')->group(function (): void {
            Route::post('/notification-templates', [\App\Http\Controllers\Api\Admin\NotificationTemplateController::class, 'store']);
            Route::match(['put', 'patch'], '/notification-templates/{notificationTemplate}', [\App\Http\Controllers\Api\Admin\NotificationTemplateController::class, 'update'])->whereNumber('notificationTemplate');
            Route::delete('/notification-templates/{notificationTemplate}', [\App\Http\Controllers\Api\Admin\NotificationTemplateController::class, 'destroy'])->whereNumber('notificationTemplate');
            Route::post('/notifications/preview', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'previewDraft']);
            Route::post('/notifications', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'store']);
            Route::match(['put', 'patch'], '/notifications/{notification}', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'update'])->whereNumber('notification');
            Route::delete('/notifications/{notification}', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'destroy'])->whereNumber('notification');
            Route::post('/notifications/{notification}/preview', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'preview'])->whereNumber('notification');
            Route::post('/notifications/{notification}/test-send', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'testSend'])->whereNumber('notification');
            Route::post('/notifications/{notification}/send', [\App\Http\Controllers\Api\Admin\NotificationCampaignController::class, 'send'])->whereNumber('notification');
        });

        Route::get('/{resource}/tickets', [AdminResourceController::class, 'index'])
            ->where('resource', 'support');
        Route::post('/{resource}/tickets', [AdminResourceController::class, 'store'])
            ->where('resource', 'support');
        Route::get('/{resource}/tickets/{record}', [AdminResourceController::class, 'show'])
            ->where('resource', 'support')
            ->whereNumber('record');
        Route::match(['put', 'patch'], '/{resource}/tickets/{record}', [AdminResourceController::class, 'update'])
            ->where('resource', 'support')
            ->whereNumber('record');
        Route::delete('/{resource}/tickets/{record}', [AdminResourceController::class, 'destroy'])
            ->where('resource', 'support')
            ->whereNumber('record');
        Route::match(['post', 'patch'], '/{resource}/tickets/{record}/{action}', [AdminResourceController::class, 'action'])
            ->where('resource', 'support')
            ->whereNumber('record');

        Route::get('/{resource}/stats', [AdminResourceController::class, 'stats']);
        Route::get('/{resource}/export', [AdminResourceController::class, 'export']);
        Route::post('/{resource}/upload', [AdminResourceController::class, 'upload']);
        Route::match(['get', 'post'], '/{resource}/{action}', [AdminResourceController::class, 'collectionAction'])
            ->whereIn('action', [
                'forecast',
                'insights',
                'options',
                'refresh',
                'simulate',
            ]);

        Route::get('/{resource}', [AdminResourceController::class, 'index']);
        Route::post('/{resource}', [AdminResourceController::class, 'store']);
        Route::get('/{resource}/{record}', [AdminResourceController::class, 'show'])->whereNumber('record');
        Route::match(['put', 'patch'], '/{resource}/{record}', [AdminResourceController::class, 'update'])->whereNumber('record');
        Route::delete('/{resource}/{record}', [AdminResourceController::class, 'destroy'])->whereNumber('record');
        Route::get('/{resource}/{record}/{action}', [AdminResourceController::class, 'action'])
            ->whereNumber('record')
            ->whereIn('action', [
                'analytics',
                'audit',
                'invoices',
                'payments',
                'transactions',
                'usage',
            ]);
        Route::match(['post', 'patch'], '/{resource}/{record}/{action}', [AdminResourceController::class, 'action'])
            ->whereNumber('record');
    });
});

Route::prefix('v1/app')->group(function (): void {
    Route::get('/bootstrap', BootstrapController::class);
    // What is in the phone's cart now, for «سلتك تنتظرك» only. An empty list forgets it.
    Route::put('/cart-state', function (\Illuminate\Http\Request $request, \App\Services\Market\CartReminderService $carts, \App\Services\Notifications\NotificationActorResolver $actors) {
        $data = $request->validate(['items' => ['present', 'array', 'max:60'], 'items.*.product_id' => ['required', 'integer', 'min:1'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:50']]);
        $carts->remember($actors->resolve($request), $data['items'], $actors->phoneSession($request));

        return response()->noContent();
    })->middleware('throttle:60,1,app-cart-state');
    Route::get('/market-offers', fn (\App\Services\Market\MarketOfferService $offers) => response()->json(['data' => $offers->forCustomers()]));
    Route::get('/market-offers/{offer}/baskets', function (\Illuminate\Http\Request $request, \App\Models\MarketOffer $offer, \App\Services\Market\MarketOfferService $offers) {
        $data = $request->validate(['store_id' => ['nullable', 'integer', 'min:1'], 'have' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'pieces' => ['nullable', 'integer', 'min:0', 'max:3000']]);
        abort_unless($offers->live()->contains('id', $offer->id), 404);

        return response()->json(['data' => $offers->baskets($offer, isset($data['store_id']) ? (int) $data['store_id'] : null, (float) ($data['have'] ?? 0), (int) ($data['pieces'] ?? 0))]);
    })->whereNumber('offer')->middleware('throttle:30,1');
    Route::get('/order-rules', [\App\Http\Controllers\Api\App\AppOrderController::class, 'rules']);
    Route::get('/categories', [\App\Http\Controllers\Api\App\CategoryCatalogController::class, 'index']);
    Route::get('/categories/{category}/products', [\App\Http\Controllers\Api\App\CategoryCatalogController::class, 'products'])->whereNumber('category');

    Route::post(
        '/promotions/{promotion}/impression',
        [PromotionTrackingController::class, 'impression'],
    )->whereNumber('promotion')->middleware('throttle:120,1');

    Route::post(
        '/promotions/{promotion}/click',
        [PromotionTrackingController::class, 'click'],
    )->whereNumber('promotion')->middleware('throttle:60,1');

    Route::post(
        '/promotions/{promotion}/conversion',
        [PromotionTrackingController::class, 'conversion'],
    )->whereNumber('promotion')->middleware('throttle:30,1');

    Route::post(
        '/auth/google',
        [SocialAuthController::class, 'google'],
    )->middleware('throttle:social-auth');

    Route::post(
        '/auth/google/redirect',
        [SocialAuthController::class, 'googleRedirect'],
    )->middleware('throttle:social-auth');

    Route::post(
        '/auth/google/redirect/claim',
        [SocialAuthController::class, 'claimGoogleRedirect'],
    )->middleware('throttle:60,1');

    Route::post(
        '/auth/google/redirect/exchange',
        [SocialAuthController::class, 'exchangeGoogleRedirect'],
    )->middleware('throttle:social-auth');

    // Read-only check: never sends a paid OTP.
    Route::post(
        '/phone-verifications/status',
        [PhoneVerificationController::class, 'status'],
    )->middleware('throttle:30,1');

    Route::post(
        '/phone-verifications/send',
        [PhoneVerificationController::class, 'send'],
    )->middleware('throttle:5,1');

    Route::post(
        '/phone-verifications/verify',
        [PhoneVerificationController::class, 'verify'],
    )->middleware('throttle:10,1');

    // ZAD_V5_LOCAL_ONLY_POSTPAY_OTP - handlers are gated OFF by default.
    Route::get('/orders/{order}/contact-verification',
        [\App\Http\Controllers\Api\App\OrderContactVerificationController::class, 'status'])
        ->middleware('throttle:30,1');
    Route::post('/orders/{order}/contact-verification/start',
        [\App\Http\Controllers\Api\App\OrderContactVerificationController::class, 'start'])
        ->middleware('throttle:5,1');
    Route::patch('/orders/{order}/contact-verification/phone',
        [\App\Http\Controllers\Api\App\OrderContactVerificationController::class, 'changePhone'])
        ->middleware('throttle:5,1');
    Route::post('/orders/{order}/contact-verification/check',
        [\App\Http\Controllers\Api\App\OrderContactVerificationController::class, 'check'])
        ->middleware('throttle:10,1');

    // Disabled by default. A real Tawked SMS verification is required;
    // historic order UUIDs alone never grant access.
    Route::post('/orders/{order}/legacy-recovery/start',
        [\App\Http\Controllers\Api\App\LegacyOrderRecoveryController::class, 'start'])
        ->whereNumber('order')->middleware('throttle:3,1');
    Route::post('/orders/{order}/legacy-recovery/check',
        [\App\Http\Controllers\Api\App\LegacyOrderRecoveryController::class, 'check'])
        ->whereNumber('order')->middleware('throttle:8,1');

    Route::post('/orders/recover-by-phone', [AppOrderController::class, 'recoverByPhone'])->middleware('throttle:10,1');

    // «على كيفك»: customer side (signed guest session).
    $kef = \App\Http\Controllers\Api\App\CustomRequestController::class;
    Route::get('/custom-requests/config', [$kef, 'config']);
    Route::get('/custom-requests', [$kef, 'index']);
    Route::post('/custom-requests', [$kef, 'store'])->middleware('throttle:6,1');
    Route::get('/custom-requests/{customRequest}', [$kef, 'show'])->whereNumber('customRequest');
    Route::post('/custom-requests/{customRequest}/cancel', [$kef, 'cancel'])->whereNumber('customRequest');
    Route::get('/custom-requests/{customRequest}/threads/{store}', [$kef, 'messages'])->whereNumber('customRequest')->whereNumber('store');
    Route::post('/custom-requests/{customRequest}/threads/{store}/messages', [$kef, 'send'])->whereNumber('customRequest')->whereNumber('store')->middleware('throttle:40,1');
    Route::post('/custom-requests/{customRequest}/threads/{store}/counter', [$kef, 'counter'])->whereNumber('customRequest')->whereNumber('store')->middleware('throttle:20,1');
    Route::post('/custom-requests/{customRequest}/offers/{offer}/accept', [$kef, 'accept'])->whereNumber('customRequest')->whereNumber('offer')->middleware('throttle:10,1');

    Route::get(
        '/orders',
        [AppOrderController::class, 'index'],
    );

    Route::post(
        '/orders',
        [AppOrderController::class, 'store'],
    )->middleware('throttle:sponsored-checkout');

    Route::get(
        '/orders/{order}',
        [AppOrderController::class, 'show'],
    );

    Route::get('/orders/{order}/receipt', [\App\Http\Controllers\Api\Receipts\CustomerOrderReceiptController::class, 'show'])
        ->whereNumber('order')->middleware('throttle:30,1');
    Route::get('/orders/{order}/receipt/pdf', [\App\Http\Controllers\Api\Receipts\CustomerOrderReceiptController::class, 'pdf'])
        ->whereNumber('order')->middleware('throttle:20,1');

    // ZAD_V5_UNPAID_CANCEL: authenticated guest, never an in-flight payment.
    Route::post('/orders/{order}/cancel-unpaid',
        [UnpaidOrderCancellationController::class, 'cancel'])
        ->whereNumber('order')->middleware('throttle:10,1');

    // The tracking page asks every few seconds, so this has its own limit.
    Route::get('/orders/{order}/preparation-decision',
        [\App\Http\Controllers\Api\App\OrderPreparationDecisionController::class, 'customerShow'])
        ->middleware('throttle:60,1,order-decision');
    Route::post('/orders/{order}/preparation-decision/response',
        [\App\Http\Controllers\Api\App\OrderPreparationDecisionController::class, 'respond'])
        ->middleware('throttle:10,1');

    Route::post(
        '/orders/{order}/confirm-delivery',
        [AppOrderController::class, 'confirmDelivery'],
    )->middleware('throttle:10,1');

    /* ZAD_DELIVERY_OTP_CUSTOMER_ROUTES_V1 */
    Route::get(
        '/orders/{order}/delivery-receipt',
        [AppOrderController::class, 'deliveryReceipt'],
    )->middleware('throttle:30,1');

    Route::post(
        '/orders/{order}/rating',
        [AppOrderController::class, 'rateDelivery'],
    )->middleware('throttle:order-rating');

    Route::get(
        '/product-fields',
        [ProductFieldSettingController::class, 'familyFields'],
    )->name('api.app.product-fields.index');

    Route::get(
        '/stores/{store}/products',
        [StoreCatalogController::class, 'show'],
    );

    Route::post(
        '/guest-sessions',
        [GuestSessionController::class, 'store'],
    );

    Route::patch(
        '/guest-sessions/{guest}',
        [GuestSessionController::class, 'update'],
    );

    /* Authenticated users and securely-bound guest sessions share this API. */
    Route::post('/notification-devices', [\App\Http\Controllers\Api\App\NotificationDeviceController::class, 'store'])
        ->middleware('throttle:30,1');
    Route::patch('/notification-devices/{device}', [\App\Http\Controllers\Api\App\NotificationDeviceController::class, 'update'])
        ->whereNumber('device')
        ->middleware('throttle:30,1');
    Route::delete('/notification-devices', [\App\Http\Controllers\Api\App\NotificationDeviceController::class, 'destroyCurrent'])
        ->middleware('throttle:30,1');
    Route::delete('/notification-devices/{device}', [\App\Http\Controllers\Api\App\NotificationDeviceController::class, 'destroy'])
        ->whereNumber('device')
        ->middleware('throttle:30,1');
    Route::get('/notifications', [\App\Http\Controllers\Api\App\AppNotificationController::class, 'index'])
        ->middleware('throttle:120,1');
    Route::post('/notifications/{notification}/open', [\App\Http\Controllers\Api\App\AppNotificationController::class, 'open'])
        ->whereNumber('notification')
        ->middleware('throttle:120,1');
    Route::get('/notifications/preferences', [\App\Http\Controllers\Api\App\AppNotificationController::class, 'preferences'])
        ->middleware('throttle:60,1');
    Route::patch('/notifications/preferences', [\App\Http\Controllers\Api\App\AppNotificationController::class, 'updatePreferences'])
        ->middleware('throttle:30,1');

    Route::get(
        '/orders/{order}/live',
        [OrderLiveController::class, 'status'],
    )->middleware('throttle:30,1');

    Route::post(
        '/orders/{order}/live/viewer-token',
        [OrderLiveController::class, 'viewerToken'],
    )->middleware('throttle:20,1');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/productive-family/storefront/purchases', [FamilyStorePurchaseController::class, 'start'])->middleware('throttle:5,1');
        Route::post('/productive-family/storefront/coupons/quote', [FamilyStorePurchaseController::class, 'quote'])->middleware('throttle:10,1');
        Route::post('/productive-family/storefront/subscription/cancel', [FamilyStorePurchaseController::class, 'cancel'])->middleware('throttle:5,1');
        Route::get('/productive-family/storefront/purchases', [FamilyStorePurchaseController::class, 'index'])->middleware('throttle:30,1');
        Route::get('/productive-family/storefront/purchases/latest', [FamilyStorePurchaseController::class, 'latest'])->middleware('throttle:30,1');
        Route::post('/productive-family/storefront/purchases/{purchase}/verify', [FamilyStorePurchaseController::class, 'verify'])->whereNumber('purchase')->middleware('throttle:10,1');
        Route::post('/productive-family/storefront/purchases/{purchase}/web-intent', [FamilyStorePurchaseController::class, 'webIntent'])->whereNumber('purchase')->middleware('throttle:10,1');
        Route::get('/productive-family/storefront/purchases/{purchase}/receipt', [FamilyStorePurchaseController::class, 'receipt'])->whereNumber('purchase')->middleware('throttle:10,1');
        Route::post('/productive-family/storefront/purchases/{purchase}/email-receipt', \App\Http\Controllers\Api\App\SubscriptionReceiptEmailController::class)->whereNumber('purchase')->middleware('throttle:5,1');
        Route::get('/productive-family/storefront/plans', [FamilyStorefrontController::class, 'plans']);
        Route::get('/productive-family/storefront', [FamilyStorefrontController::class, 'show']);
        Route::get('/productive-family/storefront/founder', [\App\Http\Controllers\Api\App\FounderPageController::class, 'show']);
        Route::patch('/productive-family/storefront/founder', [\App\Http\Controllers\Api\App\FounderPageController::class, 'update'])->middleware('throttle:30,1');
        Route::post('/productive-family/storefront/founder/photo', [\App\Http\Controllers\Api\App\FounderPageController::class, 'photo'])->middleware('throttle:10,1');
        Route::get('/productive-family/storefront/status', [FamilyStorefrontController::class, 'status']);
        Route::patch('/productive-family/storefront', [FamilyStorefrontController::class, 'update'])->middleware('throttle:20,1');
        Route::post('/productive-family/storefront/images/{kind}', [FamilyStorefrontController::class, 'upload'])->where('kind', 'logo|banner')->middleware('throttle:5,1');
        Route::get(
            '/productive-family/profile',
            [ProductiveFamilyProfileController::class, 'show'],
        );

        Route::post(
            '/productive-family/profile',
            [ProductiveFamilyProfileController::class, 'store'],
        )->middleware('throttle:10,1');
    });
});
Route::get('/v1/family-subscription-receipts/verify', [FamilyStorePurchaseController::class, 'verifyReceipt'])->middleware('throttle:30,1');
Route::post('/v1/app/family-store-purchases/webhook', [FamilyStorePurchaseController::class, 'webhook'])
    ->middleware('throttle:60,1');
/* ZAD_ACCOUNT_SUPPORT_LANGUAGE_V2 */
Route::post('/v1/app/support/tickets/guest', [\App\Http\Controllers\Api\App\AppSupportTicketController::class, 'guestStore'])
    ->middleware('throttle:10,1')
    ->name('api.app.support.guest.store');

Route::middleware('auth:sanctum')->prefix('v1/app/support')->group(function (): void {
    Route::get('/tickets', [\App\Http\Controllers\Api\App\AppSupportTicketController::class, 'index']);
    Route::post('/tickets', [\App\Http\Controllers\Api\App\AppSupportTicketController::class, 'store']);
    Route::get('/tickets/{ticket}', [\App\Http\Controllers\Api\App\AppSupportTicketController::class, 'show'])->whereNumber('ticket');
    Route::post('/tickets/{ticket}/reply', [\App\Http\Controllers\Api\App\AppSupportTicketController::class, 'reply'])->whereNumber('ticket');
});

require __DIR__.'/zad_payments.php';


\Illuminate\Support\Facades\Route::post(
    'digital-employee-order-tasks',
    [
        \App\Http\Controllers\Api\DigitalEmployeeOrderTaskController::class,
        'store',
    ]
)->middleware([
    'auth:sanctum',
    'throttle:api',
]);

// ZAD_DIGITAL_REPORT_ASSIGNMENTS_V1
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('digital-report-assignments')->group(function (): void {
    $controller = \App\Http\Controllers\Api\DigitalReportAssignmentController::class;
    Route::get('/', [$controller, 'index']);
    Route::post('/', [$controller, 'store']);
    Route::post('/{id}/change', [$controller, 'change'])->whereNumber('id');
    Route::post('/runs/{id}/review', [$controller, 'review'])->whereNumber('id');
    Route::post('/runs/{id}/retry', [$controller, 'retry'])->whereNumber('id');
    Route::post('/runs/{id}/remind', [$controller, 'remind'])->whereNumber('id');
    Route::get('/runs/{id}/export/{format}', [$controller, 'export'])->whereNumber('id')->whereIn('format', ['pdf', 'xlsx']);
});

// ZAD_ACCOUNT_AVATAR_V1
Route::get('/profile/photo/content', [AuthController::class, 'profilePhotoContent'])
    ->middleware(['auth:sanctum', 'throttle:api']);

// ZAD PARTNER STAGE122 ADMIN LOCKDOWN
foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
    $uri = $route->uri();

    if (!str_starts_with($uri, 'api/admin/')) {
        continue;
    }

    if (in_array($uri, [
        'api/admin/partner/coupons',
        'api/admin/partner/coupons/{coupon}/report',
    ], true)) {
        continue;
    }

    $route->middleware(
        \App\Http\Middleware\DenyMarketingPartnerLegacyAccess::class
    );
}


// ZAD PARTNER STAGE136 DEFAULT DENY
// Guard authenticated routes except approved partner and account endpoints.
$zadPartnerAllowedUris = [
    'api/admin/partner/coupons',
    'api/admin/partner/coupons/{coupon}/report',
    'api/me',
    'api/auth/logout',
    'api/auth/logout-all',
    'api/profile',
    'api/profile/password',
    'api/profile/photo',
    'api/profile/photo/content',
];

foreach (\Illuminate\Support\Facades\Route::getRoutes() as $zadRoute) {
    $zadUri = $zadRoute->uri();

    if (!str_starts_with($zadUri, 'api/')) {
        continue;
    }

    if (in_array($zadUri, $zadPartnerAllowedUris, true)) {
        continue;
    }

    $zadMiddleware = $zadRoute->gatherMiddleware();

    $zadAuthenticated = false;

    foreach ($zadMiddleware as $zadEntry) {
        $zadEntry = (string) $zadEntry;

        if (
            $zadEntry === 'auth' ||
            str_starts_with($zadEntry, 'auth:') ||
            str_starts_with(
                $zadEntry,
                \Illuminate\Auth\Middleware\Authenticate::class
            )
        ) {
            $zadAuthenticated = true;
            break;
        }
    }

    if (!$zadAuthenticated) {
        continue;
    }

    $zadGuard = \App\Http\Middleware\DenyMarketingPartnerLegacyAccess::class;

    if (in_array($zadGuard, $zadMiddleware, true)) {
        continue;
    }

    // Attach the guard through Laravel's route API.
    $zadRoute->middleware($zadGuard);

    // Refresh cached controller and middleware metadata.
    $zadRoute->flushController();
}


/*
 * Cashier Zad Pro for employees: the same cashier, opened either from a linked shop
 * device (X-Cashier-Device + X-Cashier-Staff after the PIN) or from the employee's own
 * Zad account after she joined with an invite code. Permissions are checked per action.
 */
$zadCashierShared = function (): void {
    $c = \App\Http\Controllers\Api\App\FamilyCashierController::class;
    // «زاد AI» for an employee with «التقارير» from its own account (never a shared device).
    Route::get('/zad-ai', [\App\Http\Controllers\Api\App\ZadAiController::class, 'index'])->middleware('throttle:60,1');
    Route::post('/zad-ai/ask', [\App\Http\Controllers\Api\App\ZadAiController::class, 'ask'])->middleware('throttle:30,1');
    Route::delete('/zad-ai', [\App\Http\Controllers\Api\App\ZadAiController::class, 'clear'])->middleware('throttle:10,1');
    Route::post('/zad-ai/unlock', [\App\Http\Controllers\Api\App\ZadAiController::class, 'unlock'])->middleware('throttle:10,1');
    Route::get('/zad-ai/receipts', [\App\Http\Controllers\Api\App\ZadAiController::class, 'receipts'])->middleware('throttle:30,1');
    Route::match(['get', 'put'], '/zad-ai/settings', [\App\Http\Controllers\Api\App\ZadAiController::class, 'settings'])->middleware('throttle:30,1');
    Route::post('/zad-ai/offer', [\App\Http\Controllers\Api\App\ZadAiController::class, 'offer'])->middleware('throttle:20,1');
    // «شاشتك في جوالك» at an employee's or a linked device's counter.
    Route::get('/mirror/stations', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'index']);
    Route::put('/mirror/stations/{station}/cart', [\App\Http\Controllers\Api\App\CashierMirrorController::class, 'cart'])->whereNumber('station')->middleware('throttle:240,1');
    // The menu screens: the owner, or an employee with «إدارة المنيو» from its own account (devices never).
    Route::get('/menu', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'menu']);
    Route::put('/menu', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'saveMenu'])->middleware('throttle:30,1');
    // A partner's cashier sells its families' products (one agency invoice per family).
    Route::get('/family-goods', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'index']);
    Route::post('/family-goods/sales', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'sell'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    Route::post('/family-goods/merged-sales', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'sellMerged'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    Route::post('/family-goods/company-sales', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'sellCompany'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    Route::get('/family-goods/merged', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'mergedIndex'])->middleware('throttle:60,1');
    Route::get('/family-goods/merged/{key}', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'mergedShow'])->middleware('throttle:60,1');
    Route::post('/family-goods/merged/{merged}/returns', [\App\Http\Controllers\Api\App\PartnerCashierGoodsController::class, 'mergedReturn'])->whereNumber('merged')->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::get('/family-goods/invoice', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'cashierFind']);
    Route::post('/family-goods/sales/{sale}/returns', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'cashierStore'])->whereNumber('sale')->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::get('/', [$c, 'status']);
    Route::get('/products', [$c, 'products']);
    Route::get('/owner-dashboard', \App\Http\Controllers\Api\App\OwnerDashboardController::class)->middleware('throttle:60,1');
    Route::get('/batches', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'index']);
    Route::post('/batches', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'store'])->middleware('throttle:60,1');
    Route::get('/batches/live', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'live'])->middleware('throttle:240,1,cashier-live');
    Route::post('/batches/{batch}/approve', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'approve'])->whereNumber('batch');
    Route::post('/batches/{batch}/reject', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'reject'])->whereNumber('batch');
    Route::get('/batches/{batch}/photo', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'photo'])->whereNumber('batch');
    Route::get('/operations-settings', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'settings']);
    Route::put('/operations-settings', [\App\Http\Controllers\Api\App\CashierBatchController::class, 'saveSettings']);
    Route::post('/sales', [$c, 'sell'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    // «دفتر الآجل».
    Route::get('/couriers', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'show'])->middleware('throttle:120,1');
    Route::post('/couriers/quote', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'quote'])->middleware('throttle:60,1');
    Route::put('/couriers/place', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'place'])->middleware('throttle:20,1');
    Route::post('/couriers/topups', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'topup'])->middleware('throttle:10,1');
    Route::post('/couriers/{job}/release', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'release'])->whereNumber('job')->middleware('throttle:30,1');
    Route::post('/couriers/{job}/cancel', [\App\Http\Controllers\Api\App\CashierCourierController::class, 'cancel'])->whereNumber('job')->middleware('throttle:30,1');
    Route::get('/customers', [\App\Http\Controllers\Api\App\CashierCustomerController::class, 'index'])->middleware('throttle:240,1');
    Route::post('/places/resolve', [\App\Http\Controllers\Api\App\CashierCustomerController::class, 'place'])->middleware('throttle:30,1');
    Route::get('/credit', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'index'])->middleware('throttle:120,1');
    Route::post('/credit/customers', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'save'])->middleware('throttle:30,1');
    Route::get('/credit/customers/{customer}', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'show'])->whereNumber('customer')->middleware('throttle:120,1');
    Route::patch('/credit/customers/{customer}', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'save'])->whereNumber('customer')->middleware('throttle:30,1');
    Route::post('/credit/customers/{customer}/payments', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'pay'])->whereNumber('customer')->middleware('throttle:60,1');
    Route::post('/credit/customers/{customer}/adjust', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'adjust'])->whereNumber('customer')->middleware('throttle:30,1');
    Route::post('/credit/entries/{entry}/reverse', [\App\Http\Controllers\Api\App\CashierCreditController::class, 'reverse'])->whereNumber('entry')->middleware('throttle:30,1');
    // «وضع المعارض».
    Route::get('/bazaars', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'index'])->middleware('throttle:120,1');
    Route::post('/bazaars', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/bazaars/{bazaar}', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'show'])->whereNumber('bazaar')->middleware('throttle:120,1');
    Route::post('/bazaars/{bazaar}/costs', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'cost'])->whereNumber('bazaar')->middleware('throttle:30,1');
    Route::post('/bazaars/{bazaar}/close', [\App\Http\Controllers\Api\App\CashierBazaarController::class, 'close'])->whereNumber('bazaar')->middleware('throttle:20,1');
    // «طبخة اليوم».
    Route::get('/daily-cook', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'index'])->middleware('throttle:120,1');
    Route::post('/daily-cook', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'store'])->middleware('throttle:60,1');
    Route::post('/daily-cook/close', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'close'])->middleware('throttle:20,1');
    Route::patch('/daily-cook/{cook}', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'update'])->whereNumber('cook')->middleware('throttle:60,1');
    Route::delete('/daily-cook/products/{product}', [\App\Http\Controllers\Api\App\CashierDailyCookController::class, 'release'])->whereNumber('product')->middleware('throttle:60,1');
    // «طلبات الكميات».
    Route::get('/bulk-orders', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'index'])->middleware('throttle:120,1');
    Route::post('/bulk-orders', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/bulk-orders/{order}/payments', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'pay'])->whereNumber('order')->middleware('throttle:60,1');
    Route::post('/bulk-orders/{order}/deliver', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'deliver'])->whereNumber('order')->middleware('throttle:30,1');
    Route::post('/bulk-orders/{order}/cancel', [\App\Http\Controllers\Api\App\CashierBulkController::class, 'cancel'])->whereNumber('order')->middleware('throttle:30,1');
    Route::get('/recent-sales', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'recent'])->middleware('throttle:60,1');
    Route::get('/returns-report', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'report'])->middleware('throttle:30,1');
    Route::get('/receipts/{receipt}/returnable', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'returnable'])->whereNumber('receipt');
    Route::post('/receipts/{receipt}/returns', [\App\Http\Controllers\Api\App\CashierReturnController::class, 'store'])->whereNumber('receipt')->middleware('throttle:30,1');
    Route::get('/display', [$c, 'display'])->middleware('throttle:90,1');
    Route::get('/day', [$c, 'day']);
    Route::get('/inventory', [$c, 'inventory']);
    Route::get('/inventory/export', [$c, 'exportInventory'])->middleware('throttle:10,1');
    Route::patch('/products/{product}/stock', [$c, 'updateStock'])->whereNumber('product');
    Route::put('/products/{product}/recipe', [$c, 'saveRecipe'])->whereNumber('product');
    Route::post('/materials', [$c, 'saveMaterial']);
    Route::patch('/materials/{material}', [$c, 'saveMaterial'])->whereNumber('material');
    Route::delete('/materials/{material}', [$c, 'deleteMaterial'])->whereNumber('material');
    Route::get('/materials/{material}/prices', [$c, 'materialPrices'])->whereNumber('material');
    Route::post('/productions', [$c, 'produce'])->middleware('throttle:60,1');
    Route::get('/waste', [$c, 'waste']);
    Route::put('/waste', [$c, 'saveWasteTolerance']);
    Route::get('/loyalty', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'loyalty']);
    Route::put('/loyalty', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'saveLoyalty'])->middleware('throttle:30,1');
    Route::get('/loyalty/lookup', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'lookup'])->middleware('throttle:120,1');
    Route::match(['get', 'put'], '/loyalty/card', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'loyaltyCard'])->middleware('throttle:60,1');
    Route::get('/orders', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'orders'])->middleware('throttle:120,1');
    Route::patch('/orders/{receipt}', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'orderStatus'])->whereNumber('receipt')->middleware('throttle:120,1');
    Route::get('/self-orders', [\App\Http\Controllers\Api\App\CashierSelfOrderController::class, 'index'])->middleware('throttle:240,1');
    Route::patch('/self-orders/{order}', [\App\Http\Controllers\Api\App\CashierSelfOrderController::class, 'update'])->whereNumber('order')->middleware('throttle:120,1');
    Route::put('/self-orders/settings', [\App\Http\Controllers\Api\App\CashierSelfOrderController::class, 'settings'])->middleware('throttle:30,1');
    // Employees with the «bills» permission photograph purchase and expense bills (from their account or a shop device).
    Route::get('/bills', [\App\Http\Controllers\Api\App\CashierBillController::class, 'index']);
    Route::post('/bills', [\App\Http\Controllers\Api\App\CashierBillController::class, 'store'])->middleware('throttle:60,1');
    Route::get('/bills/{bill}/photo', [\App\Http\Controllers\Api\App\CashierBillController::class, 'photo'])->whereNumber('bill')->middleware('throttle:240,1');
    Route::get('/attendance', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'attendance']);
    Route::get('/expenses', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'expenses']);
    Route::post('/expenses', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'storeExpense'])->middleware('throttle:60,1');
    Route::delete('/expenses/{expense}', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'deleteExpense'])->whereNumber('expense');
    Route::post('/expenses/{expense}/finish', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'finishExpense'])->whereNumber('expense')->middleware('throttle:30,1');
    Route::get('/profit', [\App\Http\Controllers\Api\App\CashierGrowthController::class, 'profit'])->middleware('throttle:30,1');
    Route::get('/supply', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'overview']);
    Route::post('/suppliers', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveSupplier'])->middleware('throttle:60,1');
    Route::patch('/suppliers/{supplier}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveSupplier'])->whereNumber('supplier');
    Route::delete('/suppliers/{supplier}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'deleteSupplier'])->whereNumber('supplier');
    Route::get('/suppliers/{supplier}/statement', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'statement'])->whereNumber('supplier');
    Route::post('/suppliers/{supplier}/payments', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'pay'])->whereNumber('supplier')->middleware('throttle:60,1');
    Route::get('/purchases', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'purchases']);
    Route::post('/purchases', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'storePurchase'])->middleware('throttle:60,1');
    Route::patch('/purchases/{purchase}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'updatePurchase'])->whereNumber('purchase');
    Route::post('/purchases/{purchase}/receive', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'receive'])->whereNumber('purchase')->middleware('throttle:60,1');
    Route::post('/purchases/{purchase}/cancel', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'cancelPurchase'])->whereNumber('purchase');
    Route::get('/reorder', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'reorder']);
    Route::post('/reorder', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'reorder'])->middleware('throttle:20,1');
    Route::patch('/materials/{material}/supply', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'materialSupply'])->whereNumber('material');
    Route::post('/branches', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveBranch'])->middleware('throttle:30,1');
    Route::patch('/branches/{branch}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'saveBranch'])->whereNumber('branch');
    Route::delete('/branches/{branch}', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'deleteBranch'])->whereNumber('branch');
    Route::get('/branches/{branch}/stock', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'branchStock'])->whereNumber('branch');
    Route::put('/branches/{branch}/par-levels', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'parLevels'])->whereNumber('branch');
    Route::patch('/devices/{device}/branch', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'assignDevice'])->whereNumber('device');
    Route::get('/transfers', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'transfers']);
    Route::post('/transfers', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'storeTransfer'])->middleware('throttle:60,1');
    Route::post('/transfers/{transfer}/complete', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'completeTransfer'])->whereNumber('transfer')->middleware('throttle:60,1');
    Route::post('/transfers/{transfer}/cancel', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'cancelTransfer'])->whereNumber('transfer');
    Route::get('/refill', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'refill']);
    Route::post('/refill', [\App\Http\Controllers\Api\App\CashierSupplyController::class, 'refill'])->middleware('throttle:20,1');
    Route::get('/shift', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'currentShift']);
    Route::post('/shift/open', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'openShift'])->middleware('throttle:20,1');
    Route::post('/shift/close', [\App\Http\Controllers\Api\App\CashierStaffController::class, 'closeShift'])->middleware('throttle:20,1');
};

Route::prefix('v1/cashier-device')->middleware('throttle:300,1')->group(function () use ($zadCashierShared): void {
    $d = \App\Http\Controllers\Api\App\CashierDeviceController::class;
    Route::get('/me', [$d, 'me']);
    Route::post('/join', [$d, 'join'])->middleware('throttle:10,1');
    Route::post('/unlock', [$d, 'unlock'])->middleware('throttle:20,1');
    Route::post('/lock', [$d, 'lock']);
    Route::prefix('cashier')->group($zadCashierShared);
});

Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('v1/app/staff')->group(function () use ($zadCashierShared): void {
    $m = \App\Http\Controllers\Api\App\StaffMembershipController::class;
    Route::get('/memberships', [$m, 'index']);
    Route::post('/join', [$m, 'join'])->middleware('throttle:10,1');
    Route::delete('/memberships/{membership}', [$m, 'leave'])->whereNumber('membership');
    Route::prefix('{membership}/cashier')->whereNumber('membership')
        ->middleware(\App\Http\Middleware\ResolveCashierMembership::class)->group($zadCashierShared);
});

/* «كاشير فقط»: a shop registers the cashier without a market store and signs in with phone + PIN. */
Route::post('v1/app/cashier-account/register', [\App\Http\Controllers\Api\App\CashierAccountController::class, 'register'])->middleware('throttle:5,1');
Route::get('v1/app/cashier-account/offer', [\App\Http\Controllers\Api\App\CashierAccountController::class, 'offer'])->middleware('throttle:60,1');
Route::post('v1/app/cashier-account/login', [\App\Http\Controllers\Api\App\CashierAccountController::class, 'login'])->middleware('throttle:10,1');
// «إدارة الحساب» of a standalone cashier (owner only).
Route::middleware(['auth:sanctum', 'throttle:60,1'])->prefix('v1/app/cashier-account/manage')->group(function (): void {
    Route::get('/', [\App\Http\Controllers\Api\App\CashierAccountManageController::class, 'show']);
    Route::patch('/', [\App\Http\Controllers\Api\App\CashierAccountManageController::class, 'update'])->middleware('throttle:20,1');
    Route::post('/logo', [\App\Http\Controllers\Api\App\CashierAccountManageController::class, 'logo'])->middleware('throttle:10,1');
});
// «كاشير مستقل» with Google (/v1/app/auth/google, join_type=cashier), then the shop's data here.
Route::post('v1/app/cashier-account/complete', [\App\Http\Controllers\Api\App\CashierAccountController::class, 'complete'])
    ->middleware(['auth:sanctum', 'throttle:10,1']);
// «مسوّق بالعمولة»: signs in with Google (/v1/app/auth/google, join_type=marketer), then everything is here.
Route::get('v1/app/marketer/offer', [\App\Http\Controllers\Api\App\MarketerController::class, 'offer'])->middleware('throttle:60,1');
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('v1/app/marketer')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\MarketerController::class;
    Route::get('/', [$c, 'me']);
    Route::post('/', [$c, 'register'])->middleware('throttle:10,1,mk-register');
    Route::patch('/', [$c, 'update'])->middleware('throttle:20,1,mk-update');
    Route::post('/coupon/check', [$c, 'check'])->middleware('throttle:40,1,mk-check');
    Route::post('/coupon', [$c, 'coupon'])->middleware('throttle:10,1,mk-coupon');
    Route::post('/shared', [$c, 'shared'])->middleware('throttle:20,1,mk-shared');
    Route::post('/payout-request', [$c, 'payoutRequest'])->middleware('throttle:5,1,mk-payout');
});
Route::get('v1/app/partner/offer', [\App\Http\Controllers\Api\App\PartnerAppController::class, 'offer'])->middleware('throttle:60,1');
// Partners sign in with Google (/v1/app/auth/google, join_type=partner), then complete their data here.
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('v1/app/partner')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\PartnerAppController::class;
    Route::post('/register', [$c, 'register'])->middleware('throttle:10,1');
    Route::get('/me', [$c, 'me']);
    Route::put('/dashboard-theme', [$c, 'theme'])->middleware('throttle:20,1');
    Route::patch('/commission', [$c, 'updateCommission'])->middleware('throttle:10,1');
    Route::post('/subscription/quote', [$c, 'quote'])->middleware('throttle:20,1');
    Route::get('/store-coupons', [$c, 'coupons']);
    Route::post('/store-coupons', [$c, 'storeCoupon'])->middleware('throttle:20,1');
    Route::patch('/store-coupons/{coupon}', [$c, 'updateCoupon'])->whereNumber('coupon')->middleware('throttle:30,1');
    Route::post('/store-coupons/{coupon}/{action}', [$c, 'couponAction'])->whereNumber('coupon')
        ->where('action', 'submit|stop|accept-changes|decline-changes')->middleware('throttle:30,1');
    Route::get('/store-coupons/{coupon}/history', [$c, 'couponHistory'])->whereNumber('coupon');
});

// Partner dashboard: its families, invite link, branches and brand («هويتي»). Owner only, scoped to the partner.
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('v1/app/partner')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\PartnerFamiliesController::class;
    Route::get('/overview', [$c, 'overview']);
    Route::get('/families', [$c, 'index']);
    Route::patch('/families/{family}', [$c, 'update'])->whereNumber('family')->middleware('throttle:60,1');
    Route::post('/families/{family}/reset-pin', [$c, 'resetPin'])->whereNumber('family')->middleware('throttle:20,1');
    Route::post('/families/{family}/{action}', [$c, 'action'])->whereNumber('family')
        ->where('action', 'approve|reject|suspend|reactivate')->middleware('throttle:60,1');
    Route::get('/families/{family}/history', [$c, 'history'])->whereNumber('family');
    Route::get('/invite', [$c, 'invite']);
    Route::post('/invite/rotate', [$c, 'rotateInvite'])->middleware('throttle:10,1');
    Route::get('/branches', [$c, 'branches']);
    Route::post('/branches', [$c, 'storeBranch'])->middleware('throttle:30,1');
    Route::patch('/branches/{branch}', [$c, 'updateBranch'])->whereNumber('branch')->middleware('throttle:60,1');
    Route::post('/brand', [$c, 'updateBrand'])->middleware('throttle:20,1');
    Route::get('/agency', [$c, 'agency']);
    Route::post('/agency', [$c, 'saveAgency'])->middleware('throttle:30,1');
    Route::post('/agency/publish', [$c, 'publishAgency'])->middleware('throttle:10,1');
    Route::get('/agency/signatures', [$c, 'agencySignatures']);
    Route::get('/agency/signatures/{signature}', [$c, 'agencySignature'])->whereNumber('signature');
    Route::post('/agency/signatures/{signature}/revoke', [$c, 'revokeAgency'])->whereNumber('signature')->middleware('throttle:20,1');
});

// Partner: its families' products, supply receiving, and agency sales (one invoice per family).
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('v1/app/partner')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\PartnerTradeController::class;
    Route::get('/family-products', [$c, 'products']);
    Route::post('/family-products', [$c, 'storeProduct'])->middleware('throttle:60,1');
    Route::post('/family-products/{product}', [$c, 'updateProduct'])->whereNumber('product')->middleware('throttle:60,1');
    $p = \App\Http\Controllers\Api\App\PartnerProfitController::class;
    Route::get('/profit', [$p, 'show'])->middleware('throttle:60,1,partner-profit');
    Route::post('/expenses', [$p, 'storeExpense'])->middleware('throttle:30,1,partner-expense');
    Route::delete('/expenses/{expense}', [$p, 'deleteExpense'])->whereNumber('expense')->middleware('throttle:30,1,partner-expense');
    Route::post('/shelf-waste', [$p, 'storeWaste'])->middleware('throttle:60,1,partner-waste');
    Route::put('/families/{family}/waste-share', [$p, 'familyShare'])->whereNumber('family')->middleware('throttle:30,1,partner-waste');
    Route::get('/supply', [$c, 'supply']);
    Route::post('/supply/{supply}/receive', [$c, 'receive'])->whereNumber('supply')->middleware('throttle:60,1');
    Route::post('/supply/{supply}/reject', [$c, 'rejectSupply'])->whereNumber('supply')->middleware('throttle:60,1');
    Route::get('/sellable', [$c, 'sellable']);
    Route::post('/sales', [$c, 'sell'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    Route::post('/merged-sales', [$c, 'sellMerged'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    Route::post('/company-sales', [$c, 'sellCompany'])->withoutMiddleware(['throttle:api', 'throttle:300,1'])->middleware(['throttle:cashier-sale', \App\Http\Middleware\DedupeCashierSale::class]);
    Route::get('/merged', [$c, 'mergedIndex'])->middleware('throttle:60,1');
    Route::get('/merged/{key}', [$c, 'mergedShow'])->middleware('throttle:60,1');
    Route::post('/merged/{merged}/returns', [$c, 'mergedReturn'])->whereNumber('merged')->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::get('/sales', [$c, 'sales']);
    Route::get('/sales/{sale}', [$c, 'sale'])->whereNumber('sale');
    Route::get('/sales/{sale}/returnable', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'returnable'])->whereNumber('sale')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::post('/sales/{sale}/returns', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'store'])->whereNumber('sale')->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::get('/returns', [\App\Http\Controllers\Api\App\PartnerReturnsController::class, 'index']);
    Route::get('/online-products', [\App\Http\Controllers\Api\App\PartnerOnlineStoreController::class, 'index']);
    Route::post('/online-products/publish', [\App\Http\Controllers\Api\App\PartnerOnlineStoreController::class, 'publish'])->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::post('/online-products/hide', [\App\Http\Controllers\Api\App\PartnerOnlineStoreController::class, 'hide'])->middleware('throttle:30,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::post('/online-products/publish-all', [\App\Http\Controllers\Api\App\PartnerOnlineStoreController::class, 'publishAll'])->middleware('throttle:10,1')->middleware(\App\Http\Middleware\PartnerFinanceV2Gate::class);
    Route::get('/finance/wallet', [\App\Http\Controllers\Api\App\PartnerOnlineStoreController::class, 'wallet']);
});

// Partner P2 «حاسبة الضريبة والحد السنوي», P3 المطابقة والإغلاق, P4 «الأرشيف المالي والمحاسبي». Behind the finance V2 flag.
Route::middleware(['auth:sanctum', 'throttle:api', \App\Http\Middleware\PartnerFinanceV2Gate::class])->prefix('v1/app/partner/accounting')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\PartnerAccountingController::class;
    Route::get('/tax', [$c, 'tax'])->middleware('throttle:30,1');
    Route::post('/tax/estimates', [$c, 'storeEstimate'])->middleware('throttle:30,1');
    Route::get('/reconcile', [$c, 'reconcile'])->middleware('throttle:30,1');
    Route::get('/closings', [$c, 'closings']);
    Route::post('/closings', [$c, 'close'])->middleware('throttle:20,1');
    Route::post('/adjustments', [$c, 'adjust'])->middleware('throttle:20,1');
    Route::post('/statements/import', [$c, 'importStatement'])->middleware('throttle:10,1');
    Route::get('/archive', [$c, 'archiveStatus']);
    Route::post('/archive/download', [$c, 'archiveDownload'])->middleware('throttle:6,1');
    Route::post('/archive/jobs', [$c, 'archiveRequest'])->middleware('throttle:10,1');
    Route::get('/archive/jobs/{job}', [$c, 'archiveJob'])->whereNumber('job');
    Route::get('/archive/jobs/{job}/link', [$c, 'archiveLink'])->whereNumber('job')->middleware('throttle:30,1');
    Route::get('/archive/jobs/{job}/file', [$c, 'archiveFile'])->whereNumber('job')->middleware('throttle:10,1');
});

// Partner «المالية والمحاسبة».
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('v1/app/partner/finance')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\PartnerFinanceController::class;
    Route::get('/summary', [$c, 'summary']);
    Route::get('/detail', [$c, 'detail'])->middleware('throttle:30,1');
    Route::post('/settle', [$c, 'settle'])->middleware('throttle:20,1');
    Route::get('/settlements', [$c, 'settlements']);
    Route::get('/economics', [$c, 'economics']);
    Route::get('/requests', [$c, 'requests']);
    Route::post('/rates', [$c, 'rates'])->middleware('throttle:30,1');
    Route::get('/settlements/{settlement}/lines', [$c, 'statementLines'])->whereNumber('settlement');
    $w = \App\Http\Controllers\Api\App\PartnerWithdrawalController::class;
    Route::get('/withdrawals', [$w, 'index']);
    Route::post('/withdrawals/{withdrawal}/approve', [$w, 'approve'])->whereNumber('withdrawal')->middleware('throttle:20,1');
    Route::post('/withdrawals/{withdrawal}/reject', [$w, 'reject'])->whereNumber('withdrawal')->middleware('throttle:20,1');
    Route::post('/withdrawals/{withdrawal}/pay', [$w, 'pay'])->whereNumber('withdrawal')->middleware('throttle:20,1');
    Route::get('/withdrawals/{withdrawal}/receipt.pdf', [$w, 'receipt'])->whereNumber('withdrawal')->middleware('throttle:20,1');
    Route::get('/withdrawals/{withdrawal}', [$w, 'show'])->whereNumber('withdrawal');
    Route::get('/withdrawals/{withdrawal}/iban-certificate', [$w, 'certificate'])->whereNumber('withdrawal')->middleware('throttle:30,1');
    Route::get('/withdrawal-settings', [$w, 'settingsShow']);
    Route::put('/withdrawal-settings', [$w, 'settings'])->middleware('throttle:10,1');
    Route::get('/invoice-settings', [$w, 'invoiceSettingsShow']);
    Route::put('/invoice-settings', [$w, 'invoiceSettings'])->middleware('throttle:10,1');
    Route::put('/families/{family}/tax-status', [$w, 'familyTax'])->whereNumber('family')->middleware('throttle:20,1');
    Route::post('/settlements/{settlement}/approve', [$c, 'approvePayout'])->whereNumber('settlement')->middleware('throttle:10,1');
    Route::post('/settlements/{settlement}/pay', [$c, 'pay'])->whereNumber('settlement')->middleware('throttle:30,1');
    Route::post('/settlements/{settlement}/cancel', [$c, 'cancelSettlement'])->whereNumber('settlement')->middleware('throttle:10,1');
    Route::get('/settlements/{settlement}/families/{family}/receipt', [$c, 'receipt'])->whereNumber('settlement')->whereNumber('family');
    Route::get('/audits', [$c, 'audits']);
    Route::get('/stock', [$c, 'stock'])->middleware('throttle:30,1');
    // Accountant / financial reviewer members of the partner (owner manages; access tells the app who is signed in).
    $m = \App\Http\Controllers\Api\App\PartnerAccountingController::class;
    Route::get('/access', [$m, 'access']);
    Route::get('/members', [$m, 'members']);
    Route::post('/members', [$m, 'addMember'])->middleware('throttle:20,1');
    Route::delete('/members/{member}', [$m, 'revokeMember'])->whereNumber('member')->middleware('throttle:20,1');
});

// Family portal (a partner's own families). Its own session token, never a Sanctum token.
Route::get('v1/app/partner-products/{product}/image', [\App\Http\Controllers\Api\App\PartnerOnlineStoreController::class, 'image'])->whereNumber('product')->middleware('throttle:240,1');
Route::prefix('v1/app/partner-family')->group(function (): void {
    $c = \App\Http\Controllers\Api\App\PartnerFamilyPortalController::class;
    Route::get('/invite/{token}', [$c, 'invite'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:60,1');
    Route::post('/register', [$c, 'register'])->middleware('throttle:10,1');
    // No wait for people on a wrong PIN; only a silent ceiling against bots.
    Route::post('/login', [$c, 'login'])->middleware('throttle:300,1');
    Route::middleware([\App\Http\Middleware\PartnerFamilySessionAuth::class, 'throttle:120,1'])->group(function () use ($c): void {
        Route::get('/me', [$c, 'me']);
        Route::patch('/me', [$c, 'updateMe'])->middleware('throttle:30,1');
        Route::get('/contract', [$c, 'contract']);
        Route::post('/contract/sign', [$c, 'signContract'])->middleware('throttle:10,1');
        $t = \App\Http\Controllers\Api\App\PartnerFamilyTradeController::class;
        Route::get('/products', [$t, 'products']);
        Route::post('/products', [$t, 'storeProduct'])->middleware('throttle:60,1');
        Route::post('/products/{product}', [$t, 'updateProduct'])->whereNumber('product')->middleware('throttle:60,1');
        Route::get('/supply', [$t, 'supply']);
        Route::post('/supply', [$t, 'storeSupply'])->middleware('throttle:30,1');
        Route::post('/supply-product', [$t, 'supplyProduct'])->middleware('throttle:30,1');
        $w = \App\Http\Controllers\Api\App\PartnerWithdrawalController::class;
        Route::get('/withdrawals', [$w, 'familyIndex']);
        Route::post('/withdrawals', [$w, 'familyStore'])->middleware('throttle:10,1');
        Route::post('/withdrawals/{withdrawal}/acknowledge', [$w, 'familyAcknowledge'])->whereNumber('withdrawal')->middleware('throttle:20,1');
        Route::get('/withdrawals/{withdrawal}/receipt.pdf', [$w, 'familyReceipt'])->whereNumber('withdrawal')->middleware('throttle:20,1');
        Route::get('/sales', [$t, 'sales']);
        Route::get('/dues', [$t, 'dues']);
        Route::post('/settlement-requests', [$t, 'requestSettlement'])->middleware('throttle:30,1');
        Route::post('/settlements/{settlement}/acknowledge', [$t, 'acknowledge'])->whereNumber('settlement')->middleware('throttle:30,1');
        Route::post('/settlements/{settlement}/approve', [$t, 'approveStatement'])->whereNumber('settlement')->middleware('throttle:30,1');
        Route::post('/settlements/{settlement}/dispute', [$t, 'disputeStatement'])->whereNumber('settlement')->middleware('throttle:30,1');
        Route::get('/settlements/{settlement}/lines', [$t, 'statementLines'])->whereNumber('settlement');
        Route::get('/settlements/{settlement}/receipt', [$t, 'receipt'])->whereNumber('settlement');
        Route::delete('/settlement-requests', [$t, 'cancelRequest'])->middleware('throttle:30,1');
        Route::post('/supply/{supply}/cancel', [$t, 'cancelSupply'])->whereNumber('supply')->middleware('throttle:30,1');
        Route::get('/returns', [$t, 'returns']);
        Route::get('/insights', [$t, 'insights']);
        Route::get('/notifications', [$t, 'notifications']);
        Route::post('/notifications/read', [$t, 'readNotifications'])->middleware('throttle:60,1');
        Route::post('/pin', [$c, 'changePin']);
        Route::post('/logout', [$c, 'logout']);
    });
});

/* «ربط جهاز»: a device scans the owner's one-time code from حسابي (no login). */
Route::post('v1/devices/link', [\App\Http\Controllers\Api\App\DeviceLinkController::class, 'link'])->middleware('throttle:10,1');

/* «شاشتك في جوالك»: the customer's phone at a counter sticker (no sign-in; a random key per phone). */
Route::post('v1/p/{token}/ack', [\App\Http\Controllers\Api\Presentations\PublicPresentationController::class, 'acknowledge'])
    ->where('token', '[a-f0-9]{48}')->middleware('throttle:20,1');

/* The customer's stars after collecting (no sign-in; the order's token is the key). */
Route::post('v1/order-review/{token}', [\App\Http\Controllers\Api\Receipts\PublicPagerController::class, 'review'])
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:order-status');

Route::prefix('v1/mirror/{token}')->where(['token' => '[A-Za-z0-9]{40}'])->group(function (): void {
    Route::post('/join', [\App\Http\Controllers\Api\Receipts\PublicMirrorController::class, 'join'])->middleware('throttle:30,1');
    Route::get('/state', [\App\Http\Controllers\Api\Receipts\PublicMirrorController::class, 'state'])->middleware('throttle:order-status');
});

/* Self-service ordering: the customer's phone sends the order and follows it (no sign-in). */
Route::prefix('v1/self-order/{token}')->where(['token' => '[A-Za-z0-9]{16,40}'])->group(function (): void {
    Route::post('/orders', [\App\Http\Controllers\Api\Receipts\PublicSelfOrderController::class, 'place'])->middleware('throttle:self-order-place');
    Route::get('/orders/{order}/status', [\App\Http\Controllers\Api\Receipts\PublicSelfOrderController::class, 'status'])
        ->where('order', '[A-Za-z0-9]{40}')->middleware('throttle:order-status');
});

/* Menu screens (TV / iPad): pairing code, menu feed and the receipt QR after payment. */
Route::prefix('v1/screens')->group(function (): void {
    Route::post('/pair', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'pair'])->middleware('throttle:10,1');
    Route::get('/pair/{poll}', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'pollPair'])->middleware('throttle:60,1');
    Route::get('/feed', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'feed'])->middleware('throttle:60,1');
    Route::get('/receipt', [\App\Http\Controllers\Api\App\CashierScreenController::class, 'receipt'])->middleware('throttle:90,1');
});

// ZAD SECURITY: dashboard-only APIs. Every authenticated route outside the app
// (api/v1/...) needs a dashboard sign-in; app tokens get 403. Must stay last.
$zadDashboardSelfService = [
    'api/me',
    'api/auth/logout',
    'api/auth/logout-all',
    'api/profile',
    'api/profile/password',
    'api/profile/photo',
    'api/profile/photo/content',
    'api/system/dictionaries',
    'api/digital-employee-order-tasks',
];
foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
    $uri = $route->uri();
    if (! str_starts_with($uri, 'api/') || str_starts_with($uri, 'api/v1/') || in_array($uri, $zadDashboardSelfService, true)) {
        continue;
    }
    // Read the route's own list: gatherMiddleware() would cache it before we add ours.
    if (! in_array('auth:sanctum', (array) $route->middleware(), true)) {
        continue;
    }
    $route->middleware(\App\Http\Middleware\EnsureDashboardToken::class);
}
