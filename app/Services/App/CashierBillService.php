<?php

namespace App\Services\App;

use App\Models\Store;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «فواتير المشتريات والمصروفات» — supplier invoices and expense receipts photographed at the shop.
 *
 * The ZATCA QR on a supplier invoice carries the seller, its VAT number, the time, the total and the VAT
 * (tags 1–5, base64 TLV). The app reads it and fills the form; the server reads it again and checks the
 * amounts. Anything an employee records waits for the owner, and only approved bills count. Warnings are
 * raised for duplicates, the same invoice used by another shop, old invoices and amounts that do not
 * match the QR. Bills are never deleted: a wrong one is rejected and stays on record.
 */
class CashierBillService
{
    public const TZ = 'Asia/Riyadh';

    public const PURCHASE_CATEGORIES = [
        'raw' => 'مواد خام ومكونات', 'goods' => 'بضاعة للبيع', 'packaging' => 'تغليف ومستلزمات', 'equipment' => 'معدات وأجهزة',
        'cleaning' => 'منظفات', 'other_purchase' => 'مشتريات أخرى',
    ];

    public const EXPENSE_CATEGORIES = [
        'rent' => 'إيجار', 'salaries' => 'رواتب', 'utilities' => 'كهرباء وماء ونت', 'maintenance' => 'صيانة', 'marketing' => 'تسويق',
        'transport' => 'نقل وتوصيل', 'government' => 'رسوم حكومية', 'other' => 'مصروفات أخرى',
    ];

    public const METHODS = ['cash' => 'نقداً', 'card' => 'بطاقة/مدى', 'transfer' => 'تحويل بنكي'];

    /** An invoice older than this when photographed is flagged for the owner. */
    public const OLD_DAYS = 90;

    public const FLAGS = [
        'duplicate' => 'مسجلة قبل في هذا المحل',
        'other_store' => 'نفس الفاتورة مسجلة في محل ثاني',
        'old' => 'تاريخ الفاتورة أقدم من 90 يوم',
        'mismatch' => 'المبلغ أو الضريبة ما يطابق باركود الفاتورة',
        'no_vat' => 'بدون رقم ضريبي صحيح للمورد — لا تدخل في ضريبة المشتريات',
        'no_qr' => 'بدون باركود — أُدخلت يدوياً',
        'gallery' => 'مرفوعة من الصور، مو مصوّرة بالكاميرا',
    ];

    public function ready(): bool
    {
        return Schema::hasTable('cashier_bills');
    }

    public function allowGallery(Store $store): bool
    {
        return Schema::hasColumn('stores', 'bills_allow_gallery') && (bool) $store->bills_allow_gallery;
    }

    /** A Saudi VAT number: 15 digits, starting and ending with 3. */
    public static function validVat(?string $vat): bool
    {
        return is_string($vat) && preg_match('/^3\d{13}3$/', $vat) === 1;
    }

    /**
     * Reads a ZATCA invoice QR (base64 TLV). Returns null when it is not one.
     *
     * @return array{seller: string, vat_number: string, time: string, total: float, vat: float}|null
     */
    public static function readQr(?string $qr): ?array
    {
        $raw = is_string($qr) ? base64_decode(trim($qr), true) : false;
        if ($raw === false || strlen($raw) < 10) {
            return null;
        }
        $tags = [];
        $i = 0;
        $n = strlen($raw);
        while ($i + 2 <= $n) {
            $tag = ord($raw[$i]);
            $len = ord($raw[$i + 1]);
            if ($i + 2 + $len > $n) {
                break;
            }
            $tags[$tag] = substr($raw, $i + 2, $len);
            $i += 2 + $len;
        }
        foreach ([1, 2, 3, 4, 5] as $t) {
            if (! isset($tags[$t])) {
                return null;
            }
        }
        if (! is_numeric($tags[4]) || ! is_numeric($tags[5])) {
            return null;
        }

        return ['seller' => trim($tags[1]), 'vat_number' => trim($tags[2]), 'time' => trim($tags[3]),
            'total' => round((float) $tags[4], 2), 'vat' => round((float) $tags[5], 2)];
    }

    private function disk(): string
    {
        return trim((string) config('filesystems.disks.r2_contracts.bucket')) !== '' && trim((string) config('filesystems.disks.r2_contracts.endpoint')) !== ''
            ? 'r2_contracts' : 'local';
    }

    /** @param array<string, mixed> $d validated input */
    public function record(Store $store, CashierContext $ctx, array $d, UploadedFile $photo, string $actor): array
    {
        $via = ($d['via'] ?? 'camera') === 'gallery' ? 'gallery' : 'camera';
        if ($via === 'gallery' && ! $ctx->isOwner() && ! $this->allowGallery($store)) {
            throw ValidationException::withMessages(['photo' => 'صوّر الفاتورة بالكاميرا. الرفع من الصور مقفل من صاحب المحل.']);
        }
        $qr = isset($d['qr']) && is_string($d['qr']) && trim($d['qr']) !== '' ? trim($d['qr']) : null;
        $read = self::readQr($qr);
        $total = round((float) $d['total'], 2);
        $vat = round((float) ($d['vat_amount'] ?? 0), 2);
        if ($vat > $total) {
            throw ValidationException::withMessages(['vat_amount' => 'الضريبة أكبر من إجمالي الفاتورة.']);
        }
        $at = Carbon::parse((string) $d['invoice_at'], self::TZ);
        if ($read) {
            // The QR is the source of truth for the supplier; its time is used when it parses.
            $d['supplier_name'] = ($d['supplier_name'] ?? '') !== '' ? $d['supplier_name'] : $read['seller'];
            $d['supplier_vat'] = ($d['supplier_vat'] ?? '') !== '' ? $d['supplier_vat'] : $read['vat_number'];
            try {
                $at = Carbon::parse($read['time'])->timezone(self::TZ);
            } catch (\Throwable) {
            }
        }
        if ($at->greaterThan(now(self::TZ)->addDay())) {
            throw ValidationException::withMessages(['invoice_at' => 'تاريخ الفاتورة في المستقبل.']);
        }
        $supplierVat = preg_replace('/\D+/', '', (string) ($d['supplier_vat'] ?? '')) ?: null;
        $hash = $qr ? hash('sha256', $qr) : null;

        $flags = [];
        if ($qr === null || $read === null) {
            $flags[] = 'no_qr';
        }
        if ($read && (abs($read['total'] - $total) > 0.01 || abs($read['vat'] - $vat) > 0.01 || ($supplierVat && $read['vat_number'] !== $supplierVat))) {
            $flags[] = 'mismatch';
        }
        if ($d['kind'] === 'purchase' && ! self::validVat($supplierVat)) {
            $flags[] = 'no_vat';
        }
        if ($at->lessThan(now(self::TZ)->subDays(self::OLD_DAYS))) {
            $flags[] = 'old';
        }
        $same = DB::table('cashier_bills')->where('status', '!=', 'rejected')
            ->where(function ($q) use ($hash, $supplierVat, $at, $total): void {
                if ($hash) {
                    $q->where('qr_hash', $hash);
                }
                if ($supplierVat) {
                    $q->orWhere(fn ($w) => $w->where('supplier_vat', $supplierVat)->where('invoice_at', $at->copy()->utc())->where('total', $total));
                }
            });
        if ($hash || $supplierVat) {
            $stores = (clone $same)->pluck('store_id')->unique();
            if ($stores->contains($store->id)) {
                $flags[] = 'duplicate';
            }
            if ($stores->contains(fn ($id) => (int) $id !== (int) $store->id)) {
                $flags[] = 'other_store';
            }
        }
        if ($via === 'gallery') {
            $flags[] = 'gallery';
        }

        $disk = $this->disk();
        $ext = strtolower($photo->getClientOriginalExtension() ?: 'jpg');
        $ext = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) ? $ext : 'jpg';
        $path = 'bills/store-'.$store->id.'/'.now(self::TZ)->format('Y/m').'/'.Str::uuid().'.'.$ext;
        $bytes = (string) file_get_contents($photo->getRealPath());
        Storage::disk($disk)->put($path, $bytes);

        $id = DB::table('cashier_bills')->insertGetId([
            'store_id' => $store->id, 'kind' => $d['kind'], 'category' => $d['category'],
            'supplier_name' => mb_substr((string) ($d['supplier_name'] ?? ''), 0, 150) ?: null, 'supplier_vat' => $supplierVat,
            'invoice_number' => ($d['invoice_number'] ?? '') !== '' ? mb_substr((string) $d['invoice_number'], 0, 60) : null,
            'invoice_at' => $at->copy()->utc(), 'total' => $total, 'vat_amount' => $vat, 'method' => $d['method'] ?? 'cash',
            'note' => ($d['note'] ?? '') !== '' ? mb_substr((string) $d['note'], 0, 200) : null,
            'qr' => $qr, 'qr_hash' => $hash, 'qr_read' => $read !== null, 'photo_disk' => $disk, 'photo_path' => $path,
            'photo_sha256' => hash('sha256', $bytes), 'captured_via' => $via, 'created_by_staff_id' => $ctx->staff?->id,
            'created_by_name' => mb_substr($actor, 0, 80), 'device_id' => $ctx->device?->id,
            'flags' => json_encode(array_values(array_unique($flags))),
            // The owner's own bills count right away; an employee's wait for the owner.
            'status' => $ctx->isOwner() ? 'approved' : 'pending',
            'decided_by_name' => $ctx->isOwner() ? mb_substr($actor, 0, 80) : null, 'decided_at' => $ctx->isOwner() ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->payload(DB::table('cashier_bills')->find($id));
    }

    public function decide(Store $store, int $id, string $action, ?string $reason, string $actor): array
    {
        $bill = DB::table('cashier_bills')->where('store_id', $store->id)->where('id', $id)->first();
        abort_if($bill === null, 404);
        abort_if($action === 'approve' && $bill->status === 'approved', 409, 'الفاتورة معتمدة من قبل.');
        DB::table('cashier_bills')->where('id', $id)->update([
            'status' => $action === 'approve' ? 'approved' : 'rejected', 'decided_by_name' => mb_substr($actor, 0, 80), 'decided_at' => now(),
            'reject_reason' => $action === 'reject' ? mb_substr((string) $reason, 0, 200) : null, 'updated_at' => now(),
        ]);

        return $this->payload(DB::table('cashier_bills')->find($id));
    }

    public function photo(Store $store, int $id): array
    {
        $bill = DB::table('cashier_bills')->where('store_id', $store->id)->where('id', $id)->first();
        abort_if($bill === null || ! $bill->photo_path, 404);

        return [$bill->photo_disk ?: 'local', $bill->photo_path];
    }

    public function photoBytes(object $bill): ?string
    {
        try {
            return $bill->photo_path ? Storage::disk($bill->photo_disk ?: 'local')->get($bill->photo_path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Input VAT counts only for an approved bill from a supplier with a valid VAT number. */
    public static function claimable(object $bill): bool
    {
        return $bill->status === 'approved' && (float) $bill->vat_amount > 0 && self::validVat($bill->supplier_vat);
    }

    public function payload(object $b): array
    {
        $flags = json_decode((string) $b->flags, true) ?: [];

        return [
            'id' => (int) $b->id, 'kind' => $b->kind, 'category' => $b->category,
            'category_label' => (self::PURCHASE_CATEGORIES + self::EXPENSE_CATEGORIES)[$b->category] ?? $b->category,
            'supplier_name' => $b->supplier_name, 'supplier_vat' => $b->supplier_vat, 'invoice_number' => $b->invoice_number,
            'invoice_at' => Carbon::parse($b->invoice_at, 'UTC')->toIso8601String(), 'total' => (float) $b->total,
            'vat_amount' => (float) $b->vat_amount, 'net' => round((float) $b->total - (float) $b->vat_amount, 2),
            'method' => $b->method, 'note' => $b->note, 'qr_read' => (bool) $b->qr_read, 'captured_via' => $b->captured_via,
            'created_by' => $b->created_by_name, 'created_at' => Carbon::parse($b->created_at, 'UTC')->toIso8601String(),
            'status' => $b->status, 'decided_by' => $b->decided_by_name, 'reject_reason' => $b->reject_reason,
            'flags' => array_map(fn ($f) => ['key' => $f, 'label' => self::FLAGS[$f] ?? $f], $flags),
            'input_vat' => self::claimable($b) ? (float) $b->vat_amount : 0.0,
        ];
    }

    public function overview(Store $store, string $month, CashierContext $ctx): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', self::TZ)->startOfDay();
        $end = $start->copy()->endOfMonth();
        $rows = DB::table('cashier_bills')->where('store_id', $store->id)->whereBetween('invoice_at', [$start->copy()->utc(), $end->copy()->utc()])
            ->orderByDesc('invoice_at')->orderByDesc('id')->get();
        $approved = $rows->where('status', 'approved');
        $purchases = $approved->where('kind', 'purchase');
        $expenses = $approved->where('kind', 'expense');
        $inputVat = round((float) $approved->filter(fn ($b) => self::claimable($b))->sum('vat_amount'), 2);

        return [
            'month' => $month,
            'totals' => [
                'purchases' => round((float) $purchases->sum('total'), 2),
                'expenses' => round((float) $expenses->sum('total'), 2),
                'input_vat' => $inputVat,
                'pending' => $rows->where('status', 'pending')->count(),
            ],
            'items' => $rows->map(fn ($b) => $this->payload($b))->values()->all(),
            'purchase_categories' => self::PURCHASE_CATEGORIES,
            'expense_categories' => self::EXPENSE_CATEGORIES,
            'methods' => self::METHODS,
            'allow_gallery' => $ctx->isOwner() || $this->allowGallery($store),
            'gallery_setting' => $this->allowGallery($store),
            'can_decide' => $ctx->isOwner(),
        ];
    }
}
