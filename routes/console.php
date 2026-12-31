<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\PlatformControl;
use Illuminate\Support\Facades\DB;

Artisan::command('orders:remind-scheduled', function (): void {
    $settings = PlatformControl::cachedValues()['orders_sales'] ?? [];
    $offsets = $settings['scheduleReminderHours'] ?? [48, 24, 5];
    sort($offsets, SORT_NUMERIC);
    $now = now('UTC');
    $previous = 0;
    foreach ($offsets as $hours) {
        // Only send the current interval after downtime or a short-notice booking.
        $due = DB::table('order_schedules as s')
            ->join('orders as o', 'o.id', '=', 's.order_id')
            ->join('stores', 'stores.id', '=', 'o.store_id')
            ->join('app_profiles as p', 'p.productive_family_id', '=', 'stores.productive_family_id')
            ->whereNull('o.deleted_at')
            ->whereIn('o.status', ['pending', 'accepted', 'preparing'])
            ->where('s.family_status', 'confirmed')
            ->where('s.delivery_at', '>', $now->copy()->addHours($previous))
            ->where('s.delivery_at', '<=', $now->copy()->addHours((int) $hours))
            ->select('o.number', 's.order_id', 's.delivery_at', 'p.user_id')
            ->orderBy('s.order_id')->orderBy('p.user_id')->cursor();
        foreach ($due as $row) {
            DB::table('in_app_notifications')->insertOrIgnore([
                'user_id' => $row->user_id,
                'title' => 'تذكير بموعد طلب مجدول',
                'body' => "اقترب موعد تسليم الطلب {$row->number}. راجع تفاصيل الموعد.",
                'action_url' => '/family/orders',
                'data' => json_encode(['order_id' => $row->order_id, 'hours' => $hours], JSON_THROW_ON_ERROR),
                'idempotency_key' => hash('sha256', "schedule|{$row->order_id}|{$row->delivery_at}|{$hours}|{$row->user_id}"),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $previous = (int) $hours;
    }
});

Schedule::command('orders:remind-scheduled')->everyMinute()->withoutOverlapping();

// Paid orders nobody accepted and ready orders without a courier: one reminder, then the owner.
Artisan::command('orders:alerts', function (): void {
    $alerts = app(\App\Services\Notifications\OrderAlertService::class);
    \App\Models\Order::query()->with(['store', 'schedule'])
        ->whereIn('status', ['pending', 'ready'])
        ->where('updated_at', '>=', now()->subHours(\App\Services\Notifications\OrderAlertService::MAX_AGE_HOURS))
        ->orderBy('id')->limit(300)->get()
        ->each(fn (\App\Models\Order $order) => $alerts->handle($order));
})->purpose('Remind families and couriers about waiting orders');

Schedule::command('orders:alerts')->everyMinute()->withoutOverlapping(5);

// A ride asked for «after 20 minutes» is offered to the couriers when its time comes.
Artisan::command('courier:release', function (): void {
    app(\App\Services\App\CashierCourierService::class)->releaseDue();
})->purpose('Offer cashier courier rides whose goods are ready');

Schedule::command('courier:release')->everyMinute()->withoutOverlapping(5);

// One reminder a day at most for a commission marketer who asked for them, between 10:00 and 21:00.
Artisan::command('marketers:motivate', function (): void {
    $content = app(\App\Services\Marketers\MarketerContentService::class);
    $now = \Carbon\CarbonImmutable::now(\App\Services\Marketers\MarketerLedger::ZONE);
    if (! \App\Models\MarketerSetting::current()->messages_enabled) {
        return;
    }
    \App\Models\Marketer::query()->where('status', 'active')->whereNotNull('coupon_code')->where('message_frequency', '<>', 'off')
        ->where('unanswered', '<', 3)->orderBy('id')->each(function (\App\Models\Marketer $m) use ($content, $now): void {
            $message = $content->reminder($m, $now);
            if ($message !== null && app(\App\Services\Marketers\MarketerNotifier::class)->event($m, 'remind|'.$now->toDateString(), 'زاد سينك', $message['text'])) {
                $m->update(['last_message_at' => now(), 'unanswered' => $m->unanswered + 1]);
            }
        });
})->purpose('Remind commission marketers, once a day at most');

Schedule::command('marketers:motivate')->hourlyAt(7)->withoutOverlapping(10);

// «سلتك تنتظرك»: one reminder to a customer who left the cart. Off until the owner turns it on.
Artisan::command('carts:remind', function (): void {
    $this->info('sent: '.app(\App\Services\Market\CartReminderService::class)->run());
})->purpose('Remind customers about the cart they left');

Schedule::command('carts:remind')->everyTenMinutes()->withoutOverlapping(10);

// The digital company's morning: news, what needs the owner, and one report. Off until he turns it on.
Artisan::command('company:morning', function (): void {
    $settings = \App\Http\Controllers\Api\Admin\CompanyBrainController::settings();
    if (! $settings->enabled) {
        return;
    }
    app(\App\Services\Company\CompanyNewsReader::class)->read($settings->feeds);
    app(\App\Services\Company\CompanyWatch::class)->record();
    if (! $settings->morning_report) {
        return;
    }
    $report = app(\App\Services\Company\CompanyBrain::class)->morning();
    $day = now('Asia/Riyadh')->toDateString();
    foreach (\App\Models\User::query()->where('is_platform_owner', true)->pluck('id') as $ownerId) {
        $note = \App\Models\InAppNotification::query()->firstOrCreate(['idempotency_key' => hash('sha256', "company-morning|{$ownerId}|{$day}")],
            ['user_id' => $ownerId, 'type' => 'transactional', 'title' => 'تقرير اليوم من زاد AI', 'body' => \Illuminate\Support\Str::limit($report, 480), 'action_url' => '/notifications', 'data' => ['company' => $day]]);
        if ($note->wasRecentlyCreated) {
            DB::table('digital_workgroup_messages')->insert(['owner_id' => $ownerId, 'channel' => 'general', 'kind' => 'digital', 'author' => 'زاد AI',
                'recipient' => 'المالك', 'body' => $report, 'created_at' => now()]);
        }
    }
})->purpose('One morning report from the platform numbers');

Schedule::command('company:morning')->dailyAt('08:40')->timezone('Asia/Riyadh')->withoutOverlapping(30);

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('journey:purge-expired')
    ->everyFiveMinutes()
    ->withoutOverlapping(30)
    ->appendOutputTo(
        storage_path('logs/journey-retention.log'),
    );

Schedule::command('order-chat:purge-expired')
    ->dailyAt('03:15')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->appendOutputTo(
        storage_path('logs/order-chat-retention.log'),
    );

// «على كيفك»: photos, voice notes and chat text go with the same retention days as order chats.
Schedule::command('custom-requests:purge-expired')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);

Schedule::command('order-settlement:release-due')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->appendOutputTo(
        storage_path('logs/order-settlements.log'),
    );


/* ZAD_AUTOMATIC_SETTLEMENT_RELEASE_V1 */
Schedule::command('order-settlement:release-due')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('family-subscriptions:reconcile', function (): void {
    \App\Models\FamilyStorePurchase::query()
        ->whereIn('status', ['pending', 'expired', 'unknown'])
        ->whereNotNull('given_id')
        ->where('created_at', '>=', now()->subDays(2))
        ->where(function ($query): void {
            $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinutes(1));
        })
        ->orderBy('id')->limit(50)->get()->each(function ($purchase): void {
            try {
                app(\App\Services\App\FamilyStorePurchaseService::class)->reconcile($purchase);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Family subscription payment reconciliation failed', [
                    'purchase_id' => $purchase->id, 'error' => $e->getMessage(),
                ]);
            }
        });
})->purpose('Verify pending family subscriptions directly with Moyasar');

Schedule::command('family-subscriptions:reconcile')->everyMinute()->withoutOverlapping();

// The invoice reaches the buyer's email even if the app was closed right after paying.
Artisan::command('family-subscriptions:email-receipts', function (): void {
    $this->info((string) app(\App\Services\App\SubscriptionReceiptMailer::class)->sendWaiting());
})->purpose('Email the invoices of paid subscriptions that were not emailed yet');
Schedule::command('family-subscriptions:email-receipts')->everyMinute()->withoutOverlapping(10);
Artisan::command('orders:expire-unaccepted', function (): void {
    $gate = app(\App\Services\App\PlatformOperationGate::class);
    if (! $gate->enabled('operations', 'schedulerEnabled', true)) {
        return;
    }
    $minutes = (int) $gate->number('orders_sales', 'automaticOrderExpiryMinutes', 0);
    if ($minutes < 1) {
        return;
    }
    DB::table('orders')
        ->whereNull('deleted_at')
        ->where('status', 'pending')
        ->where('payment_status', 'unpaid')
        ->where('created_at', '<=', now('UTC')->subMinutes($minutes))
        ->update(['status' => 'cancelled', 'cancelled_at' => now('UTC'), 'updated_at' => now('UTC')]);
});

Schedule::command('orders:expire-unaccepted')->everyMinute()->withoutOverlapping();

// Startup diagnostic: shows which commit runs, which database it talks to,
// and where the family-store tables really live. Never fails the boot.
Artisan::command('zad:db-diagnose', function (): void {
    try {
        $c = DB::connection();
        $this->line('ZAD-DIAG commit='.(getenv('RENDER_GIT_COMMIT') ?: 'unknown')
            .' host='.$c->getConfig('host').' db='.$c->getDatabaseName());
        $row = DB::selectOne('select current_database() as db, current_schema() as schema, current_setting(\'search_path\') as path, current_user as usr');
        $this->line("ZAD-DIAG server db={$row->db} schema={$row->schema} search_path={$row->path} user={$row->usr}");
        foreach (DB::select("select table_schema, table_name from information_schema.tables where table_name in ('migrations','family_store_plans','family_store_grants','family_store_purchases') order by table_name, table_schema") as $t) {
            $this->line("ZAD-DIAG table {$t->table_schema}.{$t->table_name}");
        }
        foreach (DB::table('migrations')->where('migration', 'like', '2026_11_2%')->orderBy('id')->get(['migration', 'batch']) as $m) {
            $this->line("ZAD-DIAG ran {$m->migration} batch={$m->batch}");
        }
    } catch (\Throwable $e) {
        $this->line('ZAD-DIAG failed: '.$e->getMessage());
    }
})->purpose('Print database diagnostics at startup');

Schedule::command('sale-receipts:sync --limit=300')->everyTenMinutes()->withoutOverlapping();

Artisan::command('zad:cashier-purge-media', function (): void {
    $days = app(\App\Services\App\CashierZadService::class)->settings()['media_retention_days'];
    $count = app(\App\Services\App\CashierBatchService::class)->purgePhotos($days);
    $this->info("Deleted {$count} packaging photos older than {$days} days.");
})->purpose('Delete Cashier Zad packaging photos after the retention period');

Schedule::command('zad:cashier-purge-media')->dailyAt('03:30')->withoutOverlapping();

// ZATCA phase 2: report simplified invoices / credit notes and retry anything still pending (24-hour window).
Artisan::command('zad:zatca-submit', function (): void {
    $sent = app(\App\Services\App\ZatcaService::class)->submitPending(200);
    if ($sent > 0) {
        $this->info("ZATCA documents processed: {$sent}");
    }
})->purpose('Send pending ZATCA e-invoices');
Schedule::command('zad:zatca-submit')->everyMinute()->withoutOverlapping(10);

// Cashier Zad Pro supply: every morning, draft purchase orders for materials at their
// alert level, refill transfers for branches under their par level, and remind owners
// about supplier invoices that are due.
Artisan::command('zad:cashier-supply-daily', function (): void {
    $supply = app(\App\Services\App\CashierSupplyService::class);
    if (! $supply->ready()) {
        return;
    }
    $inventory = app(\App\Services\App\CashierInventoryService::class);
    $storeIds = DB::table('cashier_materials')->whereNotNull('low_alert')->distinct()->pluck('store_id')
        ->merge(DB::table('cashier_branches')->where('is_main', false)->distinct()->pluck('store_id'))
        ->merge(DB::table('cashier_purchases')->where('status', 'received')->whereColumn('paid', '<', 'total')->distinct()->pluck('store_id'))
        ->unique();
    foreach ($storeIds as $id) {
        $store = \App\Models\Store::query()->find($id);
        if (! $store || ! $inventory->active($store)) {
            continue;
        }
        try {
            $supply->runDaily($store);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('cashier supply daily failed', ['store' => $id, 'error' => $e->getMessage()]);
        }
    }
})->purpose('Draft reorders and branch refills, remind about due supplier invoices');

Schedule::command('zad:cashier-supply-daily')->dailyAt('06:10')->timezone('Asia/Riyadh')->withoutOverlapping(30);

// Staff days left open (no lock, no shift close) end at the employee's last activity.
Artisan::command('zad:cashier-attendance-close', function (): void {
    $this->info('closed '.app(\App\Services\App\CashierGrowthService::class)->closeStale());
})->purpose('Close attendance records left open for more than 16 hours');

Schedule::command('zad:cashier-attendance-close')->hourly()->withoutOverlapping(10);

// Campaign analytics: TikTok spend / impressions every hour (no-op until the token is set).
Schedule::command('zad:sync-tiktok-ads --days=3')->hourly()->withoutOverlapping();

Artisan::command('partners:coupon-expiry', function (): void {
    $sent = app(\App\Services\Partners\PartnerStoreCouponService::class)->notifyExpiry();
    $this->info("partner store coupon expiry notices checked: {$sent}");
})->purpose('Notify partners about store coupons that expire soon or expired');

Schedule::command('partners:coupon-expiry')->hourly()->withoutOverlapping();

// P1.5: units held by online orders left unpaid go back on sale (the order itself is untouched).
Artisan::command('partners:release-stale-reservations {--minutes=}', function (): void {
    $n = app(\App\Services\Partners\PartnerOnlineOrderService::class)->releaseStale($this->option('minutes') ? (int) $this->option('minutes') : null);
    $this->info("released {$n} orders");
})->purpose('Release partner online reservations of unpaid orders past the hold time');
\Illuminate\Support\Facades\Schedule::command('partners:release-stale-reservations')->everyFiveMinutes()->withoutOverlapping();

// Temporary IBAN certificates: erased once the request is decided; retried here if an erase failed.
Artisan::command('partners:purge-iban-certificates', function (): void {
    $this->info('erased '.app(\App\Services\Partners\PartnerWithdrawalService::class)->purgeDue());
})->purpose('Erase decided withdrawal IBAN certificates');
Schedule::command('partners:purge-iban-certificates')->hourly()->withoutOverlapping();


// P4 «الأرشيف المالي»: archives are built here, in the scheduler's own process, never inside a web request.
// Lowest CPU priority so the cashier and the app stay fast while a big archive is being prepared.
Artisan::command('partners:archive-work {--max=3}', function (): void {
    if (function_exists('proc_nice')) {
        @proc_nice(19);
    }
    @ini_set('memory_limit', '1024M');
    $n = app(\App\Services\Partners\PartnerArchiveService::class)->work((int) $this->option('max'));
    if ($n > 0) {
        $this->info("archives built: {$n}");
    }
})->purpose('Builds queued partner archives in the background');
Schedule::command('partners:archive-work')->everyMinute()->withoutOverlapping(120)->runInBackground();

// Each quarter the archive of the quarter that just ended is prepared and the partner is told to download it.
Artisan::command('partners:archive-quarterly', function (): void {
    $this->info('queued: '.app(\App\Services\Partners\PartnerArchiveService::class)->queueQuarterly());
})->purpose('Queues the quarterly archive for every active partner');
Schedule::command('partners:archive-quarterly')->dailyAt('02:20')->timezone('Asia/Riyadh')->withoutOverlapping(30);

// Prepared archive files are deleted after their keep period (default 6 months). The records stay.
Artisan::command('partners:archive-expire', function (): void {
    $this->info('expired: '.app(\App\Services\Partners\PartnerArchiveService::class)->expire());
})->purpose('Deletes prepared archive files past their keep date');
Schedule::command('partners:archive-expire')->dailyAt('03:10')->timezone('Asia/Riyadh')->withoutOverlapping(30);


// «الملف الضريبي والمحاسبي» of cashier shops: built in the scheduler's process, low priority; quarterly
// files are queued for every shop that sold, and files past their keep date are deleted (records stay).
Artisan::command('cashier:tax-file-work {--max=3}', function (): void {
    if (function_exists('proc_nice')) {
        @proc_nice(19);
    }
    @ini_set('memory_limit', '1024M');
    $n = app(\App\Services\App\CashierArchiveService::class)->work((int) $this->option('max'));
    if ($n > 0) {
        $this->info("tax files built: {$n}");
    }
})->purpose('Builds queued cashier tax files in the background');
Schedule::command('cashier:tax-file-work')->everyMinute()->withoutOverlapping(120)->runInBackground();
Artisan::command('cashier:tax-file-quarterly', function (): void {
    $this->info('queued: '.app(\App\Services\App\CashierArchiveService::class)->queueQuarterly());
})->purpose('Queues the quarterly tax file for every cashier shop that sold');
Schedule::command('cashier:tax-file-quarterly')->dailyAt('02:40')->timezone('Asia/Riyadh')->withoutOverlapping(30);
Artisan::command('cashier:tax-file-expire', function (): void {
    $this->info('expired: '.app(\App\Services\App\CashierArchiveService::class)->expire());
})->purpose('Deletes cashier tax files past their keep date');
Schedule::command('cashier:tax-file-expire')->dailyAt('03:20')->timezone('Asia/Riyadh')->withoutOverlapping(30);

// Render runs only `schedule:work` (no separate queue worker), so queued jobs — notification
// campaigns and their push deliveries included — never ran. Drain the queues every minute.
Schedule::command('queue:work --queue='.config('notifications.queue', 'notifications').',default --stop-when-empty --max-time=55 --tries=3 --timeout=50')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// «زاد AI»: delete chat messages older than 24 hours (questions and answers only).
Schedule::call(function (): void {
    \App\Services\App\ZadAi\ZadAiService::purge();
    \App\Services\App\ZadAi\ZadAiWatch::purge();
})->hourly()->name('zad-ai-purge')->withoutOverlapping(10);
// «زاد AI» speaks first: 9 AM brief, Saturday weekly report, «عين المالك» every 15 minutes.
Schedule::call(fn () => \App\Services\App\ZadAi\ZadAiWatch::morning())->dailyAt('09:00')->timezone('Asia/Riyadh')->name('zad-ai-morning')->withoutOverlapping(30);
Schedule::call(fn () => \App\Services\App\ZadAi\ZadAiWatch::weekly())->weeklyOn(6, '09:15')->timezone('Asia/Riyadh')->name('zad-ai-weekly')->withoutOverlapping(30);
Schedule::call(fn () => \App\Services\App\ZadAi\ZadAiWatch::scan())->everyFifteenMinutes()->name('zad-ai-scan')->withoutOverlapping(10);
