<?php

namespace App\Services\App;

use App\Models\CustomMessage;
use App\Models\CustomRequest;
use App\Models\Order;
use App\Services\OrderChatRetentionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * «على كيفك» storage clean-up, on the same retention days as the order chats: once the customer has
 * received the order (or the request closed without one), the photo, the voice notes and the chat
 * text go. The deal itself stays: the request, price cards, counters, invoice lines and the order.
 */
class CustomRequestRetentionService
{
    private const CHAT_KINDS = ['text', 'voice'];

    private const CLOSED = ['expired', 'cancelled', 'closed'];

    public function __construct(
        private readonly OrderChatRetentionService $chatRetention,
        private readonly CustomRequestService $requests,
    ) {}

    /** @return array{requests:int,files:int,messages:int,failed:int} */
    public function purge(): array
    {
        $cutoff = now()->subDays($this->chatRetention->retentionDays());
        $result = ['requests' => 0, 'files' => 0, 'messages' => 0, 'failed' => 0];

        CustomRequest::query()
            ->with('order')
            ->where('created_at', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNotNull('image_url')->orWhereNotNull('voice_url')
                ->orWhereHas('messages', fn ($m) => $m->whereIn('kind', self::CHAT_KINDS)))
            ->chunkById(100, function ($rows) use ($cutoff, &$result): void {
                foreach ($rows as $request) {
                    try {
                        $finishedAt = $this->finishedAt($request);
                        if ($finishedAt !== null && $finishedAt->lte($cutoff)) {
                            $this->purgeOne($request, $result);
                        }
                    } catch (Throwable $e) {
                        // The link stays on the row, so tomorrow's run tries the same file again.
                        $result['failed']++;
                        report($e);
                    }
                }
            });

        return $result;
    }

    /** When the deal ended, or null while the customer may still need the photo. */
    private function finishedAt(CustomRequest $request): ?Carbon
    {
        $this->requests->refreshState($request);
        $order = $request->order;

        if ($order !== null) {
            if (in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true)) {
                return $this->date($order->delivered_at) ?? $this->date($order->updated_at);
            }
            if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)) {
                return $this->date($order->cancelled_at) ?? $this->date($order->updated_at);
            }
            if ($order->payment_status === Order::PAYMENT_PAID) {
                return null; // paid and not delivered yet
            }
        }
        if (in_array($request->status, self::CLOSED, true)) {
            return $this->date($request->updated_at);
        }

        // Agreed on a price but never paid: it ends when its delivery time passes.
        return $request->status === 'agreed' && $request->delivery_at?->isPast() ? $this->date($request->delivery_at) : null;
    }

    /** @param array{requests:int,files:int,messages:int,failed:int} $result */
    private function purgeOne(CustomRequest $request, array &$result): void
    {
        foreach (['image_url' => [], 'voice_url' => ['voice_seconds' => null]] as $column => $with) {
            if ($request->{$column}) {
                $result['files'] += $this->deleteFile($request->{$column});
                CustomRequest::withoutTimestamps(fn () => $request->forceFill([$column => null] + $with)->save());
            }
        }
        CustomMessage::query()->where('custom_request_id', $request->id)->whereIn('kind', self::CHAT_KINDS)
            ->orderBy('id')->get()->each(function (CustomMessage $message) use (&$result): void {
                if ($message->voice_url) {
                    $result['files'] += $this->deleteFile($message->voice_url);
                }
                $message->delete();
                $result['messages']++;
            });
        $result['requests']++;
    }

    /** Only files this feature uploaded itself; any other link is left alone. */
    private function deleteFile(string $url): int
    {
        if (! preg_match('~(custom-(?:images|voice)/\d{4}-\d{2}/[0-9a-f\-]{36}\.[a-z0-9]{1,5})$~i', (string) parse_url($url, PHP_URL_PATH), $m)) {
            return 0;
        }
        if (! Storage::disk('public')->delete($m[1])) {
            throw new \RuntimeException('Could not delete '.$m[1]);
        }

        return 1;
    }

    private function date(mixed $value): ?Carbon
    {
        return $value ? Carbon::parse($value) : null;
    }
}
