<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSale;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierGrowthService;
use App\Services\App\CashierPagerService;
use App\Services\SaleReceiptService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What the partner's «بيع منتجات الأسر» cashier adds on top of one agency invoice per family, the same way
 * كاشير زاد برو works (customer phone, WhatsApp, loyalty), without touching كاشير زاد برو itself:
 *
 *  - Merged receipt: one basket from several families. Each family still gets its own official invoice (the only
 *    documents in the archive and in the family's yearly total); the customer gets one receipt that lists them.
 *    It is not a tax document. A return made with it, inside the partner's return window, becomes a credit note
 *    on the family's own invoice.
 *  - Company invoice: for a VAT-registered partner. The partner resells the goods under its own name and VAT
 *    number (VAT Law art. 9: a taxable person supplying in his own name on behalf of another is treated as the
 *    supplier). Each family's invoice is recorded as a supply to the partner; the company gets one tax invoice
 *    from the partner's cashier.
 */
class PartnerCashierSalesService
{
    public function __construct(
        private readonly PartnerTradeService $trade,
        private readonly PartnerReturnService $returns,
        private readonly PartnerAgencyInvoiceService $invoices,
    ) {}

    // ------------------------------------------------------------------ customer extras (loyalty + WhatsApp)

    /**
     * Loyalty points/stamps and the WhatsApp message, exactly as كاشير زاد برو does them, for a document that is
     * not a cashier receipt. The receipt object is only read, never saved.
     */
    public function customerExtras(?Store $store, ?string $phone, float $total, string $number, string $url, ?string $name, string $shopName): array
    {
        $phone = CashierGrowthService::normalizePhone($phone);
        if ($store === null || $phone === null) {
            return ['loyalty' => null, 'whatsapp' => null];
        }
        $growth = app(CashierGrowthService::class);
        $pager = app(CashierPagerService::class);
        $doc = (new SaleReceipt())->forceFill(['customer_phone' => $phone, 'total' => $total, 'customer_name' => $name,
            'store_name' => $shopName, 'number' => $number]);
        $loyalty = $growth->ready() ? $growth->applySale($store, $doc, null) : null;
        if ($loyalty && isset($loyalty['id']) && $pager->ready()) {
            $loyalty['card_url'] = $pager->cardUrl($pager->cardToken((int) $loyalty['id']));
        }

        return ['loyalty' => $loyalty, 'whatsapp' => $growth->whatsappMessage($store, $doc, $url, $loyalty)];
    }

    public function shopName(PartnerAccount $partner): string
    {
        $s = PartnerAgencyInvoiceService::settings($partner);

        return (string) ($s['name'] ?: $s['legal']);
    }

    // ------------------------------------------------------------------ shared

    /**
     * Lines from several families, checked before anything is written: every family active with a signed
     * contract, every quantity available. Returns [familyId => lines].
     *
     * @return array<int, array<int, array{product_id: int, qty: int}>>
     */
    private function groupByFamily(PartnerAccount $partner, array $lines): array
    {
        $qty = collect($lines)->groupBy(fn ($l) => (int) $l['product_id'])->map(fn ($g) => (int) $g->sum('qty'));
        $products = PartnerFamilyProduct::query()->whereIn('id', $qty->keys())->where('partner_account_id', $partner->id)->get()->keyBy('id');
        if ($products->count() !== $qty->count()) {
            throw ValidationException::withMessages(['items' => ['منتج غير موجود.']]);
        }
        $stock = app(PartnerStockService::class);
        $groups = [];
        foreach ($qty as $id => $q) {
            $p = $products[$id];
            abort_if(! $p->is_active, 409, "«{$p->name}» موقوف.");
            $sellable = $stock->sellable($p);
            abort_if($q < 1 || $q > $sellable, 409, "المتاح للبيع من «{$p->name}» {$sellable} بس.");
            $groups[(int) $p->partner_family_id][] = ['product_id' => (int) $id, 'qty' => $q];
        }
        foreach (array_keys($groups) as $fid) {
            $family = PartnerFamily::query()->whereKey($fid)->where('partner_account_id', $partner->id)->firstOrFail();
            abort_unless($family->status === 'active', 409, "«{$family->store_name}» مو فعّالة، ما يصير البيع باسمها.");
            abort_unless($this->trade->contractFor($family) !== null, 409, "«{$family->store_name}» ما وقّعت عقد الوكالة الحالي.");
        }
        ksort($groups);

        return $groups;
    }

    // ------------------------------------------------------------------ merged receipt

    public function mergedUrl(object $m): string
    {
        return rtrim((string) config('app.url'), '/').'/mr/'.$m->public_token;
    }

    /**
     * @param array $customer customer_phone, customer_name, customer_vat_number
     * @return array{merged: object, sales: \Illuminate\Support\Collection}
     */
    public function sellMerged(PartnerAccount $partner, ?Store $store, array $lines, string $method, ?User $cashier, ?string $cashierName, array $customer): array
    {
        $groups = $this->groupByFamily($partner, $lines);
        abort_if(count($groups) < 1, 422, 'السلة فاضية.');

        return DB::transaction(function () use ($partner, $store, $groups, $method, $cashier, $cashierName, $customer): array {
            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $seq = (int) DB::table('partner_merged_receipts')->where('partner_account_id', $partner->id)->max('sequence') + 1;
            $id = DB::table('partner_merged_receipts')->insertGetId([
                'partner_account_id' => $partner->id, 'store_id' => $store?->id, 'sequence' => $seq,
                'number' => sprintf('MR-%d-%06d', $partner->id, $seq), 'public_token' => Str::random(40), 'sale_ids' => '[]',
                'total' => 0, 'payment_method' => $method,
                'customer_phone' => CashierGrowthService::normalizePhone($customer['customer_phone'] ?? null),
                'customer_name' => ($n = trim((string) ($customer['customer_name'] ?? ''))) !== '' ? mb_substr($n, 0, 120) : null,
                'cashier_name' => $cashierName ?? $cashier?->name, 'cashier_user_id' => $cashier?->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $sales = collect();
            foreach ($groups as $fid => $familyLines) {
                $sales->push($this->trade->sell($partner, $fid, $familyLines, $method, $cashier, $cashierName,
                    $customer + ['merged_receipt_id' => $id]));
            }
            DB::table('partner_merged_receipts')->where('id', $id)->update([
                'sale_ids' => json_encode($sales->pluck('id')->values()), 'total' => round((float) $sales->sum('total'), 2), 'updated_at' => now(),
            ]);

            return ['merged' => DB::table('partner_merged_receipts')->find($id), 'sales' => $sales];
        });
    }

    public function findMerged(PartnerAccount $partner, string $key): object
    {
        $m = DB::table('partner_merged_receipts')->where('partner_account_id', $partner->id)
            ->where(fn ($q) => ctype_digit($key) ? $q->where('id', (int) $key)->orWhere('number', $key) : $q->where('number', strtoupper(trim($key))))
            ->first();
        abort_if($m === null, 404, 'ما لقينا إيصال مجمّع بهذا الرقم.');

        return $m;
    }

    public function returnDeadline(PartnerAccount $partner, object $m): Carbon
    {
        return Carbon::parse($m->created_at)->addMinutes(max(0, (int) ($partner->merged_return_minutes ?? 20)));
    }

    public function mergedPayload(PartnerAccount $partner, object $m, bool $withReturnable = true): array
    {
        $sales = PartnerSale::query()->with('items')->whereIn('id', json_decode((string) $m->sale_ids, true) ?: [])->orderBy('id')->get();
        $deadline = $this->returnDeadline($partner, $m);
        $url = $this->mergedUrl($m);

        return [
            'id' => $m->id, 'number' => $m->number, 'total' => (float) $m->total, 'payment_method' => $m->payment_method,
            'cashier_name' => $m->cashier_name, 'customer_name' => $m->customer_name, 'has_customer_phone' => ! empty($m->customer_phone),
            'created_at' => Carbon::parse($m->created_at)->toIso8601String(),
            'return_minutes' => (int) ($partner->merged_return_minutes ?? 20),
            'return_until' => $deadline->toIso8601String(), 'can_return' => now()->lessThanOrEqualTo($deadline),
            'public_url' => $url, 'pdf_url' => $url.'/pdf',
            'note' => 'إيصال مجمّع للعميل وليس فاتورة ضريبية. الفواتير الرسمية لكل أسرة مذكورة فيه.',
            // What the customer sees: every product in one list, one total.
            'lines' => $sales->flatMap(fn ($s) => $s->items->map(fn ($i) => ['name' => $i->name, 'qty' => (int) $i->qty,
                'unit_price' => (float) $i->unit_price, 'line_total' => (float) $i->line_total]))->values(),
            'vat' => round((float) $sales->sum(fn ($s) => (float) $s->vat), 2),
            'invoices' => $sales->map(fn ($s) => $this->trade->salePayload($s) + ($withReturnable ? ['returnable' => $this->returns->returnable($s)] : []))->values(),
        ];
    }

    /** @return array<int, \App\Models\PartnerReturn> */
    public function returnMerged(PartnerAccount $partner, object $m, array $lines, string $reason, string $refundMethod, ?string $key, array $actor, ?string $ip): array
    {
        abort_unless(now()->lessThanOrEqualTo($this->returnDeadline($partner, $m)), 422,
            'انتهت مهلة الاسترجاع بالإيصال المجمّع ('.(int) ($partner->merged_return_minutes ?? 20).' دقيقة من البيع).');
        $saleIds = json_decode((string) $m->sale_ids, true) ?: [];
        $itemSale = DB::table('partner_sale_items')->whereIn('partner_sale_id', $saleIds)->pluck('partner_sale_id', 'id');
        $bySale = [];
        foreach ($lines as $l) {
            $sid = $itemSale[(int) $l['sale_item_id']] ?? null;
            abort_if($sid === null, 422, 'منتج مو من هذا الإيصال.');
            $bySale[$sid][] = $l;
        }

        return DB::transaction(function () use ($partner, $bySale, $reason, $refundMethod, $key, $actor, $ip): array {
            $out = [];
            foreach ($bySale as $sid => $saleLines) {
                // One credit note per family invoice: the official documents stay one per family.
                $out[] = $this->returns->create($partner, (int) $sid, $saleLines, $reason, $refundMethod, $key ? mb_substr($key.'-'.$sid, 0, 64) : null, $actor, $ip);
            }

            return $out;
        });
    }

    public function mergedHtml(object $m, bool $pdf): string
    {
        $partner = PartnerAccount::query()->findOrFail($m->partner_account_id);

        return view('receipts.merged', [
            'm' => $m, 'p' => PartnerAgencyInvoiceService::settings($partner), 'invoices' => $this->invoices, 'pdf' => $pdf,
            'sales' => PartnerSale::query()->with('items')->whereIn('id', json_decode((string) $m->sale_ids, true) ?: [])->orderBy('id')->get(),
            'url' => $this->mergedUrl($m), 'at' => Carbon::parse($m->created_at)->timezone('Asia/Riyadh'),
            'qr' => $pdf ? null : app(\App\Services\App\StoreTaxService::class)->qrSvg($this->mergedUrl($m), 190),
        ])->render();
    }

    public function mergedPdf(object $m): string
    {
        $count = count(json_decode((string) $m->sale_ids, true) ?: []);
        $items = (int) DB::table('partner_sale_items')->whereIn('partner_sale_id', json_decode((string) $m->sale_ids, true) ?: [])->count();
        $temp = storage_path('app/private/agency-invoice-mpdf');
        \Illuminate\Support\Facades\File::ensureDirectoryExists($temp);
        $pdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => [80, 140 + 14 * $count + 6 * $items], 'tempDir' => $temp, 'autoScriptToLang' => true,
            'autoLangToFont' => true, 'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 4, 'margin_bottom' => 4]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('إيصال مجمّع '.$m->number);
        $pdf->WriteHTML($this->mergedHtml($m, true));

        return $pdf->Output('', 'S');
    }

    // ------------------------------------------------------------------ company invoice

    /**
     * One tax invoice from the partner (its name and VAT number) to a company, for goods of several families.
     *
     * @param array $buyer customer_name (required), customer_vat_number, customer_phone, customer_street, ... (national address)
     * @return array{receipt: SaleReceipt, sales: \Illuminate\Support\Collection}
     */
    public function sellCompany(PartnerAccount $partner, Store $store, array $lines, string $method, ?User $cashier, ?string $cashierName, array $buyer, array $actor): array
    {
        abort_unless(! empty($store->vat_number), 422, 'فاتورة الشركة تحتاج رقمك الضريبي: أضفه في بيانات المتجر الضريبية أول.');
        $groups = $this->groupByFamily($partner, $lines);
        $products = PartnerFamilyProduct::query()->whereIn('id', collect($lines)->pluck('product_id'))->get()->keyBy('id');
        $families = PartnerFamily::query()->whereIn('id', array_keys($groups))->get()->keyBy('id');

        return DB::transaction(function () use ($partner, $store, $groups, $products, $families, $method, $cashier, $cashierName, $buyer, $actor): array {
            $sales = collect();
            $items = [];
            foreach ($groups as $fid => $familyLines) {
                // The family supplied the partner: the partner is the buyer on the family's invoice.
                $sales->push($this->trade->sell($partner, $fid, $familyLines, $method, $cashier, $cashierName, [
                    'sale_kind' => 'supply_to_partner', 'customer_name' => $partner->legal_name, 'customer_vat_number' => $store->vat_number,
                ]));
                foreach ($familyLines as $l) {
                    $p = $products[$l['product_id']];
                    $items[] = ['name' => mb_substr($p->name.' — '.$families[$fid]->store_name, 0, 120), 'unit_price' => (float) $p->price, 'quantity' => (int) $l['qty']];
                }
            }
            $receipt = app(SaleReceiptService::class)->issueQuickSale($store, $items, $method, 'pos', $buyer['customer_phone'] ?? null, 0, $actor, [
                'vat' => true,
                'customer_name' => $buyer['customer_name'] ?? null,
                'customer_vat_number' => $buyer['customer_vat_number'] ?? null,
                'customer_street' => $buyer['customer_street'] ?? null,
                'customer_building' => $buyer['customer_building'] ?? null,
                'customer_district' => $buyer['customer_district'] ?? null,
                'customer_city' => $buyer['customer_city'] ?? null,
                'customer_postal' => $buyer['customer_postal'] ?? null,
            ]);
            PartnerSale::query()->whereIn('id', $sales->pluck('id'))->update(['resale_receipt_id' => $receipt->id]);

            return ['receipt' => $receipt, 'sales' => $sales];
        });
    }
}
