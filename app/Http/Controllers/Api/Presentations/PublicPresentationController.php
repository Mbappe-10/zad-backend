<?php

namespace App\Http\Controllers\Api\Presentations;

use App\Http\Controllers\Controller;
use App\Services\Presentations\BusinessPresentationService;
use Illuminate\Http\Response;

/** The page a recipient opens from a private presentation link: one deck, no account, until expiry or revoke. */
class PublicPresentationController extends Controller
{
    private const HEADERS = [
        'Content-Type' => 'text/html; charset=UTF-8',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Cache-Control' => 'no-store, private, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Frame-Options' => 'SAMEORIGIN',
    ];

    public function show(string $token, BusinessPresentationService $presentations): Response
    {
        $presentation = $presentations->findByToken($token);

        if (! $presentation || $presentation->status() !== 'active') {
            return response($this->expiredPage(), 410, self::HEADERS);
        }

        // Each browser gets its own device id; the link opens only on the first devices, up to its limit.
        $cookie = 'zpd_'.$presentation->id;
        $device = (string) request()->cookie($cookie);
        if (! preg_match('/^[a-f0-9]{32}$/', $device)) {
            $device = bin2hex(random_bytes(16));
        }
        $jar = cookie($cookie, $device, 60 * 24 * 365, '/p', null, request()->isSecure(), true, false, 'lax');

        if (! $presentations->admit($presentation, $device, request()->ip(), request()->userAgent())) {
            return response($this->lockedPage(), 403, self::HEADERS)->withCookie($jar);
        }

        return response($presentations->html($presentation->deck, $presentations->label($presentation)), 200, self::HEADERS)->withCookie($jar);
    }

    /** The recipient ticked the confidentiality pledge: the first time is kept as evidence. */
    public function acknowledge(string $token, BusinessPresentationService $presentations): \Illuminate\Http\JsonResponse
    {
        $presentation = $presentations->findByToken($token);
        abort_unless($presentation && $presentation->status() === 'active', 404);
        if (! $presentation->acknowledged_at) {
            $presentation->forceFill(['acknowledged_at' => now(), 'ack_ip' => mb_substr((string) request()->ip(), 0, 45)])->save();
        }

        return response()->json(['ok' => true]);
    }

    private function lockedPage(): string
    {
        return '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>زاد سينك</title></head>'
            .'<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#F3EBDC;color:#2A1E14;font-family:system-ui,sans-serif;text-align:center;padding:24px">'
            .'<div style="max-width:420px"><div style="width:56px;height:56px;margin:0 auto 18px;border-radius:16px;background:linear-gradient(135deg,#D2601F,#A87A22);display:grid;place-items:center;font-size:26px;font-weight:700;color:#fff">ز</div>'
            .'<h1 style="font-size:22px;margin:0 0 10px">هذا العرض مفتوح على جهاز آخر</h1>'
            .'<p style="color:#6F5E4B;line-height:1.8;margin:0">العرض خاص وسري ومقفل على جهاز المستلم. إذا كنت أنت المستلم وتبغى تفتحه من هذا الجهاز، تواصل مع مرسل العرض يفتح لك القفل.</p></div></body></html>';
    }

    /** The deck's videos, served with Range support (iPhone Safari needs it to play video). */
    public function media(string $file, BusinessPresentationService $presentations)
    {
        $path = $presentations->mediaPath($file);
        abort_unless($path && is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => str_ends_with($file, '.mp4') ? 'video/mp4' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=604800',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    private function expiredPage(): string
    {
        return '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>زاد سينك</title></head>'
            .'<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#071528;color:#fff;font-family:system-ui,sans-serif;text-align:center;padding:24px">'
            .'<div><div style="width:56px;height:56px;margin:0 auto 18px;border-radius:16px;background:linear-gradient(135deg,#F26A21,#D9A441);display:grid;place-items:center;font-size:26px;font-weight:700;color:#071528">ز</div>'
            .'<p style="font-size:18px;line-height:1.8;max-width:420px">انتهت صلاحية هذا الرابط. تواصل مع مرسله للحصول على رابط جديد.</p></div></body></html>';
    }
}
