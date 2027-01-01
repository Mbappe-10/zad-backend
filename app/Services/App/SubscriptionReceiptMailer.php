<?php

namespace App\Services\App;

use App\Mail\SubscriptionReceiptMail;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the invoice of every paid subscription (store plans, cashier, partner). The app asks for it
 * right after paying; the scheduler sends the ones whose buyer closed the app before that.
 */
class SubscriptionReceiptMailer
{
    public const SENT = 'sent';

    public const OFF = 'off';

    public const FAILED = 'failed';

    /** The scheduler looks back this far, so setting mail up later never emails old invoices. */
    private const LOOK_BACK_HOURS = 24;

    public function __construct(private readonly FamilySubscriptionReceiptService $receipts) {}

    public static function mailReady(): bool
    {
        return ! in_array((string) config('mail.default'), ['log', 'array', ''], true)
            && filled(config('mail.from.address')) && config('mail.from.address') !== 'hello@example.com';
    }

    /** The shop's email, or the email of the account that paid. */
    public function recipient(FamilyStorePurchase $purchase, ?User $payer = null): ?string
    {
        // A directly paid invoice is written by the platform owner, who is not the buyer.
        $payer ??= $purchase->created_by && $purchase->mode !== ManualCashierInvoiceService::MODE ? User::query()->find($purchase->created_by) : null;
        $shop = ProductiveFamily::query()->whereKey($purchase->productive_family_id)->value('email');
        foreach ([$shop, $payer?->email] as $email) {
            if (filter_var((string) $email, FILTER_VALIDATE_EMAIL)) {
                return (string) $email;
            }
        }

        return null;
    }

    public function send(FamilyStorePurchase $purchase, ?string $email): string
    {
        if (! self::mailReady() || $email === null) {
            return self::OFF;
        }
        // One email per purchase every 10 minutes: the app and the scheduler never send it twice.
        if (! Cache::add('receipt-email:'.$purchase->id, true, now()->addMinutes(10))) {
            return self::SENT;
        }
        try {
            $family = ProductiveFamily::query()->findOrFail($purchase->productive_family_id);
            $storeName = (string) (Store::query()->where('productive_family_id', $family->id)->value('name_ar') ?: $family->owner_name);
            Mail::to($email)->send(new SubscriptionReceiptMail($purchase, $storeName, $this->receipts->pdf($purchase)));
        } catch (Throwable $e) {
            Cache::forget('receipt-email:'.$purchase->id);
            report($e);

            return self::FAILED;
        }
        FamilyStorePurchase::query()->whereKey($purchase->id)->update(['receipt_emailed_at' => now()]);

        return self::SENT;
    }

    /** Sends the invoices that did not reach their buyer yet. Returns how many went out. */
    public function sendWaiting(int $limit = 20): int
    {
        if (! self::mailReady()) {
            return 0;
        }
        $sent = 0;
        $waiting = FamilyStorePurchase::query()->where('status', 'paid')->whereNotNull('receipt_snapshot')
            ->whereNull('receipt_emailed_at')->where('paid_at', '>=', now()->subHours(self::LOOK_BACK_HOURS))
            ->orderBy('id')->get()
            ->reject(fn (FamilyStorePurchase $p): bool => Cache::has('receipt-email-retry:'.$p->id))->take($limit);
        foreach ($waiting as $purchase) {
            $email = $this->recipient($purchase);
            $result = $this->send($purchase, $email);
            if ($result === self::SENT) {
                $sent++;
            } else {
                // No address or a mail fault: try again later instead of every minute.
                Cache::put('receipt-email-retry:'.$purchase->id, true, now()->addMinutes(15));
            }
        }

        return $sent;
    }
}
