<?php

namespace App\Support;

/**
 * Prepares the founder's photo: scaled for a phone and, when it was taken on a white background, cut out
 * so the store's color shows behind the person. The person is never changed. Any other background stays
 * as it is and the page shows the whole photo instead.
 */
final class FounderPhoto
{
    public const MAX_WIDTH = 1000;

    private const LIGHT = 228;

    /** @return array{bytes: string, cutout: bool}|null Null when the file is not a readable image. */
    public static function prepare(string $contents): ?array
    {
        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            return null;
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $nw = min($w, self::MAX_WIDTH);
        $nh = max(1, (int) round($h * $nw / $w));
        $canvas = imagecreatetruecolor($nw, $nh);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($image);

        $cutout = self::hasTransparentCorner($canvas, $nw) || self::cutWhiteBackground($canvas, $nw, $nh);
        ob_start();
        imagewebp($canvas, null, 86);
        $bytes = (string) ob_get_clean();
        imagedestroy($canvas);

        return $bytes === '' ? null : ['bytes' => $bytes, 'cutout' => $cutout];
    }

    private static function hasTransparentCorner(\GdImage $im, int $w): bool
    {
        return ((imagecolorat($im, 0, 0) >> 24) & 0x7F) > 100 && ((imagecolorat($im, $w - 1, 0) >> 24) & 0x7F) > 100;
    }

    private static function cutWhiteBackground(\GdImage $im, int $w, int $h): bool
    {
        // 1 = light pixel. White inside the person (a shirt, teeth) is kept: only light that touches the border goes.
        $light = str_repeat("\0", $w * $h);
        for ($y = 0, $i = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++, $i++) {
                $c = imagecolorat($im, $x, $y);
                if (($c & 0xFF) >= self::LIGHT && (($c >> 8) & 0xFF) >= self::LIGHT && (($c >> 16) & 0xFF) >= self::LIGHT) {
                    $light[$i] = "\1";
                }
            }
        }
        $sides = (int) ($h * 0.35);
        $border = 0;
        for ($x = 0; $x < $w; $x++) {
            $border += ord($light[$x]);
        }
        for ($y = 0; $y < $sides; $y++) {
            $border += ord($light[$y * $w]) + ord($light[$y * $w + $w - 1]);
        }
        if ($border < 0.9 * ($w + 2 * $sides)) {
            return false;
        }

        // The bottom edge is not a start: a white shirt cut by the frame must stay.
        $stack = [];
        for ($x = 0; $x < $w; $x++) {
            $stack[] = $x;
        }
        for ($y = 0; $y < $h; $y++) {
            $stack[] = $y * $w;
            $stack[] = $y * $w + $w - 1;
        }
        $gone = 0;
        while ($stack !== []) {
            $i = array_pop($stack);
            if ($light[$i] !== "\1") {
                continue;
            }
            $row = $i - $i % $w;
            for ($a = $i; $a > $row && $light[$a - 1] === "\1"; $a--);
            for ($b = $i; $b < $row + $w - 1 && $light[$b + 1] === "\1"; $b++);
            for ($p = $a; $p <= $b; $p++) {
                $light[$p] = "\2";
            }
            $gone += $b - $a + 1;
            foreach ([$row - $w, $row + $w] as $next) {
                if ($next < 0 || $next >= $w * $h) {
                    continue;
                }
                $run = false;
                for ($p = $next + $a - $row, $end = $next + $b - $row; $p <= $end; $p++) {
                    if ($light[$p] !== "\1") {
                        $run = false;
                    } elseif (! $run) {
                        $stack[] = $p;
                        $run = true;
                    }
                }
            }
        }
        if ($gone < 0.1 * $w * $h || $gone > 0.9 * $w * $h) {
            return false;
        }

        // Two soft rings hide the white fringe around hair and clothes.
        foreach (["\3" => 96, "\4" => 40] as $mark => $alpha) {
            $from = $mark === "\3" ? "\2" : "\3";
            $ring = [];
            for ($i = $w; $i < $w * ($h - 1); $i++) {
                if (ord($light[$i]) < 2 && ($light[$i - 1] === $from || $light[$i + 1] === $from || $light[$i - $w] === $from || $light[$i + $w] === $from)) {
                    $ring[] = $i;
                }
            }
            foreach ($ring as $i) {
                $light[$i] = $mark;
                $c = imagecolorat($im, $i % $w, intdiv($i, $w));
                imagesetpixel($im, $i % $w, intdiv($i, $w), ($alpha << 24) | ($c & 0xFFFFFF));
            }
        }
        for ($i = 0; $i < $w * $h; $i++) {
            if ($light[$i] === "\2") {
                imagesetpixel($im, $i % $w, intdiv($i, $w), 0x7F000000);
            }
        }

        return true;
    }
}
