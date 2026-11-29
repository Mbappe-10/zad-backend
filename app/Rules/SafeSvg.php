<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * SVG files are served from the public disk as-is, so an SVG carrying script would
 * run on the platform domain. Images pass untouched; an SVG is refused when it holds
 * script, event handlers, javascript: links, embedded HTML or external entities.
 */
class SafeSvg implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $extension = strtolower((string) $value->getClientOriginalExtension());
        $mime = strtolower((string) $value->getMimeType());
        $head = (string) @file_get_contents($value->getRealPath(), false, null, 0, 2048);
        $looksSvg = $extension === 'svg' || str_contains($mime, 'svg') || stripos($head, '<svg') !== false;
        if (! $looksSvg) {
            return;
        }

        $content = (string) @file_get_contents($value->getRealPath());
        if (self::isDangerous($content)) {
            $fail('ملف SVG يحتوي على أكواد غير مسموحة. ارفع الشعار بصيغة PNG أو SVG نظيف.');
        }
    }

    public static function isDangerous(string $content): bool
    {
        $patterns = [
            '/<\s*script/i',
            '/\son[a-z]+\s*=/i',
            '/(java|vb)script\s*:/i',
            '/<\s*foreignObject/i',
            '/<\s*(iframe|embed|object|link|meta|base)\b/i',
            '/<!ENTITY/i',
            '/<!DOCTYPE[^>]*\[/i',
            '/data\s*:\s*text\/html/i',
            '/xlink:href\s*=\s*["\']\s*(?!#|data:image\/)/i',
            '/\shref\s*=\s*["\']\s*(?!#|data:image\/)/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return true;
            }
        }

        return false;
    }
}
