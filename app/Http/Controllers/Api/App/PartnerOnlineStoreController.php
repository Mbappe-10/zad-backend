<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamilyProduct;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerOnlineCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** «متجري الإلكتروني»: which family products the partner shows online, and the partner's wallet breakdown. */
class PartnerOnlineStoreController extends Controller
{
    public function __construct(
        private readonly PartnerOnlineCatalogService $catalog,
        private readonly PartnerAccountService $partners,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $partner = $this->partner($request, 'online');
        $f = $request->validate(['family_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:80'],
            'filter' => ['nullable', 'in:all,published,eligible,expiring,out']]);

        return response()->json(['data' => $this->catalog->listing($partner, $f)]);
    }

    public function publish(Request $request): JsonResponse
    {
        return $this->set($request, true);
    }

    public function hide(Request $request): JsonResponse
    {
        return $this->set($request, false);
    }

    public function publishAll(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $out = $this->catalog->publishAllEligible($partner, $this->actor($request), $request->ip());

        return response()->json(['data' => $out, 'message' => 'انعرض '.count($out['published']).' منتج في متجرك.']);
    }

    private function set(Request $request, bool $publish): JsonResponse
    {
        $partner = $this->partner($request, 'online');
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer']])['ids'];
        $out = $this->catalog->setOnline($partner, $ids, $publish, $this->actor($request), $request->ip());
        $msg = $publish ? 'انعرض '.count($out['published']).' منتج.' : 'انخفى '.count($out['hidden']).' منتج من المتجر الإلكتروني (المخزون والكاشير ما تأثروا).';
        if ($out['refused']) {
            $msg .= ' ما انعرض: '.implode('، ', $out['refused']);
        }

        return response()->json(['data' => $out, 'message' => $msg]);
    }

    /**
     * The partner's wallet as a record of what it is owed: online sales, ZAD Sync's commission, families' dues
     * inside it, the partner's own share; plus the wallet's pending and available balances. Not a payment.
     */
    public function wallet(Request $request): JsonResponse
    {
        $partner = app(\App\Services\Partners\PartnerAccess::class)->require($request->user(), ['owner', 'accountant', 'auditor'])[0];
        $online = DB::table('partner_sale_items as i')->join('partner_sales as s', 's.id', '=', 'i.partner_sale_id')
            ->where('s.partner_account_id', $partner->id)->where('s.channel', 'online')
            ->selectRaw('COALESCE(SUM(i.line_total),0) as sales, COALESCE(SUM(i.family_amount),0) as families,
                COALESCE(SUM(i.commission_amount),0) as commission, COALESCE(SUM(i.zad_commission),0) as zad')->first();
        $returns = DB::table('partner_return_items as i')->join('partner_returns as r', 'r.id', '=', 'i.partner_return_id')
            ->join('partner_sales as s', 's.id', '=', 'r.partner_sale_id')
            ->where('r.partner_account_id', $partner->id)->where('s.channel', 'online')
            ->selectRaw('COALESCE(SUM(i.line_total),0) as sales, COALESCE(SUM(i.family_amount),0) as families, COALESCE(SUM(i.commission_amount),0) as commission, COALESCE(SUM(i.zad_commission),0) as zad')->first();
        $settlements = DB::table('order_settlements as s')->join('partner_order_terms as t', 't.order_id', '=', 's.order_id')
            ->where('t.partner_account_id', $partner->id)
            ->selectRaw('COALESCE(SUM(s.family_gross),0) as gross, COALESCE(SUM(s.family_commission),0) as zad, COALESCE(SUM(s.family_net),0) as net, COUNT(*) as orders')->first();
        $wallet = DB::table('wallets')->where('owner_type', \App\Models\ProductiveFamily::class)->where('owner_id', $partner->productive_family_id)->first();
        $r = fn ($v) => round((float) $v, 2);

        return response()->json(['data' => [
            'online_sales' => $r($online->sales - $returns->sales),
            'zad_commission' => $r($settlements->zad - $returns->zad),
            'zad_commission_reversed' => $r($returns->zad),
            'credited_to_wallet' => $r($settlements->net),
            'settled_orders' => (int) $settlements->orders,
            'families_due_inside' => $r($online->families - $returns->families),
            'partner_commission_gross' => $r($online->commission - $returns->commission),
            'partner_net_after_zad' => $r(($online->commission - $returns->commission) - ($online->zad - $returns->zad)),
            'wallet' => ['pending' => $r($wallet->pending_balance ?? 0), 'available' => $r($wallet->available_balance ?? 0)],
            'note' => 'الرصيد سجل مستحقات ومن ضمنه مستحقات الأسر؛ ليس كله ربحاً للشريك. الصرف للأسر من الشريك عبر التسويات.',
        ]]);
    }

    /** Public picture of a family product published online (stored as a data URL on the product). */
    public function image(int $product): Response
    {
        // Shown wherever the product is on sale: the online store, and the partner's cashier and menu.
        $p = PartnerFamilyProduct::query()->whereKey($product)
            ->where(fn ($q) => $q->where('online_status', 'published')->orWhere('is_active', true))->first(['image']);
        abort_unless($p && is_string($p->image) && preg_match('#^data:(image/(png|jpeg|webp));base64,(.+)$#', $p->image, $m), 404);

        return response((string) base64_decode($m[3]), 200, ['Content-Type' => $m[1], 'Cache-Control' => 'public, max-age=3600']);
    }

    private function partner(Request $request, ?string $staffPermission = null): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user())
            ?? ($staffPermission ? \App\Services\App\CashierStaffService::partnerForStaff($request->user(), $staffPermission) : null);
        abort_unless($partner !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');

        return $partner;
    }

    private function actor(Request $request): array
    {
        return ['type' => 'partner', 'id' => $request->user()->id, 'name' => $request->user()->name];
    }
}
