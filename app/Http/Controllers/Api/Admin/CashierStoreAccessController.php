<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Services\App\CashierSelfOrderService;
use App\Services\App\DeviceLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Platform owner's support tools for one shop's cashier: its public menu link and
 * a link code to pair a menu screen. Nothing here reads or changes the owner's
 * PIN, sessions, or sends any message to the shop. Every call is audit-logged.
 */
class CashierStoreAccessController extends Controller
{
    public function __construct(
        private readonly CashierSelfOrderService $selfOrders,
        private readonly DeviceLinkService $links,
    ) {}

    public function menuLink(Request $request, Store $store): JsonResponse
    {
        $this->owner($request);
        $this->audit($request, $store, 'cashier.menu_link.viewed');

        $enabled = $this->selfOrders->available($store);

        return response()->json(['data' => [
            'store_id' => $store->id,
            'store_name' => $store->name_ar,
            'enabled' => $enabled,
            'url' => $enabled ? $this->selfOrders->url($store) : null,
        ]]);
    }

    public function screenLink(Request $request, Store $store): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:60']]);
        $name = trim((string) ($data['name'] ?? '')) ?: 'شاشة منيو';
        $link = $this->links->create($store, 'menu', $name, null);
        $this->audit($request, $store, 'cashier.screen_link.created', ['station' => 'menu']);

        return response()->json(['data' => $link]);
    }

    private function audit(Request $request, Store $store, string $action, ?array $after = null): void
    {
        PlatformAuditLog::query()->create([
            'user_id' => $request->user()?->id,
            'resource' => 'cashier_zad',
            'record_id' => $store->id,
            'action' => $action,
            'before' => null,
            'after' => $after,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
        ]);
    }

    private function owner(Request $request): void
    {
        abort_unless($request->user()?->isPlatformOwner(), 403, 'إدارة كاشير زاد خاصة بمالك المنصة.');
    }
}
