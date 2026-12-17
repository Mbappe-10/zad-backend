<?php

namespace App\Services\Presentations;

use Illuminate\Support\Facades\DB;

use App\Models\BusinessPresentation;
use Illuminate\Support\Carbon;

class BusinessPresentationService
{
    /** Meeting purpose => private deck. «general» uses the existing public company profile (no private link). */
    public const PURPOSES = [
        'investment' => ['deck' => 'investor', 'label' => 'استثمار', 'title' => 'زاد سينك للمستثمرين'],
        'partnership' => ['deck' => 'partner', 'label' => 'شراكة وتشغيل متجر', 'title' => 'زاد سينك للشركاء'],
        'cashier' => ['deck' => 'cashier', 'label' => 'شراء خدمة الكاشير', 'title' => 'كاشير زاد سينك'],
    ];

    public const DECKS = ['investor', 'partner', 'cashier'];

    public function profileUrl(): string
    {
        return (string) config('services.zad.company_profile_url', 'https://zadsync.com/company-profile/index.html');
    }

    /** Media the cashier deck plays (real recordings of the menu screens). */
    public const MEDIA = ['sig_poster.mp4', 'sig_book.mp4', 'sig_night.mp4', 'sig_poster.jpg', 'sig_book.jpg', 'sig_night.jpg'];

    public function html(string $deck, ?string $recipient = null): string
    {
        abort_unless(in_array($deck, self::DECKS, true), 404);

        $html = (string) file_get_contents(resource_path("presentations/{$deck}.html"));
        // Absolute, so the dashboard preview (another origin) plays the same videos.
        $html = str_replace('presentations/cashier/', $this->mediaUrl(''), $html);
        // The recipient's name on the confidential gate and the watermark: a JS string, escaped.
        $name = trim(mb_substr((string) $recipient, 0, 80));
        $json = $name === '' ? '"__ZAD_RECIPIENT__"' : json_encode($name, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return str_replace('"__ZAD_RECIPIENT__"', (string) $json, $html);
    }

    public function mediaUrl(string $file): string
    {
        return rtrim((string) config('app.url'), '/').'/presentations/media/'.$file;
    }

    public function mediaPath(string $file): ?string
    {
        return in_array($file, self::MEDIA, true) ? resource_path('presentations/media/'.$file) : null;
    }

    public function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/p/'.$token;
    }

    /** @return array{0: BusinessPresentation, 1: string} */
    public function create(array $data, ?int $userId): array
    {
        $purpose = self::PURPOSES[$data['purpose']];
        $token = bin2hex(random_bytes(24));

        $expires = match ($data['expires_in'] ?? null) {
            '24h' => now()->addDay(),
            '30d' => now()->addDays(30),
            'custom' => Carbon::parse($data['expires_at']),
            default => now()->addDays(7),
        };

        $presentation = BusinessPresentation::query()->create([
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => $token,
            'purpose' => $data['purpose'],
            'deck' => $purpose['deck'],
            'recipient_name' => trim($data['recipient_name']),
            'organization' => filled($data['organization'] ?? null) ? trim($data['organization']) : null,
            'recipient_phone' => $this->phone($data['recipient_phone'] ?? null),
            'device_limit' => (int) ($data['device_limit'] ?? 2),
            'internal_note' => $data['internal_note'] ?? null,
            'expires_at' => $expires,
            'created_by' => $userId,
        ]);

        return [$presentation, $token];
    }

    public function findByToken(string $token): ?BusinessPresentation
    {
        return BusinessPresentation::query()->where('token_hash', hash('sha256', $token))->first();
    }

    public function payload(BusinessPresentation $p): array
    {
        $status = $p->status();

        return [
            'id' => $p->id,
            'purpose' => $p->purpose,
            'purpose_label' => self::PURPOSES[$p->purpose]['label'] ?? $p->purpose,
            'deck' => $p->deck,
            'deck_title' => self::PURPOSES[$p->purpose]['title'] ?? $p->deck,
            'recipient_name' => $p->recipient_name,
            'organization' => $p->organization,
            'internal_note' => $p->internal_note,
            'status' => $status,
            'expires_at' => $p->expires_at->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
            'revoked_at' => $p->revoked_at?->toIso8601String(),
            'views_count' => $p->views_count,
            'last_viewed_at' => $p->last_viewed_at?->toIso8601String(),
            'recipient_phone' => $p->recipient_phone,
            'device_limit' => (int) $p->device_limit,
            'devices_count' => $this->devices($p)->count(),
            'acknowledged_at' => $p->acknowledged_at?->toIso8601String(),
            'blocked_count' => (int) $p->blocked_count,
            'last_blocked_at' => $p->last_blocked_at?->toIso8601String(),
            'url' => $status === 'active' ? $this->url($p->token_encrypted) : null,
        ];
    }

    /** The name on the confidential gate and the watermark: the shop (or person), with the phone's last digits. */
    public function label(BusinessPresentation $p): string
    {
        $name = $p->organization ?: $p->recipient_name;
        $tail = $p->recipient_phone ? ' · '.substr($p->recipient_phone, -4) : '';

        return $name.$tail;
    }

    public function phone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);

        return $digits === '' ? null : mb_substr($digits, -15);
    }

    /** Devices that may open this link: the first ones that opened it, up to its limit. */
    public function devices(BusinessPresentation $p): \Illuminate\Support\Collection
    {
        return DB::table('business_presentation_views')->where('business_presentation_id', $p->id)
            ->where('allowed', true)->distinct()->pluck('device_hash');
    }

    /** Records this opening and says whether the device may see the deck. */
    public function admit(BusinessPresentation $p, string $deviceId, ?string $ip, ?string $agent): bool
    {
        $hash = hash('sha256', 'zp|'.$p->id.'|'.$deviceId);
        $known = $this->devices($p);
        $allowed = $known->contains($hash) || (int) $p->device_limit === 0 || $known->count() < (int) $p->device_limit;

        DB::table('business_presentation_views')->insert([
            'business_presentation_id' => $p->id, 'device_hash' => $hash, 'allowed' => $allowed,
            'ip' => $ip ? mb_substr($ip, 0, 45) : null, 'user_agent' => $agent ? mb_substr($agent, 0, 180) : null,
            'created_at' => now(),
        ]);

        if ($allowed) {
            $p->increment('views_count', 1, ['last_viewed_at' => now()]);
        } else {
            $p->increment('blocked_count', 1, ['last_blocked_at' => now()]);
        }

        return $allowed;
    }

    /** The owner frees the link for new devices; the log stays. */
    public function resetDevices(BusinessPresentation $p): void
    {
        DB::table('business_presentation_views')->where('business_presentation_id', $p->id)->update(['allowed' => false]);
    }

    public function views(BusinessPresentation $p, int $limit = 40): array
    {
        return DB::table('business_presentation_views')->where('business_presentation_id', $p->id)
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($v) => [
                'at' => \Illuminate\Support\Carbon::parse($v->created_at)->toIso8601String(),
                'device' => substr($v->device_hash, 0, 6),
                'allowed' => (bool) $v->allowed,
                'ip' => $v->ip,
                'agent' => $this->agentLabel((string) $v->user_agent),
            ])->all();
    }

    private function agentLabel(string $ua): string
    {
        $device = match (true) {
            str_contains($ua, 'iPhone') => 'آيفون', str_contains($ua, 'iPad') => 'آيباد',
            str_contains($ua, 'Android') => 'أندرويد', str_contains($ua, 'Windows') => 'ويندوز',
            str_contains($ua, 'Macintosh') => 'ماك', default => 'جهاز',
        };
        $app = match (true) {
            str_contains($ua, 'WhatsApp') => 'واتساب', str_contains($ua, 'Instagram') => 'إنستقرام',
            str_contains($ua, 'CriOS') || str_contains($ua, 'Chrome') => 'كروم',
            str_contains($ua, 'Safari') => 'سفاري', default => '',
        };

        return trim($device.' '.$app);
    }
}
