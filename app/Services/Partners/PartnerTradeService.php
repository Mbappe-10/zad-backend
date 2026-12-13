<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerAgencySignature;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSale;
use App\Models\PartnerSaleItem;
use App\Models\PartnerSupplyItem;
use App\Models\PartnerSupplyRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A family's products at its partner, supply into the partner's stock, and agency sales.
 *
 * Rules: every product belongs to one family; only stock the partner accepted can be sold;
 * one invoice holds one family only (the family is the seller, the partner its agent under
 * the family's signed agency contract); VAT and the ZATCA QR only when the family has a VAT number.
 */
class PartnerTradeService
{
    public function __construct(private readonly PartnerFamilyService $families) {}

    /* ---------------------------------------------------------------- products */

    public function saveProduct(PartnerFamily $family, array $data, ?UploadedFile $image, string $by, ?PartnerFamilyProduct $product = null): PartnerFamilyProduct
    {
        $values = collect($data)->only(['name', 'description', 'price', 'is_active', 'commission_rate'])
            ->map(fn ($v) => is_string($v) ? trim($v) : $v)->all();
        if ($image) {
            $values['image'] = $this->dataUrl($image);
        }
        if ($product) {
            $product->update($values);

            return $product;
        }

        return PartnerFamilyProduct::query()->create($values + [
            'partner_account_id' => $family->partner_account_id,
            'partner_family_id' => $family->id,
            'created_by' => $by,
            'stock' => 0,
        ]);
    }

    public function dataUrl(UploadedFile $file): string
    {
        $mime = $file->getMimeType();
        abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) && @getimagesize($file->getRealPath()), 422, 'الملف مو صورة صالحة.');

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file->getRealPath()));
    }

    public function productPayload(PartnerFamilyProduct $p, bool $withImage = true): array
    {
        return [
            'id' => $p->id, 'family_id' => $p->partner_family_id, 'name' => $p->name, 'description' => $p->description,
            'price' => (float) $p->price, 'stock' => (int) $p->stock, 'is_active' => (bool) $p->is_active,
            'commission_rate' => $p->commission_rate !== null ? (float) $p->commission_rate : null,
            'created_by' => $p->created_by,
        ] + ($withImage ? ['image' => $p->image] : []);
    }

    /* ---------------------------------------------------------------- supply */

    /** «إلغاء العمليات غير المكتملة»: the family withdraws a supply request the partner has not received yet. */
    public function cancelSupply(PartnerFamily $family, int $id): void
    {
        $request = PartnerSupplyRequest::query()->whereKey($id)->where('partner_family_id', $family->id)->firstOrFail();
        abort_unless($request->status === 'pending', 409, 'ما ينلغي توريد استلمه '.PartnerFamilyService::displayName($family->partner_account_id).' أو رفضه.');
        $request->update(['status' => 'cancelled']);
    }

    /** @param array<int, array{product_id:int, qty:int, expires_on?:string|null}> $items */
    public function requestSupply(PartnerFamily $family, array $items, ?string $note): PartnerSupplyRequest
    {
        abort_unless($family->status === 'active', 403, 'التوريد يتفعّل بعد ما يوافق '.PartnerFamilyService::displayName($family->partner_account_id).' على حسابك.');
        $ids = collect($items)->pluck('product_id')->unique();
        $products = PartnerFamilyProduct::query()->whereIn('id', $ids)->where('partner_family_id', $family->id)->pluck('id');
        if ($products->count() !== $ids->count()) {
            throw ValidationException::withMessages(['items' => ['فيه منتج مو من منتجاتك.']]);
        }

        return DB::transaction(function () use ($family, $items, $note): PartnerSupplyRequest {
            // Lock the partner row so two requests never get the same number (no FOR UPDATE on aggregates).
            PartnerAccount::query()->whereKey($family->partner_account_id)->lockForUpdate()->first();
            $count = PartnerSupplyRequest::query()->where('partner_account_id', $family->partner_account_id)->count();
            $request = PartnerSupplyRequest::query()->create([
                'partner_account_id' => $family->partner_account_id,
                'partner_family_id' => $family->id,
                'number' => sprintf('SUP-%d-%05d', $family->partner_account_id, $count + 1),
                'status' => 'pending',
                'note' => $note ? trim($note) : null,
            ]);
            foreach ($items as $item) {
                PartnerSupplyItem::query()->create([
                    'partner_supply_request_id' => $request->id,
                    'partner_family_product_id' => (int) $item['product_id'],
                    'qty_sent' => (int) $item['qty'],
                    'expires_on' => $item['expires_on'] ?? null,
                ]);
            }
            $this->notifyPartnerOfSupply($family, $request);

            return $request;
        });
    }

    /**
     * The stock keeper's decision per item: accepted + rejected = sent, a reason for any rejected.
     * Accepted quantities go into stock at once, tied to the family.
     *
     * @param array<int, array{id:int, accepted:int, rejected:int, reason?:string|null}> $decisions
     */
    public function receive(PartnerAccount $partner, int $requestId, array $decisions, int $actorId): PartnerSupplyRequest
    {
        return DB::transaction(function () use ($partner, $requestId, $decisions, $actorId): PartnerSupplyRequest {
            $request = PartnerSupplyRequest::query()->whereKey($requestId)->where('partner_account_id', $partner->id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($request->status === 'pending', 409, 'هذا التوريد مستلم من قبل.');
            $items = $request->items()->get()->keyBy('id');
            $given = collect($decisions)->keyBy('id');
            if ($given->keys()->sort()->values()->all() !== $items->keys()->sort()->values()->all()) {
                throw ValidationException::withMessages(['items' => ['حدّد المقبول والمرفوض لكل منتج في التوريد.']]);
            }
            foreach ($items as $id => $item) {
                $d = $given[$id];
                $accepted = (int) $d['accepted'];
                $rejected = (int) $d['rejected'];
                if ($accepted < 0 || $rejected < 0 || $accepted + $rejected !== (int) $item->qty_sent) {
                    throw ValidationException::withMessages(['items' => ['المقبول + المرفوض لازم يساوي الكمية المرسلة.']]);
                }
                if ($rejected > 0 && blank($d['reason'] ?? null)) {
                    throw ValidationException::withMessages(['items' => ['اكتب سبب الرفض، يوصل للأسرة.']]);
                }
                $item->update([
                    'qty_accepted' => $accepted, 'qty_rejected' => $rejected,
                    'reject_reason' => $rejected > 0 ? trim((string) $d['reason']) : null,
                ]);
                if ($accepted > 0) {
                    PartnerFamilyProduct::query()->whereKey($item->partner_family_product_id)->first()?->increment('stock', $accepted);
                }
            }
            $request->update(['status' => 'received', 'received_at' => now(), 'received_by' => $actorId]);
            $ok = (int) $request->items()->sum('qty_accepted');
            $bad = (int) $request->items()->sum('qty_rejected');
            app(PartnerFamilyNotifier::class)->send($request->partner_family_id, 'supply_received', "تم استلام التوريد {$request->number}",
                "انقبل {$ok}".($bad > 0 ? " وانرد {$bad}. افتحي «التوريد» تشوفين السبب." : '. كله دخل المخزون.'));
            $this->families->audit($partner, PartnerFamily::query()->find($request->partner_family_id), 'partner', $actorId,
                'supply_received', ['number' => [null, $request->number]], null, null);

            return $request;
        });
    }

    /** The partner's stock keeper hears about a new supply at once (in-app notification to the partner's users). */
    private function notifyPartnerOfSupply(PartnerFamily $family, PartnerSupplyRequest $request): void
    {
        try {
            $pf = PartnerAccount::query()->whereKey($family->partner_account_id)->value('productive_family_id');
            $users = \App\Models\AppProfile::query()->where('productive_family_id', $pf)->pluck('user_id');
            $items = $request->items()->get();
            $names = PartnerFamilyProduct::query()->whereIn('id', $items->pluck('partner_family_product_id'))->pluck('name', 'id');
            $lines = $items->map(fn ($i) => "{$i->qty_sent} × ".($names[$i->partner_family_product_id] ?? ''))->implode('، ');
            foreach ($users as $userId) {
                DB::table('in_app_notifications')->insertOrIgnore([
                    'user_id' => $userId, 'type' => 'transactional', 'locale' => 'ar',
                    'title' => 'توريد جديد من '.$family->store_name, 'body' => mb_substr($lines.' • راجعه واعتمده من «استلام التوريد».', 0, 1000),
                    'data' => json_encode(['partner_supply_request_id' => $request->id, 'open' => 'partner_supply'], JSON_UNESCAPED_UNICODE),
                    'idempotency_key' => hash('sha256', 'partner-supply|'.$request->id.'|'.$userId),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            report($e); // a notice never blocks the supply itself
        }
    }

    public function rejectSupply(PartnerAccount $partner, int $requestId, string $reason, int $actorId): PartnerSupplyRequest
    {
        $request = PartnerSupplyRequest::query()->whereKey($requestId)->where('partner_account_id', $partner->id)->firstOrFail();
        abort_unless($request->status === 'pending', 409, 'هذا التوريد مستلم من قبل.');
        $request->update(['status' => 'rejected', 'reject_reason' => trim($reason), 'received_at' => now(), 'received_by' => $actorId]);
        $request->items()->update(['qty_accepted' => 0, 'qty_rejected' => DB::raw('qty_sent'), 'reject_reason' => trim($reason)]);
        app(PartnerFamilyNotifier::class)->send($request->partner_family_id, 'supply_rejected', "التوريد {$request->number} مرفوض", trim($reason));

        return $request;
    }

    public function supplyPayload(PartnerSupplyRequest $r): array
    {
        $products = PartnerFamilyProduct::query()->whereIn('id', $r->items->pluck('partner_family_product_id'))->get()->keyBy('id');
        $family = PartnerFamily::query()->find($r->partner_family_id);

        return [
            'id' => $r->id, 'number' => $r->number, 'status' => $r->status, 'note' => $r->note,
            'reject_reason' => $r->reject_reason, 'created_at' => $r->created_at?->toIso8601String(),
            'received_at' => $r->received_at?->toIso8601String(),
            'family' => $family ? ['id' => $family->id, 'store_name' => $family->store_name] : null,
            'items' => $r->items->map(fn (PartnerSupplyItem $i) => [
                'id' => $i->id, 'product_id' => $i->partner_family_product_id,
                'name' => $products[$i->partner_family_product_id]->name ?? '—',
                'image' => $products[$i->partner_family_product_id]->image ?? null,
                'qty_sent' => (int) $i->qty_sent, 'qty_accepted' => $i->qty_accepted, 'qty_rejected' => $i->qty_rejected,
                'reject_reason' => $i->reject_reason, 'expires_on' => $i->expires_on?->toDateString(),
            ])->values(),
        ];
    }

    /* ---------------------------------------------------------------- sales */

    /** The family's current signed agency contract, or null. Sales need it. */
    public function contractFor(PartnerFamily $family): ?PartnerAgencySignature
    {
        $template = app(PartnerAgencyService::class)->published($family->partner_account_id);

        return $template ? PartnerAgencySignature::query()->where('partner_family_id', $family->id)
            ->where('partner_agency_template_id', $template->id)->where('status', 'signed')->first() : null;
    }

    /**
     * One invoice = one family. Every line must be a product of that family with enough accepted stock.
     *
     * @param array<int, array{product_id:int, qty:int}> $lines
     */
    /**
     * @param array $extra customer_phone, customer_name, customer_vat_number, sale_kind, merged_receipt_id (frozen on the invoice)
     */
    public function sell(PartnerAccount $partner, int $familyId, array $lines, string $method, ?\App\Models\User $cashier, ?string $cashierName = null, array $extra = []): PartnerSale
    {
        $family = PartnerFamily::query()->whereKey($familyId)->where('partner_account_id', $partner->id)->firstOrFail();
        abort_unless($family->status === 'active', 409, 'الأسرة مو فعّالة، ما يصير البيع باسمها.');
        $contract = $this->contractFor($family);
        abort_unless($contract !== null, 409, 'الأسرة ما وقّعت عقد الوكالة الحالي. البيع باسمها يتفعّل بعد توقيعها.');

        $sale = DB::transaction(function () use ($partner, $family, $lines, $method, $cashier, $cashierName, $contract, $extra): PartnerSale {
            // One sale at a time per partner keeps invoice numbers gapless and unique.
            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $ids = collect($lines)->pluck('product_id')->unique()->values();
            $products = PartnerFamilyProduct::query()->whereIn('id', $ids)->where('partner_account_id', $partner->id)
                ->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== $ids->count()) {
                throw ValidationException::withMessages(['items' => ['منتج غير موجود.']]);
            }
            if ($products->contains(fn ($p) => $p->partner_family_id !== $family->id)) {
                throw ValidationException::withMessages(['items' => ['الفاتورة لأسرة وحدة بس. أنهِ فاتورة هذي الأسرة، وابدأ فاتورة جديدة للأسرة الثانية.']]);
            }
            $qty = collect($lines)->groupBy('product_id')->map(fn ($g) => (int) $g->sum('qty'));
            $stock = app(PartnerStockService::class);
            $default = (float) ($partner->families_commission_rate ?? 20);
            $rows = [];
            foreach ($qty as $id => $q) {
                $p = $products[$id];
                abort_if(! $p->is_active, 409, "«{$p->name}» موقوف.");
                // Online orders hold their units, and expired units never sell (FEFO).
                $sellable = $stock->sellable($p);
                if ($q < 1 || $q > $sellable) {
                    $expired = $stock->expiredOnShelf($p);
                    abort(409, "المتاح للبيع من «{$p->name}» {$sellable} بس"
                        .($expired > 0 ? " ({$expired} منتهية الصلاحية)" : '')
                        .((int) $p->reserved > 0 ? " ({$p->reserved} محجوزة لطلبات أونلاين)" : '').'.');
                }
                $rows[] = ['product' => $p, 'qty' => $q, 'unit_price' => (float) $p->price,
                    'rate' => $p->commission_rate !== null ? (float) $p->commission_rate : $default, 'zad_rate' => 0.0];
            }

            return $this->issue($partner, $family, $contract->contract_number, $family->tax_status === 'registered' ? $family->vat_number : null, $rows,
                ['payment_method' => $method, 'cashier_name' => $cashierName ?? $cashier?->name, 'cashier_user_id' => $cashier?->id,
                    'channel' => 'pos'] + $extra, true);
        });
        app(PartnerFamilyNotifier::class)->send($family, 'sale', 'انباع لك: '.$sale->items->map(fn ($i) => "{$i->qty} × {$i->name}")->implode('، '),
            'بقيمة '.number_format((float) $sale->total, 2).' ر.س • فاتورة '.$sale->invoice_number);
        foreach ($sale->items as $i) {
            if ($i->partner_family_product_id && ($p = PartnerFamilyProduct::query()->find($i->partner_family_product_id))) {
                app(PartnerOnlineCatalogService::class)->sync($p);
            }
        }

        return $sale;
    }

    /**
     * Builds one agency invoice for one family (cashier or online). Must run inside a transaction that holds
     * the partner row lock. $rows: product, qty, unit_price, rate (partner share %), zad_rate (ZAD Sync % owed
     * by the partner, 0 at the cashier). Everything is frozen on the invoice lines.
     *
     * @param array<int, array{product: PartnerFamilyProduct, qty: int, unit_price: float, rate: float, zad_rate: float}> $rows
     */
    public function issue(PartnerAccount $partner, PartnerFamily $family, string $contractNumber, ?string $vatNumber,
        array $rows, array $meta, bool $deductStock): PartnerSale
    {
        $total = round(array_sum(array_map(fn ($r) => round($r['unit_price'] * $r['qty'], 2), $rows)), 2);
        // Prices are what the customer pays. With a VAT number (as frozen) the 15% is inside them.
        $vat = $vatNumber ? round($total * 15 / 115, 2) : 0.0;
        $seq = (int) PartnerSale::query()->where('partner_account_id', $partner->id)->max('sequence') + 1;
        $brand = $this->families->brand($partner);
        $sale = PartnerSale::query()->create([
            'partner_account_id' => $partner->id,
            'partner_family_id' => $family->id,
            'sequence' => $seq,
            'invoice_number' => sprintf('AGI-%d-%06d', $partner->id, $seq),
            'contract_number' => $contractNumber,
            'seller' => [
                'owner_name' => $family->owner_name, 'store_name' => $family->store_name,
                'fl_number' => $family->fl_number, 'vat_number' => $vatNumber,
            ],
            'agent' => [
                'name' => $brand['name'], 'legal_name' => $partner->legal_name,
                'unified_number' => $partner->unified_number, 'logo' => $brand['logo'],
            ],
            'subtotal' => round($total - $vat, 2),
            'vat' => $vat,
            'total' => $total,
            'payment_method' => $meta['payment_method'],
            'cashier_name' => $meta['cashier_name'] ?? null,
            'cashier_user_id' => $meta['cashier_user_id'] ?? null,
            'channel' => $meta['channel'] ?? 'pos',
            'order_id' => $meta['order_id'] ?? null,
            'payment_reference' => $meta['payment_reference'] ?? null,
        ] + $this->customerFields($meta));
        foreach ($rows as $r) {
            $p = $r['product'];
            $lineH = (int) round($r['unit_price'] * $r['qty'] * 100);
            $commH = (int) round($lineH * $r['rate'] / 100);
            // ZAD Sync's share comes out of the PARTNER's commission, never out of the family's due.
            $zadH = (int) round($lineH * $r['zad_rate'] / 100);
            PartnerSaleItem::query()->create([
                'partner_sale_id' => $sale->id, 'partner_family_product_id' => $p->id, 'name' => $p->name,
                'qty' => $r['qty'], 'unit_price' => $r['unit_price'], 'line_total' => $lineH / 100,
                'commission_rate' => $r['rate'], 'commission_amount' => $commH / 100, 'family_amount' => ($lineH - $commH) / 100,
                'zad_rate' => $r['zad_rate'], 'zad_commission' => $zadH / 100,
            ]);
            if ($deductStock) {
                $p->decrement('stock', $r['qty']);
            }
        }
        if ($vatNumber) {
            $sale->update(['qr' => $this->zatcaQr($family->store_name, $vatNumber, $sale->created_at, $total, $vat)]);
        }

        return $sale->fresh('items');
    }

    /** The buyer and how the invoice was sold, when those columns exist (they are added by a later migration). */
    private function customerFields(array $meta): array
    {
        static $ready = null;
        $ready ??= \Illuminate\Support\Facades\Schema::hasColumn('partner_sales', 'sale_kind');
        if (! $ready) {
            return [];
        }
        $text = fn ($v, int $max) => ($v = trim((string) $v)) === '' ? null : mb_substr($v, 0, $max);

        return [
            'customer_phone' => \App\Services\App\CashierGrowthService::normalizePhone($meta['customer_phone'] ?? null),
            'customer_name' => $text($meta['customer_name'] ?? null, 120),
            'customer_vat_number' => $text($meta['customer_vat_number'] ?? null, 15),
            'sale_kind' => in_array($meta['sale_kind'] ?? 'agency', ['agency', 'supply_to_partner'], true) ? ($meta['sale_kind'] ?? 'agency') : 'agency',
            'merged_receipt_id' => $meta['merged_receipt_id'] ?? null,
            'resale_receipt_id' => $meta['resale_receipt_id'] ?? null,
        ];
    }

    /** ZATCA simplified invoice QR (TLV, base64): seller, VAT number, time, total, VAT. */
    public function zatcaQr(string $seller, string $vatNumber, $at, float $total, float $vat): string
    {
        $fields = [
            1 => $seller,
            2 => $vatNumber,
            3 => \Illuminate\Support\Carbon::parse($at)->utc()->format('Y-m-d\TH:i:s\Z'),
            4 => number_format($total, 2, '.', ''),
            5 => number_format($vat, 2, '.', ''),
        ];
        $tlv = '';
        foreach ($fields as $tag => $value) {
            $value = mb_strcut($value, 0, 255, 'UTF-8');
            $tlv .= chr($tag).chr(strlen($value)).$value;
        }

        return base64_encode($tlv);
    }

    public function salePayload(PartnerSale $s): array
    {
        return [
            'id' => $s->id, 'invoice_number' => $s->invoice_number, 'contract_number' => $s->contract_number,
            'family_id' => $s->partner_family_id, 'seller' => $s->seller, 'agent' => $s->agent,
            'subtotal' => (float) $s->subtotal, 'vat' => (float) $s->vat, 'total' => (float) $s->total,
            'payment_method' => $s->payment_method, 'cashier_name' => $s->cashier_name, 'qr' => $s->qr,
            // The customer's copy: a public page and its 80 mm PDF (also shown as a QR on the menu screen).
            'public_url' => $s->public_token ? app(PartnerAgencyInvoiceService::class)->publicUrl($s) : null,
            'pdf_url' => $s->public_token ? app(PartnerAgencyInvoiceService::class)->publicUrl($s).'/pdf' : null,
            'order_summary_url' => $s->public_token && $s->order_id ? app(PartnerAgencyInvoiceService::class)->publicUrl($s).'/order' : null,
            // The partner's invoice settings (CR, thanks line, refund policy) for the on-screen copy.
            'invoice' => \Illuminate\Support\Arr::except(PartnerAgencyInvoiceService::settings(\App\Models\PartnerAccount::query()->findOrFail($s->partner_account_id)), ['logo']),
            // Credit notes on this invoice (the invoice itself never changes).
            'returns' => \App\Models\PartnerReturn::query()->where('partner_sale_id', $s->id)->orderBy('id')->get(['id', 'number', 'total', 'created_at'])
                ->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'total' => (float) $r->total, 'at' => $r->created_at?->toIso8601String()])->values(),
            'created_at' => $s->created_at?->toIso8601String(),
            'customer_name' => $s->customer_name ?? null, 'customer_vat_number' => $s->customer_vat_number ?? null,
            'has_customer_phone' => ! empty($s->customer_phone ?? null),
            'sale_kind' => $s->sale_kind ?? 'agency', 'merged_receipt_id' => $s->merged_receipt_id ?? null,
            'items' => $s->items->map(fn (PartnerSaleItem $i) => [
                'name' => $i->name, 'qty' => (int) $i->qty, 'unit_price' => (float) $i->unit_price, 'line_total' => (float) $i->line_total,
                'commission_rate' => (float) $i->commission_rate, 'commission_amount' => (float) $i->commission_amount,
                'family_amount' => (float) $i->family_amount, 'settled' => $i->partner_settlement_id !== null,
            ])->values(),
        ];
    }
}
