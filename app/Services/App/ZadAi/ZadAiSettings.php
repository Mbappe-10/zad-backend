<?php

namespace App\Services\App\ZadAi;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** The owner's «زاد AI» settings for ONE store. */
final class ZadAiSettings
{
    public const DEFAULTS = [
        'fixed_costs' => ['rent' => 0, 'salaries' => 0, 'utilities' => 0, 'other' => 0],
        'goal_monthly' => 0,
        'morning_enabled' => true,
        'weekly_enabled' => true,
        'alerts_enabled' => true,
        'lock_pin_hash' => null,
    ];

    public static function get(int $storeId): array
    {
        $raw = DB::table('zad_ai_settings')->where('store_id', $storeId)->value('settings');
        $s = array_replace_recursive(self::DEFAULTS, $raw ? (json_decode($raw, true) ?: []) : []);
        $s['fixed_costs'] = array_map(fn ($v) => max(0, (float) $v), array_intersect_key($s['fixed_costs'], self::DEFAULTS['fixed_costs']) + self::DEFAULTS['fixed_costs']);

        return $s;
    }

    public static function fixedTotal(array $s): float
    {
        return round(array_sum($s['fixed_costs']), 2);
    }

    public static function save(int $storeId, array $s): array
    {
        $now = now();
        DB::table('zad_ai_settings')->updateOrInsert(['store_id' => $storeId], ['settings' => json_encode($s, JSON_UNESCAPED_UNICODE), 'updated_at' => $now, 'created_at' => $now]);

        return self::get($storeId);
    }

    public static function pinOk(array $s, ?string $pin): bool
    {
        return empty($s['lock_pin_hash']) || ($pin !== null && $pin !== '' && Hash::check($pin, (string) $s['lock_pin_hash']));
    }

    /** What the app may see (never the PIN hash). */
    public static function public(array $s): array
    {
        $out = $s;
        unset($out['lock_pin_hash']);
        $out['locked'] = ! empty($s['lock_pin_hash']);
        $out['fixed_total'] = self::fixedTotal($s);

        return $out;
    }
}
