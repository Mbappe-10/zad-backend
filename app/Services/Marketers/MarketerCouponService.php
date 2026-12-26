<?php

namespace App\Services\Marketers;

use App\Models\AppProfile;
use App\Models\MarketMessageSetting;
use App\Models\Marketer;
use App\Models\MarketerOrder;
use App\Models\MarketerSetting;
use App\Models\Order;
use App\Models\PartnerAccount;
use App\Models\PlatformRecord;
use App\Models\SponsoredCreatorCoupon;
use App\Services\OrderSettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** A marketer's one coupon: its name, its place among ZAD Sync's coupons, and what it may do on an order. */
class MarketerCouponService
{
    public function __construct(private readonly OrderSettlementService $settlements) {}

    /** Why this name cannot be used, or null when it is free. */
    public function problem(string $code, ?int $exceptMarketer = null): ?string
    {
        $code = $this->clean($code);
        if (! preg_match('/^[A-Z0-9]{4,12}$/', $code)) {
            return 'من 4 إلى 12، حروف إنجليزي وأرقام بس.';
        }
        if (preg_match('/ZAD|SYNC|^OFFER/', $code)) {
            return 'اسم زاد محجوز للمنصة. اختر اسم يخصك.';
        }
        if (SponsoredCreatorCoupon::query()->where('code_hash', hash('sha256', $code))->exists()) {
            return 'هذا الكوبون موجود، اختر غيره.';
        }
        $key = $this->key($code);
        foreach ($this->taken($exceptMarketer) as $other) {
            $otherKey = $this->key($other);
            if ($otherKey === $key) {
                return 'هذا الكوبون موجود، اختر غيره.';
            }
            if (strlen($otherKey) <= 40 && levenshtein($otherKey, $key) < 2) {
                return 'فيه كوبون يشبهه كثير، والعميل بيتلخبط. غيّره شوي.';
            }
        }

        return null;
    }

    /** @return list<string> up to three free names close to what was typed */
    public function suggestions(string $code): array
    {
        $base = substr(preg_replace('/[^A-Z]|ZAD|SYNC/', '', $this->clean($code)) ?? '', 0, 7);
        $base = strlen($base) >= 2 ? $base : 'MYFOOD';
        $free = [];
        foreach ([$base.'MK', $base.now()->format('y'), $base.'EAT', 'TRY'.$base, $base.'YUM', $base.random_int(100, 999)] as $name) {
            if (count($free) < 3 && $this->problem($name) === null) {
                $free[] = $name;
            }
        }

        return $free;
    }

    public function create(Marketer $marketer, string $code): Marketer
    {
        $code = $this->clean($code);

        return DB::transaction(function () use ($marketer, $code): Marketer {
            // One name at a time: two people asking for look-alike names cannot both pass the check.
            MarketerSetting::query()->orderBy('id')->lockForUpdate()->first();
            $locked = Marketer::query()->lockForUpdate()->findOrFail($marketer->id);
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['code' => ['وقّع العقد أول، وبعدها أنشئ كوبونك.']]);
            }
            if ($locked->coupon_code !== null) {
                throw ValidationException::withMessages(['code' => ['عندك كوبون. لو تبغى ثاني، كلم الدعم.']]);
            }
            if ($why = $this->problem($code)) {
                throw ValidationException::withMessages(['code' => [$why]]);
            }
            $record = PlatformRecord::query()->create(['resource' => 'coupons-offers', 'external_key' => $code, 'status' => 'active',
                'payload' => $this->payload($locked, $code), 'created_by' => $locked->user_id, 'updated_by' => $locked->user_id]);
            $locked->update(['coupon_code' => $code, 'coupon_record_id' => $record->id, 'coupon_on' => true]);

            return $locked;
        });
    }

    /** Writes the marketer's state and numbers onto the coupon the checkout reads. */
    public function sync(Marketer $marketer): void
    {
        $record = $marketer->coupon_record_id ? PlatformRecord::query()->find($marketer->coupon_record_id) : null;
        if ($record === null || $marketer->coupon_code === null) {
            return;
        }
        $state = $marketer->status === 'active' ? ($marketer->coupon_on ? 'active' : 'paused') : ($marketer->status === 'cancelled' ? 'cancelled' : 'paused');
        $record->update(['status' => $state,
            'payload' => [...(array) $record->payload, ...$this->payload($marketer, $marketer->coupon_code), 'status' => $state]]);
    }

    /** Stops the coupon for good so the marketer can make another one. Its orders and commission stay. */
    public function release(Marketer $marketer): void
    {
        $record = $marketer->coupon_record_id ? PlatformRecord::query()->find($marketer->coupon_record_id) : null;
        $record?->update(['status' => 'cancelled', 'payload' => [...(array) $record->payload, 'status' => 'cancelled']]);
        $marketer->update(['coupon_code' => null, 'coupon_record_id' => null, 'coupon_on' => true]);
    }

    /**
     * Called by the checkout for a marketer's coupon. Refuses with the reason, or returns the most the
     * discount may be so ZAD Sync never pays from its own pocket.
     */
    public function roomOn(int $marketerId, ?int $orderId, ?int $customerId): float
    {
        $marketer = Marketer::query()->find($marketerId);
        if ($marketer === null || $marketer->status !== 'active' || ! $marketer->coupon_on || ! MarketerSetting::current()->enabled) {
            $this->refuse('هذا الكوبون غير نشط حالياً.');
        }
        $order = $orderId ? Order::query()->with('store')->find($orderId) : null;
        if ($order === null) {
            $this->refuse('طبّق الكوبون من صفحة الدفع.');
        }
        $own = $this->phone($order->contact_phone) !== '' && $this->phone($order->contact_phone) === $this->phone($marketer->phone);
        if (! $own && $customerId !== null) {
            $own = AppProfile::query()->where('user_id', $marketer->user_id)->where('customer_id', $customerId)->exists();
        }
        if ($own) {
            $this->refuse('ما تقدر تستخدم كوبونك لنفسك.');
        }
        $familyId = $order->store?->productive_family_id;
        if ($familyId === null || PartnerAccount::query()->where('productive_family_id', $familyId)->exists()) {
            $this->refuse('هذا الكوبون ما يشمل هذا المتجر.');
        }
        $room = round($this->settlements->expectedFamilyCommission($order) - MarketMessageSetting::current()->gateway_fee, 2);
        if ($room <= 0) {
            $this->refuse('هذا الكوبون ما يشمل هذا الطلب.');
        }

        return $room;
    }

    /** The order belongs to this marketer; a different code later replaces it. */
    public function credit(Order $order, int $marketerId, string $code, string $by): void
    {
        $marketer = Marketer::query()->findOrFail($marketerId);
        MarketerOrder::query()->updateOrCreate(['order_id' => $order->id], ['marketer_id' => $marketer->id, 'coupon_code' => $code,
            'discount_by' => $by, 'share_percent' => $marketer->agreed()['share_percent'], 'gateway_fee' => MarketMessageSetting::current()->gateway_fee]);
    }

    /** Only while unpaid: nothing has been earned yet. */
    public function uncredit(Order $order): void
    {
        MarketerOrder::query()->where('order_id', $order->id)->whereNull('fixed_at')->delete();
    }

    private function payload(Marketer $m, string $code): array
    {
        $t = $m->agreed();
        $today = now('Asia/Riyadh')->toDateString();

        return ['code' => $code, 'kind' => 'coupon', 'status' => 'active', 'marketerId' => $m->id,
            'nameAr' => Str::limit('مسوّق بالعمولة: '.$m->name, 110, ''), 'nameEn' => 'Marketer '.$code,
            'descriptionAr' => 'أنشأه المسوّق بنفسه. التعديل والإيقاف من «الشركاء التسويقيين».', 'descriptionEn' => '',
            'discountType' => 'percentage', 'value' => $t['discount_percent'], 'maxDiscount' => $t['discount_cap'], 'discountScope' => 'subtotal',
            'zadSharePercent' => 100, 'familySharePercent' => 0, 'driverSharePercent' => 0, 'minimumOrder' => $t['min_subtotal'],
            'usageLimit' => 0, 'perCustomerLimit' => 0, 'priority' => 'normal', 'startDate' => $today, 'endDate' => '',
            'audience' => 'customers', 'city' => 'all', 'autoApply' => false, 'stackable' => false, 'firstOrderOnly' => false];
    }

    /** Every code a customer could type anywhere in ZAD Sync. */
    private function taken(?int $exceptMarketer): array
    {
        $except = $exceptMarketer ? Marketer::query()->find($exceptMarketer)?->coupon_code : null;
        $codes = PlatformRecord::withTrashed()->where('resource', 'coupons-offers')->get(['external_key', 'payload'])
            ->flatMap(fn (PlatformRecord $r): array => [$r->external_key, ((array) $r->payload)['code'] ?? null]);
        foreach (['marketers' => 'coupon_code', 'marketer_orders' => 'coupon_code', 'launch_campaign_creators' => 'coupon_code', 'partner_store_coupons' => 'code',
            'partner_subscription_coupons' => 'code', 'family_subscription_coupons' => 'code', 'sponsored_creator_coupons' => 'code_label'] as $table => $column) {
            $codes = $codes->merge(DB::table($table)->whereNotNull($column)->distinct()->pluck($column));
        }

        return $codes->filter(fn ($c): bool => is_string($c) && trim($c) !== '')->map(fn (string $c): string => $this->clean($c))
            ->unique()->reject(fn (string $c): bool => $c === '' || $c === $except)->values()->all();
    }

    public function clean(string $code): string
    {
        return strtoupper(preg_replace('/[\s_\-]+/', '', $code) ?? '');
    }

    /** NOORA, N00RA and NOORÁ-like tricks read the same to a customer. */
    private function key(string $code): string
    {
        return strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    private function phone(?string $phone): string
    {
        return substr(preg_replace('/\D/', '', (string) $phone) ?? '', -9);
    }

    private function refuse(string $why): never
    {
        throw ValidationException::withMessages(['coupon_code' => [$why]]);
    }
}
