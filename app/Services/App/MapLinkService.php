<?php

namespace App\Services\App;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Turns a shared place (Google Maps, Apple Maps, or plain coordinates) into a point. Only map sites are ever
 * opened, one step at a time, so a pasted link cannot send the server anywhere else.
 */
class MapLinkService
{
    private const HOSTS = ['maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com', 'google.com.sa', 'www.google.com.sa',
        'maps.google.com.sa', 'maps.apple.com', 'maps.apple', 'consent.google.com'];

    private const NUM = '(-?\d{1,3}(?:\.\d+)?)';

    /** @return array{latitude: float, longitude: float}|null */
    public function resolve(string $text): ?array
    {
        $text = trim(CashierCustomerBook::western($text));
        if (preg_match('/^\(?\s*'.self::NUM.'\s*[,،]\s*'.self::NUM.'\s*\)?$/u', $text, $m)) {
            return $this->point($m[1], $m[2]);
        }
        if (! preg_match('#https?://[^\s<>"]+#iu', $text, $m)) {
            return null;
        }
        $url = (string) preg_replace('#^http://#i', 'https://', rtrim($m[0], '.,،)'));
        for ($step = 0; $step < 5; $step++) {
            if (! $this->allowed($url)) {
                return null;
            }
            if ($point = $this->fromUrl($url)) {
                return $point;
            }
            try {
                $response = Http::connectTimeout(4)->timeout(8)->withOptions(['allow_redirects' => false])
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; ZadSync)', 'Accept-Language' => 'ar,en'])->get($url);
            } catch (Throwable) {
                return null;
            }
            $next = $response->redirect() ? trim((string) $response->header('Location')) : '';
            if ($next === '') {
                return $this->fromPage(substr($response->body(), 0, 600000));
            }
            $url = str_starts_with($next, '/') ? 'https://'.parse_url($url, PHP_URL_HOST).$next : (string) preg_replace('#^http://#i', 'https://', $next);
        }

        return null;
    }

    private function allowed(string $url): bool
    {
        $p = parse_url($url);

        return is_array($p) && ($p['scheme'] ?? '') === 'https' && ! isset($p['port']) && ! isset($p['user'])
            && in_array(strtolower($p['host'] ?? ''), self::HOSTS, true);
    }

    private function fromUrl(string $url): ?array
    {
        $u = rawurldecode(rawurldecode($url));
        // The pin itself first, then what was asked for, and the middle of the map last.
        foreach (['/!3d'.self::NUM.'!4d'.self::NUM.'/', '/[?&](?:q|query|ll|sll|coordinate|destination|daddr|address)=(?:loc:)?\s*\+?'.self::NUM.'\s*,\s*\+?'.self::NUM.'(?![\d.])/',
            '#/(?:search|place|dir)/(?:[^/]*/)?'.self::NUM.',\s*\+?'.self::NUM.'(?![\d.])#', '/@'.self::NUM.','.self::NUM.'/'] as $pattern) {
            if (preg_match($pattern, $u, $m) && ($point = $this->point($m[1], $m[2]))) {
                return $point;
            }
        }

        return null;
    }

    private function fromPage(string $html): ?array
    {
        $html = html_entity_decode($html);
        foreach (['/[?&](?:markers|center)=(?:[^&"]*?%7C)?'.self::NUM.'(?:%2C|,)'.self::NUM.'/i', '/"latitude"\s*:\s*"?'.self::NUM.'"?\s*,\s*"longitude"\s*:\s*"?'.self::NUM.'/',
            '/place:location:latitude"\s+content="'.self::NUM.'"[\s\S]{0,200}?place:location:longitude"\s+content="'.self::NUM.'"/'] as $pattern) {
            if (preg_match($pattern, $html, $m) && ($point = $this->point($m[1], $m[2]))) {
                return $point;
            }
        }

        return null;
    }

    /** Inside Saudi Arabia, or it is not a place we can deliver to. */
    private function point(string $lat, string $lng): ?array
    {
        $lat = (float) $lat;
        $lng = (float) $lng;

        return $lat >= 16 && $lat <= 32.5 && $lng >= 34 && $lng <= 56 ? ['latitude' => round($lat, 7), 'longitude' => round($lng, 7)] : null;
    }
}
