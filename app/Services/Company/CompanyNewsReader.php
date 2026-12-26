<?php

namespace App\Services\Company;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Reads the owner's own Google Alerts feeds. It keeps a title, a link and a date; it never calls news a fact. */
class CompanyNewsReader
{
    /** Only Google Alerts: this address is fetched by our server, so nothing else is allowed. */
    public static function allowed(string $url): bool
    {
        return preg_match('#^https://www\.google\.(com|com\.sa)/alerts/feeds/[0-9]+/[0-9]+$#', $url) === 1;
    }

    public function read(array $feeds): int
    {
        $new = 0;
        foreach (array_slice(array_filter($feeds, fn ($u): bool => is_string($u) && self::allowed($u)), 0, 10) as $feed) {
            try {
                $body = Http::connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])->get($feed)->throw()->body();
                $new += $this->store($body);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $new;
    }

    public function store(string $xml): int
    {
        if (strlen($xml) > 2_000_000 || stripos($xml, '<!DOCTYPE') !== false) {
            return 0;
        }
        $feed = @simplexml_load_string($xml, options: LIBXML_NONET);
        if ($feed === false) {
            return 0;
        }
        $clean = fn (string $s, int $max): string => mb_substr(trim(html_entity_decode(strip_tags(html_entity_decode($s)), ENT_QUOTES | ENT_HTML5)), 0, $max);
        $topic = $clean((string) $feed->title, 160);
        $new = 0;
        foreach ($feed->entry as $entry) {
            $link = (string) ($entry->link['href'] ?? '');
            parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
            $url = is_string($query['url'] ?? null) ? $query['url'] : $link; // Google wraps the real address
            $title = $clean((string) $entry->title, 300);
            if ($title === '' || preg_match('#^https?://#i', $url) !== 1 || strlen($url) > 1000) {
                continue;
            }
            $new += DB::table('company_news')->insertOrIgnore(['hash' => hash('sha256', $url), 'topic' => $topic ?: null, 'title' => $title, 'url' => $url,
                'published_at' => rescue(fn () => Carbon::parse((string) $entry->published)->utc(), now(), false), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $new;
    }
}
