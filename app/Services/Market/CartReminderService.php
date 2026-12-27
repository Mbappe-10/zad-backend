<?php

namespace App\Services\Market;

use App\Jobs\Notifications\SendCartReminderPushJob;
use App\Models\CartReminder;
use App\Models\CartSnapshot;
use App\Models\InAppNotification;
use App\Models\MarketMessageSetting;
use App\Models\MarketOffer;
use App\Models\NotificationDeviceToken;
use App\Models\NotificationPreference;
use App\Models\Order;
use App\Models\PartnerAccount;
use App\Models\Product;
use App\Services\App\PlatformOperationGate;
use App\Services\Notifications\NotificationActor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * «سلتك تنتظرك»: one push to a customer who filled a cart and left it. Only to people who said yes to
 * offers, in the hours the owner chose, and once in the days he chose. Partner stores are left alone.
 * When the owner adds the delivery help, the reminder is a promise: the server keeps it for its days.
 */
class CartReminderService
{
    /** A cart older than this is history; reminding about it would only annoy. */
    private const MAX_AGE_HOURS = 48;

    /** An order counts as the reminder's result for this many days. */
    private const RESULT_DAYS = 3;

    /** @param list<array{product_id: int, quantity: int}> $items */
    public function remember(NotificationActor $actor, array $items, ?string $phoneSession = null): void
    {
        $key = $actor->key();
        $session = $actor->guest === null ? $phoneSession : (string) $actor->guest->getKey();
        if ($actor->user !== null && $session !== null) {
            CartSnapshot::query()->where('actor_key', 'guest:'.$session)->delete(); // the same phone before signing in
        }
        $quantities = collect($items)->pluck('quantity', 'product_id')->map(fn ($q) => (int) $q)->sortKeys();
        $products = $quantities->isEmpty() || ! MarketMessageSetting::current()->cart_enabled ? collect()
            : Product::query()->whereIn('id', $quantities->keys())->get(['id', 'store_id', 'price']);
        if ($products->isEmpty()) {
            CartSnapshot::query()->where('actor_key', $key)->delete();

            return;
        }
        $storeId = (int) $products->first()->store_id;
        $products = $products->where('store_id', $storeId);
        $hash = hash('sha256', $storeId.'|'.$quantities->toJson());
        $cart = CartSnapshot::query()->firstOrNew(['actor_key' => $key]);
        if ($cart->contents_hash === $hash) {
            return; // the app sent the same cart again: he did not come back to it
        }
        $cart->fill(['user_id' => $actor->user?->id, 'guest_session_id' => $session, 'store_id' => $storeId, 'contents_hash' => $hash, 'changed_at' => now(),
            'subtotal' => round($products->sum(fn (Product $p) => (float) $p->price * $quantities[$p->id]), 2)])->save();
    }

    public function run(): int
    {
        $this->linkOrders();
        CartSnapshot::query()->where('changed_at', '<', now()->subDays(7))->delete();
        $s = MarketMessageSetting::current();
        $hour = now('Asia/Riyadh')->hour;
        if (! $s->cart_enabled || $hour < $s->cart_from_hour || $hour >= $s->cart_to_hour
            || ! app(PlatformOperationGate::class)->enabled('services', 'firebaseEnabled', true)) {
            return 0;
        }
        $sent = 0;
        CartSnapshot::query()->with('store')
            ->whereBetween('changed_at', [now()->subHours(self::MAX_AGE_HOURS), now()->subMinutes($s->cart_after_minutes)])
            ->lazyById(200)->each(function (CartSnapshot $cart) use ($s, &$sent): void {
                try {
                    $sent += $this->remind($cart, $s) ? 1 : 0;
                } catch (Throwable $exception) {
                    report($exception); // one bad cart never stops the rest
                }
            });

        return $sent;
    }

    private function remind(CartSnapshot $cart, MarketMessageSetting $s): bool
    {
        $reader = $cart->user_id !== null ? ['user_id' => $cart->user_id] : ['guest_session_id' => $cart->guest_session_id];
        $store = $cart->store;
        if ($store === null || $store->status !== 'active' || ! $store->is_open
            || PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->exists()
            || CartReminder::query()->where('sent_at', '>', now()->subDays($s->cart_every_days))
                ->where(fn (Builder $q) => $q->where('guest_session_id', $cart->guest_session_id ?? '-')->orWhere('user_id', $cart->user_id ?? 0))->exists()
            || Order::query()->where('guest_session_id', $cart->guest_session_id ?? '-')->where('created_at', '>=', $cart->changed_at)
                ->where(fn (Builder $q) => $q->where('payment_status', Order::PAYMENT_PAID)
                    ->orWhereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED, Order::STATUS_REJECTED]))->exists()) {
            return false;
        }
        $phones = $this->phones($reader);
        if ($phones->isEmpty()) {
            return false;
        }
        $offer = $s->cart_offer_enabled && $cart->guest_session_id !== null; // promise only what an order can be matched to
        $words = ['{store}' => (string) $store->name_ar, '{min}' => $this->number($s->cart_min_subtotal),
            '{cap}' => $this->number($s->cart_delivery_cap), '{days}' => (string) $s->cart_offer_days];
        $note = InAppNotification::query()->firstOrCreate(
            ['idempotency_key' => hash('sha256', 'cart|'.$cart->actor_key.'|'.$cart->changed_at->timestamp)],
            [...$reader, 'type' => 'marketing', 'title' => strtr($s->cart_title, $words),
                'body' => strtr($s->cart_body.($offer ? ' '.$s->cart_offer_text : ''), $words), 'action_url' => '/cart', 'data' => ['cart' => 'reminder']],
        );
        if (! $note->wasRecentlyCreated) {
            return false;
        }
        CartReminder::query()->create(['user_id' => $cart->user_id, 'guest_session_id' => $cart->guest_session_id, 'store_id' => $cart->store_id, 'subtotal' => $cart->subtotal, 'sent_at' => now(),
            'offer_min' => $offer ? $s->cart_min_subtotal : null, 'offer_cap' => $offer ? $s->cart_delivery_cap : null,
            'offer_until' => $offer ? now()->addDays($s->cart_offer_days) : null]);
        $phones->each(fn ($deviceId) => SendCartReminderPushJob::dispatch((int) $note->id, (int) $deviceId));

        return true;
    }

    /** The delivery help this order's customer was promised in his reminder, good for one order. */
    public function promisedTo(Order $order): ?MarketOffer
    {
        $reminder = CartReminder::query()->whereNotNull('offer_cap')->where('offer_until', '>', now())
            ->where('guest_session_id', $order->guest_session_id ?: '-')
            ->latest('id')->first();
        if ($reminder === null) {
            return null;
        }
        $offer = new MarketOffer(['kind' => 'delivery', 'title' => 'التوصيل علينا لين '.$this->number($reminder->offer_cap).' ريال',
            'min_subtotal' => $reminder->offer_min, 'min_items' => 0, 'max_cost' => $reminder->offer_cap, 'max_orders' => 1]);
        $offer->ownCode = 'OFFER-CART-'.$reminder->id;

        return $offer;
    }

    /** How many were reminded, how many of them then paid for an order, and what they bought. */
    public function results(): array
    {
        $orders = CartReminder::query()->join('orders', 'orders.id', '=', 'cart_reminders.order_id');

        return ['sent' => CartReminder::query()->count(), 'returned' => (clone $orders)->count(),
            'sales' => round((float) (clone $orders)->sum('orders.subtotal'), 2),
            'cost' => round((float) \App\Models\OrderCouponUsage::query()->where('coupon_code', 'like', 'OFFER-CART-%')->where('status', 'consumed')->sum('discount_amount'), 2)];
    }

    private function linkOrders(): void
    {
        CartReminder::query()->whereNull('order_id')->where('sent_at', '>', now()->subDays(self::RESULT_DAYS + 1))->get()
            ->each(function (CartReminder $r): void {
                $id = Order::query()->where('guest_session_id', $r->guest_session_id ?? '-')->where('payment_status', Order::PAYMENT_PAID)
                    ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REJECTED])
                    ->whereBetween('created_at', [$r->sent_at, $r->sent_at->copy()->addDays(self::RESULT_DAYS)])->orderBy('id')->value('id');
                if ($id !== null) {
                    $r->update(['order_id' => $id]);
                }
            });
    }

    /** Phones that allowed notifications and said yes to offers. */
    private function phones(array $reader): Collection
    {
        $choice = NotificationPreference::query()->where($reader)->first();
        if ($choice?->marketing_enabled !== true || $choice->push_enabled === false) {
            return collect();
        }

        return NotificationDeviceToken::query()->where($reader)->whereNull('revoked_at')->where('permission_granted', true)
            ->where('push_enabled', true)->where('marketing_enabled', true)->pluck('id');
    }

    private function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
