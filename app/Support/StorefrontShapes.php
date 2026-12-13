<?php

namespace App\Support;

/**
 * The approved storefront looks and colors. A shape defines the layout of the store page;
 * a color is a palette that applies to any shape. The three shapes already live in the system
 * are not listed here yet: their ids must be confirmed before they are added.
 */
final class StorefrontShapes
{
    /** @var array<string, array{name: string, plans: list<string>}> */
    public const SHAPES = [
        'magazine' => ['name' => 'المجلة', 'plans' => ['gold', 'silver']],
        'carousel_3d' => ['name' => 'الكاروسيل المجسّم', 'plans' => ['gold']],
        'bento_tilt' => ['name' => 'البينتو المائل', 'plans' => ['gold']],
        'circular_plates' => ['name' => 'الأطباق الدائرية', 'plans' => ['gold']],
        'cinematic' => ['name' => 'السينمائي', 'plans' => ['gold', 'silver']],
        'parallax_epic' => ['name' => 'البارالاكس الملحمي', 'plans' => ['gold']],
        'heart_flip' => ['name' => 'القلب ثلاثي الأبعاد', 'plans' => ['gold', 'silver']],
        'vertical_story' => ['name' => 'الستوري الرأسي', 'plans' => ['gold']],
        'rotating_shelf' => ['name' => 'الرف الدوّار', 'plans' => ['gold']],
        'live_mosaic' => ['name' => 'الموزاييك الحي', 'plans' => ['gold']],
        'flying_cards' => ['name' => 'الكروت المتطايرة', 'plans' => ['gold']],
        'endless_marquee' => ['name' => 'الشريط اللانهائي', 'plans' => ['gold']],
        'radial_dial' => ['name' => 'العجلة الدوّارة', 'plans' => ['gold']],
    ];

    /** @var array<string, array{name: string, bg: string, surf: string, ink: string, mut: string, accent: string, accent2: string, line: string}> */
    public const COLORS = [
        'gold_on_black' => ['name' => 'ذهب على أسود', 'bg' => '#0C0B0A', 'surf' => '#171513', 'ink' => '#F5EBD0', 'mut' => '#B9A67A', 'accent' => '#D4AF37', 'accent2' => '#F6E27A', 'line' => '#2B2719'],
        'royal_navy' => ['name' => 'كحلي ملكي', 'bg' => '#08142A', 'surf' => '#0F2140', 'ink' => '#F4F7FF', 'mut' => '#9DB0D6', 'accent' => '#E9C46A', 'accent2' => '#F4E4A6', 'line' => '#18305A'],
        'velvet_burgundy' => ['name' => 'برغندي مخملي', 'bg' => '#1A0710', 'surf' => '#250B16', 'ink' => '#FCEFF3', 'mut' => '#D8A6B6', 'accent' => '#E8B4A0', 'accent2' => '#F7D6C8', 'line' => '#3A1424'],
        'modern_emerald' => ['name' => 'زمردي حديث', 'bg' => '#06140F', 'surf' => '#0C2219', 'ink' => '#ECFDF5', 'mut' => '#8FC7AE', 'accent' => '#34D399', 'accent2' => '#A7F3D0', 'line' => '#133A2B'],
        'warm_amber' => ['name' => 'عنبري دافئ', 'bg' => '#1A110A', 'surf' => '#261A10', 'ink' => '#FFF4E3', 'mut' => '#CFB08A', 'accent' => '#F59E0B', 'accent2' => '#FCD34D', 'line' => '#3A2715'],
        'luxe_rose' => ['name' => 'وردي فاخر', 'bg' => '#FFF6F8', 'surf' => '#FFFFFF', 'ink' => '#2B0F1A', 'mut' => '#8A5A6B', 'accent' => '#C0396B', 'accent2' => '#E8789E', 'line' => '#F6DDE5'],
        'neon_night' => ['name' => 'نيون ليل', 'bg' => '#07060F', 'surf' => '#110F1F', 'ink' => '#F1F0FF', 'mut' => '#8F8BB8', 'accent' => '#22D3EE', 'accent2' => '#E879F9', 'line' => '#1E1B33'],
        'golden_desert' => ['name' => 'صحراء ذهبية', 'bg' => '#F8F1E4', 'surf' => '#FFFBF3', 'ink' => '#3A2612', 'mut' => '#8C6E47', 'accent' => '#B7791F', 'accent2' => '#D69E2E', 'line' => '#E8D8BA'],
        'minimal_white' => ['name' => 'أبيض مينيمال', 'bg' => '#FAFAF8', 'surf' => '#FFFFFF', 'ink' => '#111111', 'mut' => '#6B6B6B', 'accent' => '#111111', 'accent2' => '#C9A24A', 'line' => '#ECECE8'],
        'sea_mint' => ['name' => 'بحر ونعناع', 'bg' => '#EFFBF8', 'surf' => '#FFFFFF', 'ink' => '#0B3B3A', 'mut' => '#4E8580', 'accent' => '#0D9488', 'accent2' => '#5EEAD4', 'line' => '#D5F3EC'],
    ];

    public static function isShape(?string $id): bool
    {
        return $id !== null && array_key_exists($id, self::SHAPES);
    }

    public static function isColor(?string $id): bool
    {
        return $id !== null && array_key_exists($id, self::COLORS);
    }

    /** @return list<array{id: string, name: string, plans: list<string>}> */
    public static function shapeList(): array
    {
        return array_map(
            fn (string $id, array $s) => ['id' => $id, 'name' => $s['name'], 'plans' => $s['plans']],
            array_keys(self::SHAPES),
            self::SHAPES,
        );
    }

    /** @return list<array{id: string, name: string, accent: string, accent2: string}> */
    public static function colorList(): array
    {
        return array_map(
            fn (string $id, array $c) => ['id' => $id, 'name' => $c['name'], 'accent' => $c['accent'], 'accent2' => $c['accent2']],
            array_keys(self::COLORS),
            self::COLORS,
        );
    }
}
