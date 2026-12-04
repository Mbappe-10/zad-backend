<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * P4 — «الأرشيف المالي والمحاسبي». Built on request from the original records and streamed; nothing is copied
 * into permanent storage and nothing is deleted because the partner downloaded it. The temporary ZIP lives in
 * the system temp folder only while it is sent, then it is removed (the records stay in the database).
 */
class PartnerArchiveService
{
    public const SCOPES = ['month' => 1, 'half' => 6, 'year' => 12];

    public function __construct(
        private readonly PartnerTaxCalculatorService $tax,
        private readonly PartnerClosingService $closings,
        private readonly PartnerSettings $settings,
    ) {}

    /** @return array{0: Carbon, 1: Carbon} */
    public function range(string $scope, ?string $month): array
    {
        $end = $month ? Carbon::parse($month.'-01')->endOfMonth() : now()->subMonthNoOverflow()->endOfMonth();
        $start = $end->copy()->subMonthsNoOverflow(self::SCOPES[$scope] - 1)->startOfMonth();

        return [$start, $end];
    }

    /** @return array{path: string, name: string, files: int, bytes: int, sha256: string} */
    public function build(PartnerAccount $partner, string $scope, ?string $month, array $parts, string $actor): array
    {
        [$from, $to] = $this->range($scope, $month);
        $want = fn (string $p) => $parts === [] || in_array($p, $parts, true);
        $path = tempnam(sys_get_temp_dir(), 'zad-archive-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $files = 0;
        $add = function (string $name, string $content) use ($zip, &$files): void {
            $zip->addFromString($name, $content);
            $files++;
        };
        $families = DB::table('partner_families')->where('partner_account_id', $partner->id)->pluck('store_name', 'id');
        $slug = fn ($s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', (string) $s), '-') ?: 'x';

        if ($want('contracts')) {
            foreach (DB::table('partner_agency_signatures')->where('partner_account_id', $partner->id)->orderBy('id')->get() as $c) {
                $dir = '01-العقود/'.$slug($families[$c->partner_family_id] ?? $c->partner_family_id).'/';
                $add($dir.$c->contract_number.'.html', '<!doctype html><meta charset="utf-8"><body dir="rtl"><h1>'.e($c->title).'</h1>'
                    .'<p>رقم العقد: '.e($c->contract_number).' • الإصدار '.$c->version.' • وُقّع '.e($c->signed_at).' • الحالة '.e($c->status).'</p>'
                    .'<div>'.nl2br(e($c->body)).'</div><p>توقيع الأسرة:</p><img src="'.e($c->signature).'" style="max-height:120px"></body>');
            }
        }
        $sales = DB::table('partner_sales')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to])->orderBy('id')->get();
        $items = DB::table('partner_sale_items')->whereIn('partner_sale_id', $sales->pluck('id'))->get()->groupBy('partner_sale_id');
        if ($want('invoices')) {
            foreach ($sales as $s) {
                $add('02-الفواتير/'.substr((string) $s->created_at, 0, 7).'/'.$s->invoice_number.'.json',
                    json_encode(['invoice' => $s, 'items' => $items[$s->id] ?? []], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
            $returns = DB::table('partner_returns')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to])->get();
            $ritems = DB::table('partner_return_items')->whereIn('partner_return_id', $returns->pluck('id'))->get()->groupBy('partner_return_id');
            foreach ($returns as $r) {
                $add('03-الإشعارات-الدائنة/'.$r->number.'.json', json_encode(['credit_note' => $r, 'items' => $ritems[$r->id] ?? []], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
        }
        if ($want('sales')) {
            $rows = [['التاريخ', 'الفاتورة', 'القناة', 'طريقة الدفع', 'الأسرة', 'المنتج', 'الكمية', 'السعر', 'الإجمالي', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد']];
            foreach ($sales as $s) {
                foreach ($items[$s->id] ?? [] as $i) {
                    $rows[] = [(string) $s->created_at, $s->invoice_number, $s->channel ?? 'pos', $s->payment_method, $families[$s->partner_family_id] ?? '',
                        $i->name, (int) $i->qty, (float) $i->unit_price, (float) $i->line_total, (float) $i->commission_amount, (float) $i->family_amount, (float) ($i->zad_commission ?? 0)];
                }
            }
            $returnsRows = [['التاريخ', 'الإشعار الدائن', 'الفاتورة', 'المنتج', 'الكمية', 'الإجمالي', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد المعكوسة', 'الحالة']];
            $rs = DB::table('partner_returns as r')->join('partner_return_items as i', 'i.partner_return_id', '=', 'r.id')
                ->leftJoin('partner_sales as s', 's.id', '=', 'r.partner_sale_id')
                ->where('r.partner_account_id', $partner->id)->whereBetween('r.created_at', [$from, $to])
                ->get(['r.created_at', 'r.number', 's.invoice_number', 'i.name', 'i.qty', 'i.line_total', 'i.commission_amount', 'i.family_amount', 'i.zad_commission', 'i.condition']);
            foreach ($rs as $x) {
                $returnsRows[] = [(string) $x->created_at, $x->number, $x->invoice_number, $x->name, (int) $x->qty, (float) $x->line_total,
                    (float) $x->commission_amount, (float) $x->family_amount, (float) $x->zad_commission, $x->condition];
            }
            $add('04-المبيعات/المبيعات.xlsx', PartnerXlsx::build(['المبيعات' => $rows, 'المرتجعات' => $returnsRows]));
        }
        if ($want('settlements')) {
            $sets = DB::table('partner_settlements')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to])->get();
            $payouts = DB::table('partner_settlement_payouts')->whereIn('partner_settlement_id', $sets->pluck('id'))->get();
            $acks = DB::table('partner_settlement_acks')->whereIn('partner_settlement_id', $sets->pluck('id'))->get();
            foreach ($sets as $s) {
                $add("05-التسويات/تسوية-{$s->id}.json", json_encode(['settlement' => $s,
                    'payouts' => $payouts->where('partner_settlement_id', $s->id)->map(fn ($p) => collect((array) $p)->except('proof'))->values(),
                    'acknowledgements' => $acks->where('partner_settlement_id', $s->id)->map(fn ($a) => collect((array) $a)->except('signature'))->values()],
                    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
            foreach ($payouts as $p) {
                if (is_string($p->proof) && preg_match('#^data:(image/png|image/jpeg|application/pdf);base64,(.+)$#', $p->proof, $m)) {
                    $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'application/pdf' => 'pdf'][$m[1]];
                    $add("05-التسويات/إثباتات-الصرف/صرف-{$p->id}.{$ext}", (string) base64_decode($m[2]));
                }
            }
        }
        if ($want('reports')) {
            $add('06-التقارير/حاسبة-الضريبة.xlsx', $this->tax->xlsx($this->tax->compute($partner, $to)));
            $rec = $this->closings->reconcile($partner, $from, $to);
            $rows = [['الأسرة', 'المحصّل بالوكالة', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد']];
            foreach ($rec['agency'] as $a) {
                $rows[] = [$a['family'], (float) $a['collected_on_behalf'], (float) $a['partner_commission'], (float) $a['family_due'], (float) $a['zad']];
            }
            $add('06-التقارير/العمولات-والمحصل-بالوكالة.xlsx', PartnerXlsx::build(['المحصل بالوكالة' => $rows,
                'المطابقة' => [['البند', 'القيمة'], ['نقداً', (float) $rec['books']['cash']], ['شبكة', (float) $rec['books']['card']],
                    ['إلكتروني', (float) $rec['books']['online']], ['مرتجعات', (float) $rec['books']['returns']], ['الإجمالي', (float) $rec['books']['total']],
                    ['المطابقة سليمة', $rec['checks']['ok'] ? 'نعم' : 'لا']]]));
            $add('06-التقارير/المطابقة.json', json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        $add('اقرأني.txt', "أرشيف {$partner->id} من {$from->toDateString()} إلى {$to->toDateString()}\n"
            ."أُنشئ عند الطلب من السجلات الأصلية في زاد سينك بتاريخ ".now()->toDateTimeString()." بواسطة {$actor}.\n"
            ."تنزيل الأرشيف لا يحذف أي سجل. السجلات الأصلية تبقى محفوظة للمدة النظامية.\n");
        $zip->close();
        $sha = hash_file('sha256', $path);
        $bytes = filesize($path);
        DB::table('partner_archive_exports')->insert([
            'partner_account_id' => $partner->id, 'scope' => $scope, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'files' => $files, 'bytes' => $bytes, 'sha256' => $sha, 'created_by_name' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['path' => $path, 'name' => "zad-archive-{$from->format('Y-m')}-{$to->format('Y-m')}.zip", 'files' => $files, 'bytes' => $bytes, 'sha256' => $sha];
    }

    /** What the archive page shows: recent downloads and whether the monthly reminder is due today. */
    public function status(PartnerAccount $partner): array
    {
        $last = now()->subMonthNoOverflow();
        $done = DB::table('partner_archive_exports')->where('partner_account_id', $partner->id)
            ->where('to', '>=', $last->copy()->endOfMonth()->toDateString())->exists();

        return [
            'exports' => DB::table('partner_archive_exports')->where('partner_account_id', $partner->id)->latest('id')->limit(30)
                ->get(['id', 'scope', 'from', 'to', 'files', 'bytes', 'sha256', 'created_by_name', 'created_at']),
            'reminder' => ! $done && in_array((int) now()->day, $this->settings->reminderDays(), true),
            'reminder_days' => $this->settings->reminderDays(),
            'last_month' => $last->format('Y-m'),
            'storage' => ['mode' => 'on_demand', 'temp_days' => (int) $this->settings->number('archiveTempDays'),
                'image_retention_days' => (int) $this->settings->number('imageRetentionDays'),
                'image_cleanup' => 'disabled', 'note' => 'حذف الصور المؤهلة موقوف لين يتأكد النسخ الاحتياطي ويتوفر تخزين دائم.'],
        ];
    }
}
