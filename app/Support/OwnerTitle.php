<?php

namespace App\Support;

use App\Models\Store;

/**
 * How a shop's owner is called, chosen in the store's settings. Everything else the app says is worded for
 * everyone, so only this word changes.
 */
final class OwnerTitle
{
    public const LABELS = ['male' => 'المالك', 'female' => 'المالكة'];

    public static function key(Store|int|null $store): string
    {
        $store = is_int($store) ? Store::query()->find($store) : $store;

        return isset(self::LABELS[$store?->owner_title]) ? $store->owner_title : 'male';
    }

    public static function of(Store|int|null $store): string
    {
        return self::LABELS[self::key($store)];
    }

    /** The owner's name on the lock screen; one who never wrote a name is called by the title. */
    public static function name(?string $name, Store|int|null $store): string
    {
        return blank($name) || in_array($name, self::LABELS, true) ? self::of($store) : $name;
    }

    /** @return array{value: string, options: list<array{key: string, label: string}>} */
    public static function payload(Store $store): array
    {
        return ['value' => self::key($store),
            'options' => array_map(fn ($k, $l) => ['key' => $k, 'label' => $l], array_keys(self::LABELS), self::LABELS)];
    }
}
