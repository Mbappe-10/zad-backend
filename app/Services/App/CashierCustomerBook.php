<?php

namespace App\Services\App;

use App\Models\CashierCreditCustomer;
use App\Models\CashierCustomer;
use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Facades\Schema;

/**
 * «بحث العميل»: the names a shop already wrote, from its saved customers, its credit book and its older
 * receipts. A shop sees only its own customers, and a partner's cashier is left as it is.
 */
class CashierCustomerBook
{
    private const LIMIT = 8;

    private const ADDRESS = ['street', 'building', 'district', 'city', 'postal'];

    private static ?bool $ready = null;

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_customers');
    }

    public function open(Store $store): bool
    {
        return $this->ready() && ! CashierReviewService::partnerShop($store);
    }

    /** @return list<array<string, mixed>> */
    public function search(Store $store, string $q): array
    {
        $q = self::clean($q);
        if ($q === '' || ! $this->open($store)) {
            return [];
        }
        $name = '%'.addcslashes($q, '%_\\').'%';
        $digits = ltrim((string) preg_replace('/\D+/', '', self::western($q)), '0');
        $digits = str_starts_with($digits, '966') ? substr($digits, 3) : $digits;
        // Two or more digits search the phone; the name always counts («محل 7»).
        $match = fn (string $nameColumn, string $phoneColumn) => function ($w) use ($name, $digits, $nameColumn, $phoneColumn): void {
            $w->whereRaw($nameColumn." LIKE ? ESCAPE '\\'", [$name]);
            strlen($digits) >= 2 && $w->orWhere($phoneColumn, 'like', '%'.$digits.'%');
        };

        $rows = [];
        $add = function (array $row) use (&$rows): void {
            $key = self::key($row['name'], $row['phone']);
            // The first one wins; a later one only fills what is missing.
            $rows[$key] = array_filter($rows[$key] ?? [], fn ($v) => $v !== null) + $row;
        };
        foreach (CashierCustomer::query()->where('store_id', $store->id)->where($match('name', 'phone'))
            ->orderByDesc('last_sale_at')->limit(self::LIMIT * 2)->get() as $c) {
            $add($this->row($c));
        }
        if (app(CashierCreditService::class)->ready()) {
            foreach (CashierCreditCustomer::query()->where('store_id', $store->id)->where($match('name', 'phone'))
                ->orderByDesc('updated_at')->limit(self::LIMIT)->get() as $c) {
                $add(self::blank($c->name, $c->phone, ['credit_customer_id' => $c->id]));
            }
        }
        $seen = SaleReceipt::query()->where('store_id', $store->id)->whereNotNull('customer_name')->where($match('customer_name', 'customer_phone'))
            ->latest('id')->limit(120)->get();
        foreach ($seen as $r) {
            $add(self::blank((string) $r->customer_name, $r->customer_phone, ['vat_number' => $r->customer_vat_number]
                + array_combine(self::ADDRESS, array_map(fn ($k) => $r->{'customer_'.$k} ?? null, self::ADDRESS))));
        }

        return array_slice(array_values($rows), 0, self::LIMIT);
    }

    /** Kept with the sale. A customer without a name is not kept. */
    public function remember(Store $store, array $data): ?CashierCustomer
    {
        $name = self::clean((string) ($data['name'] ?? ''));
        if ($name === '' || ! $this->open($store)) {
            return null;
        }
        $phone = CashierGrowthService::normalizePhone($data['phone'] ?? null);
        $keep = array_filter(array_intersect_key($data, array_flip(['vat_number', 'latitude', 'longitude', 'place_note', ...self::ADDRESS])), fn ($v) => filled($v));

        return CashierCustomer::query()->updateOrCreate(
            ['store_id' => $store->id, 'match_key' => self::key($name, $phone)],
            ['name' => mb_substr($name, 0, 120), 'phone' => $phone, 'last_sale_at' => now()] + $keep,
        );
    }

    private function row(CashierCustomer $c): array
    {
        return self::blank($c->name, $c->phone, ['id' => $c->id, 'vat_number' => $c->vat_number, 'latitude' => $c->latitude,
            'longitude' => $c->longitude, 'place_note' => $c->place_note] + $c->only(self::ADDRESS));
    }

    private static function blank(string $name, ?string $phone, array $extra): array
    {
        $phone = CashierGrowthService::normalizePhone($phone);

        return $extra + ['id' => null, 'name' => self::clean($name), 'phone' => $phone !== null && str_starts_with($phone, '966') ? '0'.substr($phone, 3) : $phone,
            'vat_number' => null, 'credit_customer_id' => null, 'latitude' => null, 'longitude' => null, 'place_note' => null] + array_fill_keys(self::ADDRESS, null);
    }

    private static function key(string $name, ?string $phone): string
    {
        return hash('sha256', mb_strtolower(self::clean($name)).'|'.CashierGrowthService::normalizePhone($phone));
    }

    private static function clean(string $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    public static function western(string $v): string
    {
        return strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']);
    }
}
