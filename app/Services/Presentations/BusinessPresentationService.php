<?php

namespace App\Services\Presentations;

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
            'url' => $status === 'active' ? $this->url($p->token_encrypted) : null,
        ];
    }
}
