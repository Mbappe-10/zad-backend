<?php

namespace App\Services\App;

use App\Models\PlatformControl;
use App\Models\Store;

/**
 * New features start closed. The owner opens each one from the dashboard: first for the stores he
 * tries it with, then for everyone. A partner's store and cashier never get them.
 */
class FeatureRollout
{
    public const SECTION = 'feature_rollout';

    public const MODES = ['off', 'pilot', 'all'];

    public const FEATURES = [
        'cashier_courier' => ['name' => 'مندوب زاد سينك من الكاشير', 'hint' => 'المحل يشحن محفظته ويطلب مندوب من شاشة البيع، بنفس سعر الكيلو. اكتب حساب التحويل في صفحة المحافظ أول'],
        'founder_page' => ['name' => 'صفحة المؤسس', 'hint' => 'للباقة الذهبية أو بمنحة منك'],
        'credit_book' => ['name' => 'دفتر الآجل', 'hint' => 'كاشير برو: بيع آجل وسداد وكشف حساب. الدين بين المحل وعميله'],
        'bazaar_mode' => ['name' => 'وضع المعارض', 'hint' => 'كاشير برو: مبيعات المعرض وتكاليفه لحالها، وكم صافي ربحه'],
        'daily_stock' => ['name' => 'طبخة اليوم', 'hint' => 'كاشير برو: تكتب كم جهّزت، والبيع يوقف لما تخلص الكمية في الكاشير والمتجر'],
        'bulk_orders' => ['name' => 'طلبات الكميات (الجملة)', 'hint' => 'كاشير برو: طلب بعربون وموعد، وزر «اطلب بالجملة» في المتجر وصفحة المؤسس'],
    ];

    /** @return array{mode: string, stores: list<int>} */
    public function setting(string $feature): array
    {
        $row = PlatformControl::cachedValues()[self::SECTION][$feature] ?? [];

        return [
            'mode' => in_array($row['mode'] ?? null, self::MODES, true) ? $row['mode'] : 'off',
            'stores' => array_values(array_map('intval', (array) ($row['stores'] ?? []))),
        ];
    }

    public function on(string $feature, ?Store $store): bool
    {
        if ($store === null || ! array_key_exists($feature, self::FEATURES)) {
            return false;
        }
        $setting = $this->setting($feature);
        $open = $setting['mode'] === 'all' || ($setting['mode'] === 'pilot' && in_array($store->id, $setting['stores'], true));

        return $open && ! CashierReviewService::partnerShop($store);
    }

    /** @return list<string> the new features open for this store now */
    public function openFor(?Store $store): array
    {
        return array_values(array_filter(array_keys(self::FEATURES), fn (string $f): bool => $this->on($f, $store)));
    }

    /** @param list<int> $stores */
    public function save(string $feature, string $mode, array $stores, ?int $by): void
    {
        $control = PlatformControl::query()->firstOrNew(['section' => self::SECTION]);
        $value = is_array($control->value) ? $control->value : [];
        $value[$feature] = ['mode' => $mode, 'stores' => array_values(array_unique(array_map('intval', $stores)))];
        $control->value = $value;
        $control->updated_by = $by;
        $control->save();
    }
}
