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

        $presentation->increment('views_count', 1, ['last_viewed_at' => now()]);

        return response($presentations->html($presentation->deck, $presentation->organization ?: $presentation->recipient_name), 200, self::HEADERS);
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
