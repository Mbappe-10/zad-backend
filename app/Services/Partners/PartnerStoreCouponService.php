<?php

namespace App\Services\Partners;

use App\Models\AppProfile;
use App\Models\Category;
use App\Models\PartnerAccount;
use App\Models\PartnerCouponAudit;
use App\Models\PartnerStoreCoupon;
use App\Models\PartnerStoreCouponUsage;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\Notifications\TransactionalNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Coupons a partner creates for its own store.
 *
 * Nothing here trusts the partner's request for a status: every transition goes through one of the
 * methods below, and a coupon is usable only while `approved` and inside its dates. The discount comes
 * out of the partner's margin only: ZAD Sync's commission is priced before the discount and the
 * family's share never moves, so a coupon that could push the partner's margin below zero is refused
 * when it is created, when it is approved, and again on every cart.
 */
class PartnerStoreCouponService
{
    /** Changing any of these on an approved coupon sends it back to review before it works again. */
    public const MATERIAL = ['code', 'discount_type', 'discount_value', 'product_ids', 'category_ids',
        'min_order_halalas', 'starts_at', 'ends_at', 'max_uses', 'per_customer_limit'];

    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly TransactionalNotificationService $notifications,
    ) {}

    // ───────────────────────── terms and margins ─────────────────────────

    /** The partner's net margin on a product, in percent of its price (partner rate − ZAD Sync rate). */
    public function marginRate(PartnerAccount $partner, ?Product $product = null): ?float
    {
        $partnerRate = $partner->partner_commission_rate;
        $zadRate = $this->partners->zadCommissionRate($partner);
        if ($partnerRate === null || $zadRate === null) {
            return null;
        }

        return max(0.0, (float) $partnerRate - $zadRate);
    }

    /** @return array<string, mixed> validated, normalized terms */
    public function validateTerms(PartnerAccount $partner, Store $store, array $data, ?PartnerStoreCoupon $existing = null): array
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => [$message]]);
        $code = mb_strtoupper(trim((string) ($data['code'] ?? $existing?->code ?? '')));
        if (! preg_match('/^[A-Z0-9_-]{3,30}$/', $code)) {
            $fail('code', 'الكود من 3 إلى 30 حرفاً إنجليزياً أو رقماً.');
        }
        $clash = PartnerStoreCoupon::query()->where('store_id', $store->id)->where('code', $code)
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))->exists();
        if ($clash) {
            $fail('code', 'عندك كوبون بنفس الكود.');
        }
        $type = (string) ($data['discount_type'] ?? $existing?->discount_type ?? '');
        if (! in_array($type, ['percentage', 'fixed'], true)) {
            $fail('discount_type', 'نوع الخصم نسبة أو مبلغ.');
        }
        $value = round((float) ($data['discount_value'] ?? $existing?->discount_value ?? 0), 2);
        if ($value <= 0 || ($type === 'percentage' && $value > 100) || $value > 100000) {
            $fail('discount_value', 'قيمة الخصم غير صحيحة.');
        }
        $productIds = array_values(array_unique(array_map('intval', (array) ($data['product_ids'] ?? $existing?->product_ids ?? []))));
        if ($productIds !== [] && Product::query()->where('store_id', $store->id)->whereIn('id', $productIds)->count() !== count($productIds)) {
            $fail('product_ids', 'فيه منتجات مو من متجرك.');
        }
        $categoryIds = array_values(array_unique(array_map('intval', (array) ($data['category_ids'] ?? $existing?->category_ids ?? []))));
        if ($categoryIds !== [] && Category::query()->whereIn('id', $categoryIds)->count() !== count($categoryIds)) {
            $fail('category_ids', 'تصنيف غير موجود.');
        }
        $minOrder = (int) ($data['min_order_halalas'] ?? $existing?->min_order_halalas ?? 0);
        $starts = array_key_exists('starts_at', $data) ? ($data['starts_at'] ? \Carbon\Carbon::parse($data['starts_at']) : null) : $existing?->starts_at;
        $ends = array_key_exists('ends_at', $data) ? ($data['ends_at'] ? \Carbon\Carbon::parse($data['ends_at']) : null) : $existing?->ends_at;
        if ($starts && $ends && $ends->lte($starts)) {
            $fail('ends_at', 'تاريخ النهاية لازم يكون بعد البداية.');
        }
        $maxUses = array_key_exists('max_uses', $data) ? ($data['max_uses'] === null ? null : (int) $data['max_uses']) : $existing?->max_uses;
        $perCustomer = (int) ($data['per_customer_limit'] ?? $existing?->per_customer_limit ?? 1);

        // A partner may create coupons before it has families or a commission set: the cap is then
        // enforced on every cart, where the actual products and their families' terms are known.
        $margin = $this->marginRate($partner);
        if ($margin !== null && $type === 'percentage' && $value > $margin) {
            $fail('discount_value', 'الخصم أكبر من هامشك. أقصى خصم مسموح '.rtrim(rtrim(number_format($margin, 2), '0'), '.').'%.');
        }
        if ($margin !== null && $type === 'fixed') {
            $capOnMin = (int) floor($minOrder * $margin / 100);
            if ((int) round($value * 100) > $capOnMin) {
                $fail('discount_value', 'خصم بمبلغ ثابت يحتاج حد أدنى للطلب يغطيه من هامشك. ارفع الحد الأدنى أو قلل الخصم.');
            }
        }

        return [
            'code' => $code, 'name' => trim((string) ($data['name'] ?? $existing?->name ?? $code)),
            'discount_type' => $type, 'discount_value' => $value,
            'product_ids' => $productIds ?: null, 'category_ids' => $categoryIds ?: null,
            'min_order_halalas' => max(0, $minOrder), 'starts_at' => $starts, 'ends_at' => $ends,
            'max_uses' => $maxUses !== null ? max(1, $maxUses) : null, 'per_customer_limit' => max(1, $perCustomer),
        ];
    }

    private function snapshot(PartnerStoreCoupon $coupon): array
    {
        return collect($coupon->only(array_merge(self::MATERIAL, ['name', 'status', 'review_reason'])))
            ->map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v)->all();
    }

    private function materialChanged(PartnerStoreCoupon $coupon, array $terms): bool
    {
        foreach (self::MATERIAL as $field) {
            $old = $coupon->{$field};
            $new = $terms[$field] ?? null;
            $old = $old instanceof \DateTimeInterface ? $old->format(DATE_ATOM) : $old;
            $new = $new instanceof \DateTimeInterface ? $new->format(DATE_ATOM) : $new;
            if (is_numeric($old) && is_numeric($new) ? (float) $old !== (float) $new : $old != $new) {
                return true;
            }
        }

        return false;
    }

    /** True when the admin's version costs the partner more than what the partner asked for. */
    public function increasesBurden(PartnerStoreCoupon $coupon, array $terms): bool
    {
        if ($terms['discount_type'] !== $coupon->discount_type || (float) $terms['discount_value'] > (float) $coupon->discount_value) {
            return true;
        }
        if ($terms['min_order_halalas'] < $coupon->min_order_halalas) {
            return true;
        }
        $more = fn ($a, $b) => $a === null ? $b !== null : ($b !== null && $a > $b);
        if ($more($terms['max_uses'], $coupon->max_uses) || $terms['per_customer_limit'] > $coupon->per_customer_limit) {
            return true;
        }
        $widens = fn (?array $new, ?array $old) => ($old ?? []) !== [] && (($new ?? []) === [] || array_diff($new, $old) !== []);
        if ($widens($terms['product_ids'], $coupon->product_ids) || $widens($terms['category_ids'], $coupon->category_ids)) {
            return true;
        }
        $longer = ($coupon->ends_at && ($terms['ends_at'] === null || $terms['ends_at']->gt($coupon->ends_at)))
            || ($coupon->starts_at && ($terms['starts_at'] === null || $terms['starts_at']->lt($coupon->starts_at)));

        return $longer;
    }

    public function displayStatus(PartnerStoreCoupon $coupon): string
    {
        if ($coupon->status !== 'approved') {
            return $coupon->status;
        }
        if ($coupon->ends_at && $coupon->ends_at->isPast()) {
            return 'expired';
        }

        return $coupon->starts_at && $coupon->starts_at->isFuture() ? 'scheduled' : 'active';
    }

    // ───────────────────────── partner actions ─────────────────────────

    public function partnerCreate(PartnerAccount $partner, Store $store, User $actor, array $data, bool $submit, ?string $ip = null): PartnerStoreCoupon
    {
        $terms = $this->validateTerms($partner, $store, $data);

        return DB::transaction(function () use ($partner, $store, $actor, $terms, $submit, $ip): PartnerStoreCoupon {
            $coupon = PartnerStoreCoupon::query()->create($terms + [
                'partner_account_id' => $partner->id, 'store_id' => $store->id,
                'status' => $submit ? 'pending_review' : 'draft',
                'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]);
            $this->audit($coupon, $actor, 'partner', 'created', null, $this->snapshot($coupon), null, $ip);
            if ($submit) {
                $this->notifyAdmins('partner_store_coupon_submitted', $coupon);
            }

            return $coupon;
        });
    }

    public function partnerUpdate(PartnerStoreCoupon $coupon, User $actor, array $data, bool $submit, ?string $ip = null): PartnerStoreCoupon
    {
        abort_if(in_array($coupon->status, ['archived', 'pending_review', 'awaiting_partner_consent'], true), 409,
            'الكوبون تحت المراجعة أو مؤرشف، ما ينفع تعدله الحين.');
        $partner = $coupon->partner()->firstOrFail();
        $terms = $this->validateTerms($partner, $coupon->store()->firstOrFail(), $data, $coupon);

        return DB::transaction(function () use ($coupon, $actor, $terms, $submit, $ip): PartnerStoreCoupon {
            $coupon = PartnerStoreCoupon::query()->whereKey($coupon->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($coupon);
            $material = $this->materialChanged($coupon, $terms);
            $wasLive = in_array($coupon->status, ['approved', 'suspended'], true);
            $status = $coupon->status;
            if (($wasLive && $material) || ($submit && in_array($status, ['draft', 'rejected', 'changes_requested'], true))) {
                // The edited version never applies until ZAD Sync approves it again.
                $status = 'pending_review';
            }
            $coupon->update($terms + ['status' => $status, 'updated_by' => $actor->id,
                'review_reason' => $status === 'pending_review' ? null : $coupon->review_reason]);
            $this->audit($coupon, $actor, 'partner', $status === 'pending_review' && $wasLive ? 'edited_resubmitted' : 'edited',
                $before, $this->snapshot($coupon), null, $ip);
            if ($status === 'pending_review' && $before['status'] !== 'pending_review') {
                $this->notifyAdmins($wasLive ? 'partner_store_coupon_resubmitted' : 'partner_store_coupon_submitted', $coupon);
            }

            return $coupon->fresh();
        });
    }

    /** The partner can always stop its own coupon at once; starting it again goes through review. */
    public function partnerStop(PartnerStoreCoupon $coupon, User $actor, ?string $ip = null): PartnerStoreCoupon
    {
        abort_unless(in_array($coupon->status, ['approved', 'pending_review', 'draft'], true), 409, 'الكوبون موقوف أصلاً.');
        $before = $this->snapshot($coupon);
        $coupon->update(['status' => 'suspended', 'review_reason' => 'أوقفه الشريك', 'updated_by' => $actor->id]);
        $this->audit($coupon, $actor, 'partner', 'suspended', $before, $this->snapshot($coupon), 'أوقفه الشريك', $ip);

        return $coupon->fresh();
    }

    public function partnerResubmit(PartnerStoreCoupon $coupon, User $actor, ?string $ip = null): PartnerStoreCoupon
    {
        abort_unless(in_array($coupon->status, ['draft', 'rejected', 'changes_requested', 'suspended'], true), 409);
        abort_if($coupon->status === 'suspended' && $coupon->review_reason !== 'أوقفه الشريك', 403,
            'أوقفت إدارة زاد سينك هذا الكوبون. تواصل معها.');
        $terms = $this->validateTerms($coupon->partner()->firstOrFail(), $coupon->store()->firstOrFail(), [], $coupon);
        $before = $this->snapshot($coupon);
        $coupon->update($terms + ['status' => 'pending_review', 'review_reason' => null, 'updated_by' => $actor->id]);
        $this->audit($coupon, $actor, 'partner', 'submitted', $before, $this->snapshot($coupon), null, $ip);
        $this->notifyAdmins('partner_store_coupon_resubmitted', $coupon);

        return $coupon->fresh();
    }

    public function partnerConsent(PartnerStoreCoupon $coupon, User $actor, bool $accept, ?string $ip = null): PartnerStoreCoupon
    {
        abort_unless($coupon->status === 'awaiting_partner_consent' && $coupon->pending_admin_changes, 409);

        return DB::transaction(function () use ($coupon, $actor, $accept, $ip): PartnerStoreCoupon {
            $coupon = PartnerStoreCoupon::query()->whereKey($coupon->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($coupon);
            if ($accept) {
                $terms = $this->validateTerms($coupon->partner()->firstOrFail(), $coupon->store()->firstOrFail(),
                    $coupon->pending_admin_changes, $coupon);
                $coupon->update($terms + ['status' => 'approved', 'pending_admin_changes' => null, 'updated_by' => $actor->id]);
            } else {
                $coupon->update(['status' => 'changes_requested', 'pending_admin_changes' => null,
                    'review_reason' => 'رفض الشريك تعديل الإدارة', 'updated_by' => $actor->id]);
            }
            $this->audit($coupon, $actor, 'partner', $accept ? 'consented' : 'consent_declined', $before, $this->snapshot($coupon), null, $ip);

            return $coupon->fresh();
        });
    }

    // ───────────────────────── admin actions ─────────────────────────

    public function adminApprove(PartnerStoreCoupon $coupon, User $admin, ?array $changes = null, ?string $reason = null, ?string $ip = null): PartnerStoreCoupon
    {
        abort_unless(in_array($coupon->status, ['pending_review', 'changes_requested', 'rejected'], true), 409, 'الكوبون مو بانتظار المراجعة.');

        return DB::transaction(function () use ($coupon, $admin, $changes, $reason, $ip): PartnerStoreCoupon {
            $coupon = PartnerStoreCoupon::query()->whereKey($coupon->id)->lockForUpdate()->firstOrFail();
            $partner = $coupon->partner()->firstOrFail();
            $store = $coupon->store()->firstOrFail();
            $before = $this->snapshot($coupon);
            $terms = $this->validateTerms($partner, $store, $changes ?? [], $coupon);
            if ($changes && $this->materialChanged($coupon, $terms) && $this->increasesBurden($coupon, $terms)) {
                $coupon->update(['status' => 'awaiting_partner_consent', 'pending_admin_changes' => $this->serializable($terms),
                    'review_reason' => $reason, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
                $this->audit($coupon, $admin, 'admin', 'edited_awaiting_consent', $before, $this->snapshot($coupon) + ['proposed' => $this->serializable($terms)], $reason, $ip);
                $this->notifyPartner('partner_store_coupon_consent', $coupon);

                return $coupon->fresh();
            }
            $edited = $changes && $this->materialChanged($coupon, $terms);
            $coupon->update($terms + ['status' => 'approved', 'review_reason' => $reason, 'pending_admin_changes' => null,
                'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
            $this->audit($coupon, $admin, 'admin', $edited ? 'edited_approved' : 'approved', $before, $this->snapshot($coupon), $reason, $ip);
            $this->notifyPartner($edited ? 'partner_store_coupon_edited' : 'partner_store_coupon_approved', $coupon);

            return $coupon->fresh();
        });
    }

    /** Admin edit without approving (e.g. while suspended). Same consent rule as approval. */
    public function adminEdit(PartnerStoreCoupon $coupon, User $admin, array $changes, ?string $reason, ?string $ip = null): PartnerStoreCoupon
    {
        abort_if($coupon->status === 'archived', 409);

        return DB::transaction(function () use ($coupon, $admin, $changes, $reason, $ip): PartnerStoreCoupon {
            $coupon = PartnerStoreCoupon::query()->whereKey($coupon->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($coupon);
            $terms = $this->validateTerms($coupon->partner()->firstOrFail(), $coupon->store()->firstOrFail(), $changes, $coupon);
            if ($this->increasesBurden($coupon, $terms)) {
                $coupon->update(['status' => 'awaiting_partner_consent', 'pending_admin_changes' => $this->serializable($terms),
                    'review_reason' => $reason, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
                $this->audit($coupon, $admin, 'admin', 'edited_awaiting_consent', $before, $this->snapshot($coupon) + ['proposed' => $this->serializable($terms)], $reason, $ip);
                $this->notifyPartner('partner_store_coupon_consent', $coupon);
            } else {
                $coupon->update($terms + ['review_reason' => $reason, 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
                $this->audit($coupon, $admin, 'admin', 'edited', $before, $this->snapshot($coupon), $reason, $ip);
                $this->notifyPartner('partner_store_coupon_edited', $coupon);
            }

            return $coupon->fresh();
        });
    }

    public function adminDecide(PartnerStoreCoupon $coupon, User $admin, string $action, ?string $reason, ?string $ip = null): PartnerStoreCoupon
    {
        $rules = [
            'reject' => [['pending_review', 'changes_requested'], 'rejected', 'partner_store_coupon_rejected', true],
            'request_changes' => [['pending_review'], 'changes_requested', 'partner_store_coupon_changes_requested', true],
            'suspend' => [['approved', 'pending_review', 'awaiting_partner_consent'], 'suspended', 'partner_store_coupon_suspended', true],
            'reactivate' => [['suspended'], 'approved', 'partner_store_coupon_reactivated', false],
            'archive' => [['draft', 'rejected', 'changes_requested', 'suspended', 'approved', 'pending_review', 'awaiting_partner_consent'], 'archived', null, false],
        ];
        abort_unless(isset($rules[$action]), 422);
        [$from, $to, $template, $needsReason] = $rules[$action];
        abort_unless(in_array($coupon->status, $from, true), 409, 'الإجراء غير متاح لحالة الكوبون الحالية.');
        if ($needsReason && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => ['اكتب السبب، يطلع للشريك.']]);
        }
        if ($action === 'reactivate') {
            // Re-checks dates and margin before it can work again.
            $this->validateTerms($coupon->partner()->firstOrFail(), $coupon->store()->firstOrFail(), [], $coupon);
            abort_if($coupon->ends_at && $coupon->ends_at->isPast(), 409, 'انتهت صلاحية الكوبون.');
        }
        $before = $this->snapshot($coupon);
        $coupon->update(['status' => $to, 'review_reason' => $reason, 'reviewed_by' => $admin->id, 'reviewed_at' => now(),
            'pending_admin_changes' => $action === 'archive' ? null : $coupon->pending_admin_changes]);
        $this->audit($coupon, $admin, 'admin', $action, $before, $this->snapshot($coupon), $reason, $ip);
        if ($template) {
            $this->notifyPartner($template, $coupon);
        }

        return $coupon->fresh();
    }

    // ───────────────────────── carts ─────────────────────────

    /**
     * Prices a cart of ONE partner store with a store coupon. Every amount is computed here.
     *
     * @param  array<int, array{product_id:int, quantity:int}>  $items
     * @return array{coupon: PartnerStoreCoupon, subtotal_halalas:int, eligible_halalas:int, discount_halalas:int,
     *               total_halalas:int, zad_commission_halalas:int, family_due_halalas:int, partner_net_halalas:int}
     */
    public function quoteCart(Store $store, string $code, array $items, string $customerKey, bool $lock = false): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['coupon' => [$m]]);
        $partner = PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->first();
        $query = PartnerStoreCoupon::query()->where('store_id', $store->id)->where('code', mb_strtoupper(trim($code)));
        $coupon = $lock ? $query->lockForUpdate()->first() : $query->first();
        if (! $partner || ! $coupon || $coupon->partner_account_id !== $partner->id) {
            $fail('كود الخصم غير صحيح.');
        }
        if ($coupon->status !== 'approved') {
            $fail('كود الخصم غير متاح.');
        }
        if ($coupon->starts_at && $coupon->starts_at->isFuture()) {
            $fail('كود الخصم لم يبدأ بعد.');
        }
        if ($coupon->ends_at && $coupon->ends_at->isPast()) {
            $fail('انتهت صلاحية كود الخصم.');
        }
        $used = PartnerStoreCouponUsage::query()->where('coupon_id', $coupon->id)->whereIn('status', ['reserved', 'redeemed']);
        if ($coupon->max_uses !== null && (clone $used)->count() >= $coupon->max_uses) {
            $fail('انتهى عدد مرات استخدام كود الخصم.');
        }
        if ((clone $used)->where('customer_key', $customerKey)->count() >= $coupon->per_customer_limit) {
            $fail('سبق لك استخدام كود الخصم هذا.');
        }

        $products = Product::query()->where('store_id', $store->id)
            ->whereIn('id', array_map(fn ($i) => (int) $i['product_id'], $items))->get()->keyBy('id');
        $subtotal = 0;
        $eligible = 0;
        $cap = 0;
        foreach ($items as $item) {
            $product = $products->get((int) $item['product_id']);
            $qty = (int) $item['quantity'];
            abort_unless($product && $qty >= 1 && $qty <= 1000, 422, 'منتج غير صالح في السلة.');
            $line = (int) round((float) $product->price * 100) * $qty;
            $subtotal += $line;
            $inScope = ($coupon->product_ids === null || in_array($product->id, $coupon->product_ids, true))
                && ($coupon->category_ids === null || in_array((int) $product->category_id, $coupon->category_ids, true));
            if ($inScope) {
                $eligible += $line;
                $cap += (int) floor($line * (float) $this->marginRate($partner, $product) / 100);
            }
        }
        if ($subtotal < $coupon->min_order_halalas) {
            $fail('الطلب أقل من الحد الأدنى للكوبون.');
        }
        if ($eligible === 0) {
            $fail('الكوبون لا يشمل منتجات سلتك.');
        }
        $discount = $coupon->discount_type === 'percentage'
            ? (int) floor($eligible * (float) $coupon->discount_value / 100)
            : (int) round((float) $coupon->discount_value * 100);
        // Never more than the partner's own margin on the covered items.
        $discount = min($discount, $cap, $eligible);
        if ($discount <= 0) {
            // Also the case while the partner's commission on these families is not set yet.
            $fail('الكوبون غير متاح على هذه السلة حالياً.');
        }
        $zadRate = (float) $this->partners->zadCommissionRate($partner);
        $partnerRate = (float) $partner->partner_commission_rate;
        $zad = (int) round($subtotal * $zadRate / 100);
        $familyDue = $subtotal - (int) round($subtotal * $partnerRate / 100);

        return [
            'coupon' => $coupon, 'subtotal_halalas' => $subtotal, 'eligible_halalas' => $eligible,
            'discount_halalas' => $discount, 'total_halalas' => $subtotal - $discount,
            'zad_commission_halalas' => $zad, 'family_due_halalas' => $familyDue,
            'partner_net_halalas' => $subtotal - $discount - $familyDue - $zad,
        ];
    }

    /**
     * Holds one use for an order while it is paid. Idempotent per order: calling it again for the
     * same order returns the same hold. The coupon row is locked so parallel carts cannot oversell.
     */
    public function reserve(Store $store, string $code, array $items, string $customerKey, string $orderRef): PartnerStoreCouponUsage
    {
        return DB::transaction(function () use ($store, $code, $items, $customerKey, $orderRef): PartnerStoreCouponUsage {
            $existingCoupon = PartnerStoreCoupon::query()->where('store_id', $store->id)->where('code', mb_strtoupper(trim($code)))->first();
            $existing = $existingCoupon ? PartnerStoreCouponUsage::query()->where('coupon_id', $existingCoupon->id)
                ->where('order_ref', $orderRef)->first() : null;
            if ($existing && $existing->status !== 'released') {
                return $existing;
            }
            $quote = $this->quoteCart($store, $code, $items, $customerKey, true);
            if ($existing) {
                $existing->update(['status' => 'reserved', 'subtotal_halalas' => $quote['subtotal_halalas'], 'discount_halalas' => $quote['discount_halalas']]);

                return $existing->fresh();
            }

            return PartnerStoreCouponUsage::query()->create([
                'coupon_id' => $quote['coupon']->id, 'order_ref' => $orderRef, 'customer_key' => $customerKey,
                'subtotal_halalas' => $quote['subtotal_halalas'], 'discount_halalas' => $quote['discount_halalas'],
                'status' => 'reserved',
            ]);
        }, 3);
    }

    /** Payment confirmed. A repeated confirmation finds it redeemed and changes nothing. */
    public function redeem(PartnerStoreCouponUsage $usage): void
    {
        DB::transaction(function () use ($usage): void {
            $locked = PartnerStoreCouponUsage::query()->whereKey($usage->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'reserved') {
                return;
            }
            $locked->update(['status' => 'redeemed']);
            PartnerStoreCoupon::query()->whereKey($locked->coupon_id)->increment('used_count');
            PartnerStoreCoupon::query()->whereKey($locked->coupon_id)->increment('sales_total_halalas', $locked->subtotal_halalas - $locked->discount_halalas);
            PartnerStoreCoupon::query()->whereKey($locked->coupon_id)->increment('discount_total_halalas', $locked->discount_halalas);
        }, 3);
    }

    /**
     * Failed payment: the held use goes back. Cancelled or fully refunded order after payment: the use
     * goes back too and the totals are reduced, so the customer may use the coupon again.
     */
    public function release(PartnerStoreCouponUsage $usage): void
    {
        DB::transaction(function () use ($usage): void {
            $locked = PartnerStoreCouponUsage::query()->whereKey($usage->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'released') {
                return;
            }
            if ($locked->status === 'redeemed') {
                $coupon = PartnerStoreCoupon::query()->whereKey($locked->coupon_id)->lockForUpdate()->firstOrFail();
                $coupon->update([
                    'used_count' => max(0, $coupon->used_count - 1),
                    'sales_total_halalas' => max(0, $coupon->sales_total_halalas - ($locked->subtotal_halalas - $locked->discount_halalas)),
                    'discount_total_halalas' => max(0, $coupon->discount_total_halalas - $locked->discount_halalas),
                ]);
            }
            $locked->update(['status' => 'released']);
        }, 3);
    }

    // ───────────────────────── expiry notices ─────────────────────────

    /** Run by the scheduler: one «قرب ينتهي» and one «انتهى» notice per coupon. */
    public function notifyExpiry(): int
    {
        $sent = 0;
        PartnerStoreCoupon::query()->where('status', 'approved')->whereNotNull('ends_at')
            ->where('ends_at', '<=', now()->addHours(48))->orderBy('id')->chunkById(100, function ($coupons) use (&$sent): void {
                foreach ($coupons as $coupon) {
                    $expired = $coupon->ends_at->isPast();
                    $key = $expired ? 'partner_store_coupon_expired' : 'partner_store_coupon_expiring';
                    if ($this->notifyPartner($key, $coupon, $expired ? 'expired' : 'expiring')) {
                        $sent++;
                    }
                }
            });

        return $sent;
    }

    // ───────────────────────── audit and notices ─────────────────────────

    public function audit(PartnerStoreCoupon $coupon, ?User $actor, string $role, string $action, ?array $before, ?array $after, ?string $reason, ?string $ip): void
    {
        PartnerCouponAudit::query()->create([
            'coupon_type' => 'store', 'coupon_id' => $coupon->id, 'partner_account_id' => $coupon->partner_account_id,
            'actor_id' => $actor?->id, 'actor_role' => $role, 'action' => $action,
            'before' => $before, 'after' => $after, 'reason' => $reason, 'ip_address' => $ip,
        ]);
    }

    private function serializable(array $terms): array
    {
        return collect($terms)->map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v)->all();
    }

    private function notifyPartner(string $template, PartnerStoreCoupon $coupon, ?string $suffix = null): bool
    {
        $familyId = PartnerAccount::query()->whereKey($coupon->partner_account_id)->value('productive_family_id');
        $userIds = AppProfile::query()->where('productive_family_id', $familyId)->pluck('user_id');
        $sent = false;
        foreach ($userIds as $userId) {
            $sent = $this->send($template, (int) $userId, $coupon, $suffix) || $sent;
        }

        return $sent;
    }

    private function notifyAdmins(string $template, PartnerStoreCoupon $coupon): void
    {
        foreach (User::query()->where('is_platform_owner', true)->pluck('id') as $userId) {
            $this->send($template, (int) $userId, $coupon, (string) $coupon->updated_at?->timestamp);
        }
    }

    private function send(string $template, int $userId, PartnerStoreCoupon $coupon, ?string $suffix): bool
    {
        try {
            // The idempotency key makes a repeated call (e.g. the hourly expiry run) a no-op.
            $this->notifications->persistTemplate($template, $userId, null,
                'partner-store-coupon:'.$coupon->id.':'.$template.':'.($suffix ?? (string) $coupon->reviewed_at?->timestamp),
                'ar', ['partner_store_coupon_id' => $coupon->id, 'code' => $coupon->code]);

            return true;
        } catch (\Throwable $e) {
            // A missing template must never block a coupon decision; the audit row is the record.
            Log::warning('partner coupon notice failed', ['template' => $template, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
