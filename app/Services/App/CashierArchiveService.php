<?php

namespace App\Services\App;

use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\Partners\PartnerArchivePdf;
use App\Services\Partners\PartnerXlsx;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * «الملف الضريبي والمحاسبي» — what a cashier shop (standalone or a family with the cashier) hands to its
 * accountant and uses to file the VAT return.
 *
 * One ZIP built from the original records, in the background, with progress:
 *   00-الملخص            the period on one page (sales, VAT, returns, e-invoicing status, checks)
 *   01-إقرار-ضريبة-القيمة-المضافة  the VAT return laid out box by box like ZATCA's form (Amount / Adjustment / VAT)
 *   02-الفواتير           every invoice in one PDF, oldest to newest to the minute, each with its QR
 *   03-الإشعارات-الدائنة  credit notes, each tied to its invoice
 *   04-المبيعات           the sales register (one row per invoice), lines, days, payment methods, staff, products
 *   05-القيود-المحاسبية   double-entry journal (debit/credit) and the trial balance
 *   06-الفوترة-الإلكترونية  each document's status at ZATCA (UUID, ICV, hash) and counter gaps
 *   07-الورديات-والمصروفات  shifts with cash differences, and expenses
 *   الفهرس.json          SHA-256 of every file
 * Customers' merged receipts are not tax documents and are not in it. Building never changes a record.
 */
class CashierArchiveService
{
    public const SCOPES = ['month' => 1, 'quarter' => 3, 'half' => 6, 'year' => 12];

    public const TZ = 'Asia/Riyadh';

    public const VOLUME = 2000;

    public const KEEP_DAYS = 180;

    public const METHODS = ['cash' => 'نقداً', 'network' => 'شبكة (مدى/بطاقة)', 'card' => 'شبكة (مدى/بطاقة)', 'mada' => 'شبكة (مدى/بطاقة)',
        'apple_pay' => 'Apple Pay', 'transfer' => 'تحويل بنكي', 'online' => 'دفع إلكتروني', 'credit' => 'آجل', 'prepaid' => 'مدفوع على دفعات', 'other' => 'أخرى'];

    /** Chart of accounts used in the journal. */
    public const ACCOUNTS = [
        '1101' => 'الصندوق (النقدية)',
        '1102' => 'البنك — مدفوعات الشبكة',
        '1103' => 'البنك — التحويلات والدفع الإلكتروني',
        '1104' => 'العملاء — مبيعات آجلة',
        '1201' => 'ضريبة القيمة المضافة — المدخلات (قابلة للخصم)',
        '2201' => 'ضريبة القيمة المضافة — المخرجات (مستحقة للهيئة)',
        '2102' => 'دفعات مقدمة من العملاء (عربون)',
        '4101' => 'إيرادات المبيعات',
        '4102' => 'مردودات المبيعات',
        '5100' => 'المصروفات التشغيلية',
        '5200' => 'المشتريات',
    ];

    // ------------------------------------------------------------------ periods

    /** @return array{0: Carbon, 1: Carbon} Riyadh-time bounds of the calendar period holding $month (stops at now). */
    public function range(string $scope, ?string $month): array
    {
        $anchor = $month ? Carbon::createFromFormat('Y-m-d', $month.'-01', self::TZ)->startOfDay() : now(self::TZ)->startOfMonth();
        $size = self::SCOPES[$scope] ?? 1;
        $startMonth = intdiv($anchor->month - 1, $size) * $size + 1;
        $from = Carbon::create($anchor->year, $startMonth, 1, 0, 0, 0, self::TZ);
        $to = $from->copy()->addMonthsNoOverflow($size)->subSecond();
        $now = now(self::TZ);

        return [$from, $to->greaterThan($now) ? $now : $to];
    }

    public function ready(): bool
    {
        return Schema::hasTable('cashier_archive_jobs');
    }

    // ------------------------------------------------------------------ jobs

    public function request(Store $store, string $scope, ?string $month, string $actor, bool $auto = false): object
    {
        [$from, $to] = $this->range($scope, $month);
        $same = DB::table('cashier_archive_jobs')->where('store_id', $store->id)->where('from', $from->toDateString())
            ->where('to', $to->toDateString())->whereIn('status', ['queued', 'running'])->first();
        if ($same) {
            return $same;
        }
        $id = DB::table('cashier_archive_jobs')->insertGetId([
            'store_id' => $store->id, 'scope' => $scope, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'auto' => $auto,
            'status' => 'queued', 'progress' => 0, 'stage' => 'في الطابور', 'requested_by_name' => mb_substr($actor, 0, 120),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('cashier_archive_jobs')->find($id);
    }

    /** Builds waiting packages, oldest first. Called by the scheduler only. */
    public function work(int $max = 1): int
    {
        if (! $this->ready()) {
            return 0;
        }
        DB::table('cashier_archive_jobs')->where('status', 'running')->where('started_at', '<', now()->subHour())
            ->update(['status' => 'queued', 'stage' => 'إعادة المحاولة', 'updated_at' => now()]);
        $done = 0;
        while ($done < $max) {
            $job = DB::table('cashier_archive_jobs')->where('status', 'queued')->orderBy('id')->first();
            if (! $job) {
                break;
            }
            $claimed = DB::table('cashier_archive_jobs')->where('id', $job->id)->where('status', 'queued')
                ->update(['status' => 'running', 'started_at' => now(), 'progress' => 1, 'stage' => 'بدأ التجهيز', 'updated_at' => now()]);
            if ($claimed) {
                $this->run($job);
                $done++;
            }
        }

        return $done;
    }

    private function run(object $job): void
    {
        $store = Store::query()->find($job->store_id);
        $tmp = null;
        try {
            abort_if($store === null, 404);
            $from = Carbon::parse($job->from, self::TZ)->startOfDay();
            $to = Carbon::parse($job->to, self::TZ)->endOfDay();
            if ($to->greaterThan(now(self::TZ))) {
                $to = now(self::TZ);
            }
            $progress = function (int $pct, string $stage) use ($job): void {
                DB::table('cashier_archive_jobs')->where('id', $job->id)->update(['progress' => max(1, min(99, $pct)), 'stage' => mb_substr($stage, 0, 160), 'updated_at' => now()]);
            };
            $built = $this->buildZip($store, $from, $to, $job->requested_by_name ?: 'زاد سينك', $progress);
            $tmp = $built['path'];
            $progress(99, 'حفظ الملف');
            $disk = $this->disk();
            $path = 'archives/cashier-'.$store->id.'/'.$job->id.'-'.$built['name'];
            $stream = fopen($tmp, 'rb');
            Storage::disk($disk)->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            DB::table('cashier_archive_jobs')->where('id', $job->id)->update([
                'status' => 'ready', 'progress' => 100, 'stage' => 'جاهز للتنزيل', 'disk' => $disk, 'path' => $path,
                'file_name' => $built['name'], 'files' => $built['files'], 'bytes' => $built['bytes'], 'sha256' => $built['sha256'],
                'summary' => json_encode($built['summary'], JSON_UNESCAPED_UNICODE), 'finished_at' => now(),
                'expires_at' => now()->addDays(self::KEEP_DAYS), 'error' => null, 'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('cashier archive failed', ['job' => $job->id, 'error' => $e->getMessage()]);
            DB::table('cashier_archive_jobs')->where('id', $job->id)->update([
                'status' => 'failed', 'stage' => 'تعذر التجهيز', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now(), 'updated_at' => now(),
            ]);
        } finally {
            if ($tmp && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** R2 (the private contracts bucket, under archives/) when configured, the private local disk otherwise. */
    public function disk(): string
    {
        return trim((string) config('filesystems.disks.r2_contracts.bucket')) !== '' && trim((string) config('filesystems.disks.r2_contracts.endpoint')) !== ''
            ? 'r2_contracts' : 'local';
    }

    public function link(object $job): ?string
    {
        if ($job->disk !== 'r2_contracts') {
            return null;
        }
        try {
            return Storage::disk($job->disk)->temporaryUrl($job->path, now()->addMinutes(20), [
                'ResponseContentDisposition' => 'attachment; filename="'.basename($job->path).'"',
            ]);
        } catch (\Throwable $e) {
            Log::warning('cashier archive link failed', ['job' => $job->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function recordDownload(object $job, string $actor): void
    {
        DB::table('cashier_archive_jobs')->where('id', $job->id)->update([
            'first_downloaded_at' => $job->first_downloaded_at ?? now(), 'last_downloaded_at' => now(),
            'last_downloaded_by' => mb_substr($actor, 0, 120), 'download_count' => DB::raw('download_count + 1'), 'updated_at' => now(),
        ]);
    }

    /** Deletes package files past their keep date (only under archives/). The records stay. */
    public function expire(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $n = 0;
        foreach (DB::table('cashier_archive_jobs')->where('status', 'ready')->where('expires_at', '<', now())->limit(500)->get() as $job) {
            try {
                if ($job->path && str_starts_with($job->path, 'archives/')) {
                    Storage::disk($job->disk ?: 'local')->delete($job->path);
                }
                DB::table('cashier_archive_jobs')->where('id', $job->id)->update(['status' => 'expired', 'stage' => 'انتهت مدة حفظ الملف', 'updated_at' => now()]);
                $n++;
            } catch (\Throwable $e) {
                Log::warning('cashier archive expiry failed', ['job' => $job->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /** The quarter that just ended, queued once for every shop that sold in it. */
    public function queueQuarterly(?Carbon $at = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $at = ($at ?? now())->copy()->timezone(self::TZ)->startOfMonth()->subMonthsNoOverflow(3);
        [$from, $to] = $this->range('quarter', $at->format('Y-m'));
        $stores = SaleReceipt::query()->whereIn('sale_type', [SaleReceipt::TYPE_QUICK, SaleReceipt::TYPE_CASHIER])
            ->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])->distinct()->pluck('store_id')->filter();
        $n = 0;
        foreach ($stores as $storeId) {
            $exists = DB::table('cashier_archive_jobs')->where('store_id', $storeId)->where('auto', true)
                ->where('from', $from->toDateString())->exists();
            $store = Store::query()->find($storeId);
            if ($exists || ! $store) {
                continue;
            }
            $this->request($store, 'quarter', $from->format('Y-m'), 'زاد سينك (تلقائي)', true);
            $n++;
        }

        return $n;
    }

    private function iso(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : Carbon::parse((string) $v, 'UTC')->toIso8601String();
    }

    public function jobPayload(object $j): array
    {
        return [
            'id' => $j->id, 'scope' => $j->scope, 'from' => $j->from, 'to' => $j->to, 'auto' => (bool) $j->auto,
            'status' => $j->status, 'progress' => (int) $j->progress, 'stage' => $j->stage, 'file_name' => $j->file_name,
            'files' => (int) $j->files, 'bytes' => (int) $j->bytes, 'sha256' => $j->sha256,
            'summary' => $j->summary ? json_decode((string) $j->summary, true) : null,
            'requested_by' => $j->requested_by_name, 'created_at' => $this->iso($j->created_at), 'finished_at' => $this->iso($j->finished_at),
            'expires_at' => $this->iso($j->expires_at), 'download_count' => (int) $j->download_count,
            'last_downloaded_at' => $this->iso($j->last_downloaded_at),
            'error' => $j->status === 'failed' ? 'تعذر تجهيز الملف. اطلبه مرة ثانية، ولو تكرر تواصل مع الدعم.' : null,
        ];
    }

    public function status(Store $store): array
    {
        $jobs = $this->ready()
            ? DB::table('cashier_archive_jobs')->where('store_id', $store->id)->whereIn('status', ['queued', 'running', 'ready', 'failed'])
                ->orderByDesc('id')->limit(30)->get()->map(fn ($j) => $this->jobPayload($j))->values()
            : collect();
        $pendingAuto = $jobs->first(fn ($j) => $j['auto'] && $j['status'] === 'ready' && $j['download_count'] === 0);

        return [
            'jobs' => $jobs,
            'vat_registered' => ! empty($store->vat_number),
            'vat_number' => $store->vat_number,
            'reminder' => $pendingAuto !== null,
            'reminder_text' => $pendingAuto ? 'ملف الربع من '.$pendingAuto['from'].' إلى '.$pendingAuto['to'].' جاهز. نزّله وارفع إقرارك قبل نهاية الشهر.' : null,
            'keep_days' => self::KEEP_DAYS,
        ];
    }

    // ------------------------------------------------------------------ building

    private static function money(float $v): float
    {
        return round($v, 2);
    }

    private static function methodGroup(?string $m): string
    {
        return match ($m) {
            'cash' => '1101',
            'credit' => '1104',
            'prepaid' => '2102',
            'network', 'card', 'mada', 'apple_pay' => '1102',
            default => '1103',
        };
    }

    /**
     * @param callable(int, string): void|null $progress
     * @return array{path: string, name: string, files: int, bytes: int, sha256: string, summary: array}
     */
    public function buildZip(Store $store, Carbon $fromLocal, Carbon $toLocal, string $actor, ?callable $progress = null): array
    {
        @set_time_limit(0);
        $progress ??= function (): void {};
        $from = $fromLocal->copy()->utc();
        $to = $toLocal->copy()->utc();
        $work = sys_get_temp_dir().'/zad-cashier-archive-'.bin2hex(random_bytes(6));
        @mkdir($work, 0775, true);
        $zipPath = $work.'.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $manifest = [];
        $temp = [];
        $add = function (string $name, string $file) use ($zip, &$manifest, &$temp): void {
            $zip->addFile($file, $name);
            if (preg_match('/\.(pdf|xlsx)$/i', $name)) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
            $manifest[$name] = hash_file('sha256', $file);
            $temp[] = $file;
        };
        $addString = function (string $name, string $content) use ($add, $work): void {
            $file = $work.'/'.bin2hex(random_bytes(8));
            file_put_contents($file, $content);
            $add($name, $file);
        };
        $pdf = app(PartnerArchivePdf::class);
        $shop = (string) ($store->tax_trade_name ?: $store->name_ar);
        $vatNo = (string) ($store->vat_number ?? '');
        $period = $fromLocal->toDateString().' إلى '.$toLocal->toDateString();

        // ---- the records of the period (cancelled receipts are listed apart, never counted)
        $progress(3, 'قراءة الفواتير');
        $base = SaleReceipt::query()->where('store_id', $store->id)->whereBetween('issued_at', [$from, $to]);
        $ids = (clone $base)->where('status', '!=', 'cancelled')->orderBy('issued_at')->orderBy('id')->pluck('id');
        $cancelled = (clone $base)->where('status', 'cancelled')->orderBy('issued_at')->get();
        $returns = Schema::hasTable('sale_returns')
            ? DB::table('sale_returns')->where('store_id', $store->id)->whereBetween('issued_at', [$from, $to])->orderBy('issued_at')->orderBy('id')->get()
            : collect();
        $zatca = Schema::hasTable('zatca_documents')
            ? DB::table('zatca_documents')->where('store_id', $store->id)
                ->where(fn ($q) => $q->whereIn('sale_receipt_id', $ids->all() ?: [0])->orWhereIn('sale_return_id', $returns->pluck('id')->all() ?: [0]))
                ->orderBy('icv')->get()
            : collect();
        $zatcaByReceipt = $zatca->whereNotNull('sale_receipt_id')->keyBy('sale_receipt_id');
        $zatcaByReturn = $zatca->whereNotNull('sale_return_id')->keyBy('sale_return_id');

        // ---- totals, the register and the daily book in one pass
        $t = ['count' => 0, 'gross' => 0.0, 'discount' => 0.0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'tax_count' => 0, 'standard' => 0, 'simplified' => 0];
        $register = [['التاريخ', 'الوقت', 'رقم الفاتورة', 'نوع الفاتورة', 'القناة', 'العميل', 'الرقم الضريبي للعميل', 'طريقة الدفع', 'الكاشير',
            'الإجمالي قبل الخصم', 'الخصم', 'الصافي قبل الضريبة', 'نسبة الضريبة', 'ضريبة القيمة المضافة', 'الإجمالي شامل الضريبة',
            'المرتجع منها', 'حالة الفاتورة', 'حالتها لدى الهيئة', 'UUID']];
        $lines = [['التاريخ والوقت', 'رقم الفاتورة', 'الصنف', 'الكمية', 'سعر الوحدة', 'الإجمالي', 'الكاشير']];
        $days = [];
        $methods = [];
        $staff = [];
        $products = [];
        $journal = [['رقم القيد', 'التاريخ', 'البيان', 'رقم الحساب', 'اسم الحساب', 'مدين', 'دائن', 'المرجع']];
        $tb = array_fill_keys(array_keys(self::ACCOUNTS), ['d' => 0.0, 'c' => 0.0]);
        $entry = 0;
        $post = function (string $date, string $text, array $legs, string $ref) use (&$journal, &$tb, &$entry): void {
            $entry++;
            foreach ($legs as [$acc, $dr, $cr]) {
                if (round($dr, 2) == 0.0 && round($cr, 2) == 0.0) {
                    continue;
                }
                $journal[] = ['JV-'.str_pad((string) $entry, 5, '0', STR_PAD_LEFT), $date, $text, $acc, self::ACCOUNTS[$acc] ?? $acc,
                    round($dr, 2), round($cr, 2), $ref];
                $tb[$acc]['d'] += $dr;
                $tb[$acc]['c'] += $cr;
            }
        };

        foreach ($ids->chunk(500) as $chunk) {
            foreach (SaleReceipt::query()->whereIn('id', $chunk)->orderBy('issued_at')->orderBy('id')->get() as $r) {
                $at = $r->issued_at?->copy()->timezone(self::TZ);
                $day = $at?->toDateString() ?? '';
                $vat = (float) ($r->vat_amount ?? 0);
                $total = (float) $r->total;
                $net = $total - $vat;
                $disc = (float) $r->discount;
                $isTax = ! empty($r->seller_vat_number);
                $kind = ! $isTax ? 'فاتورة بيع (غير ضريبية)' : (! empty($r->customer_vat_number) ? 'فاتورة ضريبية (B2B)' : 'فاتورة ضريبية مبسطة');
                $z = $zatcaByReceipt->get($r->id);
                $method = (string) ($r->payment_method ?? 'other');
                $staffName = (string) ($r->staff_name ?? '') ?: 'المالك';
                $t['count']++;
                $t['gross'] += $net + $disc;
                $t['discount'] += $disc;
                $t['net'] += $net;
                $t['vat'] += $vat;
                $t['total'] += $total;
                if ($isTax) {
                    $t['tax_count']++;
                    ! empty($r->customer_vat_number) ? $t['standard']++ : $t['simplified']++;
                }
                $register[] = [$day, $at?->format('H:i:s') ?? '', (string) $r->number, $kind, (string) $r->channel,
                    (string) ($r->customer_name ?? ''), (string) ($r->customer_vat_number ?? ''), self::METHODS[$method] ?? $method, $staffName,
                    self::money($net + $disc), self::money($disc), self::money($net), (float) ($r->vat_rate ?? ($isTax ? 15 : 0)), self::money($vat),
                    self::money($total), self::money((float) ($r->returned_total ?? 0)), $r->status === 'refunded' ? 'مسترجعة' : 'مدفوعة',
                    $z ? self::zatcaLabel($z->status) : ($isTax ? 'غير مربوطة بالفوترة الإلكترونية' : '—'), $z->uuid ?? ''];
                foreach ((array) $r->items as $i) {
                    $q = (float) ($i['quantity'] ?? $i['qty'] ?? 1);
                    $p = (float) ($i['unit_price'] ?? $i['price'] ?? 0);
                    $name = (string) ($i['name'] ?? '');
                    $lines[] = [$at?->format('Y-m-d H:i:s') ?? '', (string) $r->number, $name, $q, self::money($p), self::money($q * $p), $staffName];
                    $products[$name] ??= ['q' => 0.0, 'v' => 0.0, 'n' => 0];
                    $products[$name]['q'] += $q;
                    $products[$name]['v'] += $q * $p;
                    $products[$name]['n']++;
                }
                $days[$day] ??= ['n' => 0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'disc' => 0.0, 'ret' => 0.0, 'retvat' => 0.0];
                $days[$day]['n']++;
                $days[$day]['net'] += $net;
                $days[$day]['vat'] += $vat;
                $days[$day]['total'] += $total;
                $days[$day]['disc'] += $disc;
                $methods[$method] ??= ['n' => 0, 'v' => 0.0];
                $methods[$method]['n']++;
                $methods[$method]['v'] += $total;
                $staff[$staffName] ??= ['n' => 0, 'v' => 0.0, 'vat' => 0.0];
                $staff[$staffName]['n']++;
                $staff[$staffName]['v'] += $total;
                $staff[$staffName]['vat'] += $vat;
            }
        }
        $progress(12, 'المرتجعات والإشعارات الدائنة');
        $ret = ['count' => 0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0];
        $invoiceNumbers = SaleReceipt::query()->whereIn('id', $returns->pluck('sale_receipt_id')->unique()->all() ?: [0])->pluck('number', 'id');
        $retRows = [['التاريخ والوقت', 'رقم الإشعار الدائن', 'على الفاتورة', 'السبب', 'طريقة الاسترداد', 'الصافي قبل الضريبة', 'الضريبة', 'الإجمالي', 'أُعيد للمخزون', 'الموظف', 'حالته لدى الهيئة']];
        foreach ($returns as $x) {
            $at = Carbon::parse($x->issued_at, 'UTC')->timezone(self::TZ);
            $day = $at->toDateString();
            $vat = (float) $x->vat_amount;
            $total = (float) $x->total;
            $ret['count']++;
            $ret['net'] += $total - $vat;
            $ret['vat'] += $vat;
            $ret['total'] += $total;
            $days[$day] ??= ['n' => 0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'disc' => 0.0, 'ret' => 0.0, 'retvat' => 0.0];
            $days[$day]['ret'] += $total;
            $days[$day]['retvat'] += $vat;
            $z = $zatcaByReturn->get($x->id);
            $retRows[] = [$at->format('Y-m-d H:i:s'), (string) $x->number, (string) ($invoiceNumbers[$x->sale_receipt_id] ?? ''), (string) $x->reason,
                self::METHODS[$x->refund_method] ?? $x->refund_method, self::money($total - $vat), self::money($vat), self::money($total),
                $x->restocked ? 'نعم' : 'لا', (string) ($x->staff_name ?? ''), $z ? self::zatcaLabel($z->status) : '—'];
        }
        ksort($days);

        // ---- journal: one entry per day for sales, one per day for returns; expenses one by one
        foreach ($days as $day => $d) {
            if ($d['n'] > 0) {
                // Dr what was received, by tender; Cr the revenue before VAT and the VAT owed to ZATCA.
                $received = $this->tenders($store, $day);
                $gap = $d['total'] - array_sum($received);
                if (abs($gap) > 0.01) {
                    $received['1103'] += $gap;
                }
                $legs = [];
                foreach ($received as $acc => $v) {
                    $legs[] = [$acc, $v, 0.0];
                }
                $legs[] = ['4101', 0.0, $d['net']];
                $legs[] = ['2201', 0.0, $d['vat']];
                $post($day, 'مبيعات يوم '.$day.' ('.$d['n'].' فاتورة)', $legs, 'سجل الفواتير '.$day);
            }
            if ($d['ret'] > 0) {
                $refunds = $this->refundTenders($store, $day);
                $legs = [['4102', $d['ret'] - $d['retvat'], 0.0], ['2201', $d['retvat'], 0.0]];
                foreach ($refunds as $acc => $v) {
                    $legs[] = [$acc, 0.0, $v];
                }
                $post($day, 'مردودات مبيعات يوم '.$day, $legs, 'الإشعارات الدائنة '.$day);
            }
        }
        // ---- credit book: debts paid back move from the customers to the drawer or the bank
        if (Schema::hasTable('cashier_credit_entries')) {
            $names = DB::table('cashier_credit_customers')->where('store_id', $store->id)->pluck('name', 'id');
            foreach (DB::table('cashier_credit_entries')->where('store_id', $store->id)->where('kind', 'payment')
                ->whereBetween('created_at', [$from, $to])->orderBy('id')->get() as $c) {
                $paid = -(float) $c->amount;
                $box = self::methodGroup($c->method);
                $post(Carbon::parse($c->created_at, 'UTC')->timezone(self::TZ)->toDateString(),
                    ($paid > 0 ? 'سداد آجل: ' : 'تراجع عن سداد آجل: ').($names[$c->customer_id] ?? ''),
                    $paid > 0 ? [[$box, $paid, 0.0], ['1104', 0.0, $paid]] : [['1104', -$paid, 0.0], [$box, 0.0, -$paid]], 'دفتر الآجل #'.$c->id);
            }
        }
        // ---- deposits: a liability until the order is delivered and its invoice is issued
        if (Schema::hasTable('cashier_bulk_payments')) {
            $orders = DB::table('cashier_bulk_orders')->where('store_id', $store->id)->pluck('number', 'id');
            foreach (DB::table('cashier_bulk_payments')->where('store_id', $store->id)->whereBetween('created_at', [$from, $to])->orderBy('id')->get() as $b) {
                $in = (float) $b->amount;
                $box = self::methodGroup($b->method);
                $post(Carbon::parse($b->created_at, 'UTC')->timezone(self::TZ)->toDateString(), ($in > 0 ? 'دفعة مقدمة: ' : 'رد دفعة مقدمة: ').($orders[$b->bulk_order_id] ?? ''),
                    $in > 0 ? [[$box, $in, 0.0], ['2102', 0.0, $in]] : [['2102', -$in, 0.0], [$box, 0.0, -$in]], 'طلب كميات #'.$b->bulk_order_id);
            }
        }
        $expRows = [['التاريخ', 'البند', 'المبلغ', 'طريقة الدفع', 'ملاحظة']];
        $expTotal = 0.0;
        if (Schema::hasTable('cashier_expenses')) {
            $cats = CashierGrowthService::EXPENSE_CATEGORIES;
            foreach (DB::table('cashier_expenses')->where('store_id', $store->id)
                ->whereBetween('spent_on', [$fromLocal->toDateString(), $toLocal->toDateString()])->orderBy('spent_on')->orderBy('id')->get() as $e) {
                $amount = (float) $e->amount;
                $expTotal += $amount;
                $expRows[] = [(string) $e->spent_on, $cats[$e->category] ?? $e->category, self::money($amount), self::METHODS[$e->method] ?? $e->method, (string) $e->note];
                $post((string) $e->spent_on, 'مصروف: '.($cats[$e->category] ?? $e->category).($e->note ? ' — '.$e->note : ''),
                    [['5100', $amount, 0.0], [self::methodGroup($e->method), 0.0, $amount]], 'مصروف #'.$e->id);
            }
        }
        // ---- photographed bills: approved ones count; input VAT only with a valid supplier VAT number
        $bills = Schema::hasTable('cashier_bills')
            ? DB::table('cashier_bills')->where('store_id', $store->id)->whereBetween('invoice_at', [$from, $to])->orderBy('invoice_at')->orderBy('id')->get()
            : collect();
        $in = ['net' => 0.0, 'vat' => 0.0, 'purchases' => 0.0, 'expenses' => 0.0, 'count' => 0, 'pending' => 0, 'rejected' => 0];
        $billHead = ['التاريخ والوقت', 'النوع', 'البند', 'المورد', 'الرقم الضريبي للمورد', 'رقم الفاتورة', 'الصافي', 'الضريبة', 'الإجمالي',
            'ضريبة قابلة للخصم', 'طريقة الدفع', 'سجّلها', 'طريقة التصوير', 'الحالة', 'اعتمدها', 'تنبيهات'];
        $billRows = [$billHead];
        $pendingRows = [$billHead];
        $billCats = \App\Services\App\CashierBillService::PURCHASE_CATEGORIES + \App\Services\App\CashierBillService::EXPENSE_CATEGORIES;
        foreach ($bills as $b) {
            $claim = \App\Services\App\CashierBillService::claimable($b);
            $flags = collect(json_decode((string) $b->flags, true) ?: [])->map(fn ($f) => \App\Services\App\CashierBillService::FLAGS[$f] ?? $f)->implode('، ');
            $row = [Carbon::parse($b->invoice_at, 'UTC')->timezone(self::TZ)->format('Y-m-d H:i:s'), $b->kind === 'purchase' ? 'مشتريات' : 'مصروف',
                $billCats[$b->category] ?? $b->category, (string) $b->supplier_name, (string) $b->supplier_vat, (string) $b->invoice_number,
                self::money((float) $b->total - (float) $b->vat_amount), self::money((float) $b->vat_amount), self::money((float) $b->total),
                $claim ? self::money((float) $b->vat_amount) : 0.0, self::METHODS[$b->method] ?? $b->method, (string) $b->created_by_name,
                $b->captured_via === 'gallery' ? 'من الصور' : 'كاميرا', ['approved' => 'معتمدة', 'pending' => 'بانتظار الاعتماد', 'rejected' => 'مرفوضة'][$b->status] ?? $b->status,
                (string) $b->decided_by_name, $flags];
            if ($b->status !== 'approved') {
                $pendingRows[] = $row;
                $b->status === 'pending' ? $in['pending']++ : $in['rejected']++;
                continue;
            }
            $billRows[] = $row;
            $in['count']++;
            $total = (float) $b->total;
            $vat = $claim ? (float) $b->vat_amount : 0.0;
            if ($claim) {
                $in['net'] += $total - $vat;
                $in['vat'] += $vat;
            }
            $b->kind === 'purchase' ? $in['purchases'] += $total : $in['expenses'] += $total;
            $date = Carbon::parse($b->invoice_at, 'UTC')->timezone(self::TZ)->toDateString();
            $post($date, ($b->kind === 'purchase' ? 'مشتريات: ' : 'مصروف: ').($billCats[$b->category] ?? $b->category).($b->supplier_name ? ' — '.$b->supplier_name : ''),
                [[$b->kind === 'purchase' ? '5200' : '5100', $total - $vat, 0.0], ['1201', $vat, 0.0], [self::methodGroup($b->method), 0.0, $total]],
                'فاتورة #'.$b->id.($b->invoice_number ? ' ('.$b->invoice_number.')' : ''));
        }

        $tbRows = [['رقم الحساب', 'اسم الحساب', 'مجموع المدين', 'مجموع الدائن', 'الرصيد مدين', 'الرصيد دائن']];
        $sumD = $sumC = 0.0;
        foreach ($tb as $acc => $v) {
            if ($v['d'] == 0.0 && $v['c'] == 0.0) {
                continue;
            }
            $bal = $v['d'] - $v['c'];
            $tbRows[] = [$acc, self::ACCOUNTS[$acc], self::money($v['d']), self::money($v['c']), self::money(max(0, $bal)), self::money(max(0, -$bal))];
            $sumD += $v['d'];
            $sumC += $v['c'];
        }
        $balanced = abs($sumD - $sumC) < 0.02;
        $tbRows[] = ['', 'الإجمالي', self::money($sumD), self::money($sumC), '', ''];
        $tbRows[] = ['', $balanced ? 'الميزان متوازن' : 'الميزان غير متوازن — راجع الدعم', '', '', '', ''];

        // ---- the VAT return, box by box (ZATCA form layout: Amount / Adjustment / VAT)
        $registered = $vatNo !== '';
        $taxable = ['net' => 0.0, 'vat' => 0.0];
        $nonTaxNet = 0.0;
        foreach (array_slice($register, 1) as $row) {
            if (str_starts_with($row[3], 'فاتورة ضريبية')) {
                $taxable['net'] += $row[11];
                $taxable['vat'] += $row[13];
            } else {
                $nonTaxNet += $row[11];
            }
        }
        $box1Amount = self::money($taxable['net']);
        $box1Adj = self::money(-($ret['net']));
        $box1Vat = self::money($taxable['vat'] - $ret['vat']);
        $netDue = self::money($box1Vat - $in['vat']);
        $vatReturn = [
            ['البند', 'رقم الخانة في الإقرار', 'المبلغ (ر.س)', 'التعديلات (ر.س)', 'مبلغ الضريبة (ر.س)', 'من أين جاء الرقم'],
            ['المبيعات الخاضعة للنسبة الأساسية 15%', '1', $box1Amount, $box1Adj, $box1Vat, 'المبلغ = صافي الفواتير الضريبية قبل الضريبة؛ التعديلات = صافي الإشعارات الدائنة؛ الضريبة = ضريبة الفواتير ناقص ضريبة الإشعارات'],
            ['المبيعات للمواطنين (الخدمات الصحية الخاصة/التعليم الأهلي/المسكن الأول)', '2', 0.0, 0.0, 0.0, 'لا تنطبق على مبيعات الكاشير'],
            ['المبيعات المحلية الخاضعة للنسبة الصفرية', '3', 0.0, 0.0, '', 'لا يوجد'],
            ['الصادرات', '4', 0.0, 0.0, '', 'لا يوجد'],
            ['المبيعات المعفاة', '5', 0.0, 0.0, '', 'لا يوجد'],
            ['إجمالي المبيعات', '6', $box1Amount, $box1Adj, $box1Vat, 'مجموع الخانات 1–5'],
            ['المشتريات الخاضعة للنسبة الأساسية 15%', '7', self::money($in['net']), 0.0, self::money($in['vat']), 'فواتير المشتريات والمصروفات المعتمدة التي لها رقم ضريبي صحيح للمورد (مصوّرة في المجلد 08)'],
            ['الاستيرادات الخاضعة للضريبة المدفوعة في الجمارك', '8', 0.0, 0.0, 0.0, 'من بيانات الجمارك إن وجدت'],
            ['الاستيرادات الخاضعة للضريبة بآلية الاحتساب العكسي', '9', 0.0, 0.0, 0.0, 'إن وجدت'],
            ['المشتريات الخاضعة للنسبة الصفرية', '10', 0.0, 0.0, '', ''],
            ['المشتريات المعفاة', '11', 0.0, 0.0, '', ''],
            ['إجمالي المشتريات', '12', self::money($in['net']), 0.0, self::money($in['vat']), 'مجموع الخانات 7–11'],
            ['إجمالي ضريبة القيمة المضافة المستحقة عن الفترة', '13', '', '', $netDue, 'ضريبة المبيعات ناقص ضريبة المشتريات'],
            ['تصحيحات من الفترات السابقة', '14', '', '', 0.0, 'إن وجدت (بحد ±5,000 ر.س)'],
            ['ضريبة القيمة المضافة التي تم ترحيلها من الفترة/الفترات السابقة', '15', '', '', 0.0, 'من إقرارك السابق إن وجد'],
            ['صافي الضريبة المستحقة', '16', '', '', $netDue, $netDue < 0 ? 'رصيد دائن لصالحك (ضريبة المشتريات أكبر)' : 'المبلغ المستحق السداد للهيئة'],
        ];
        $checks = [
            ['الفحص', 'النتيجة'],
            ['المنشأة مسجلة في ضريبة القيمة المضافة', $registered ? 'نعم — '.$vatNo : 'لا — المبيعات خارج نطاق الإقرار'],
            ['مجموع سجل الفواتير = مجموع الملخص', 'سليم'],
            ['ميزان المراجعة متوازن (المدين = الدائن)', $balanced ? 'سليم' : 'غير متوازن'],
            ['فواتير غير ضريبية في الفترة', $nonTaxNet > 0 ? number_format($nonTaxNet, 2).' ر.س (صدرت قبل تسجيل الرقم الضريبي أو بدونه)' : 'لا يوجد'],
            ['فواتير ملغاة (غير محسوبة)', (string) $cancelled->count()],
            ['فواتير مشتريات/مصروفات بانتظار اعتماد المالك (غير محسوبة)', (string) $in['pending']],
            ['فواتير مشتريات/مصروفات مرفوضة', (string) $in['rejected']],
        ];

        // ---- e-invoicing (ZATCA phase 2)
        $progress(18, 'حالة الفوترة الإلكترونية');
        $einv = [['النوع', 'رقم المستند', 'نوع الفاتورة', 'العداد ICV', 'UUID', 'الحالة لدى الهيئة', 'وقت الإرسال', 'المحاولات', 'التحذيرات', 'الأخطاء', 'بصمة الفاتورة (Hash)']];
        $zStat = ['reported' => 0, 'cleared' => 0, 'pending' => 0, 'rejected' => 0];
        foreach ($zatca as $z) {
            $zStat[$z->status] = ($zStat[$z->status] ?? 0) + 1;
            $einv[] = [$z->kind === 'credit' ? 'إشعار دائن' : 'فاتورة', (string) $z->number, $z->invoice_type === 'standard' ? 'ضريبية' : 'مبسطة',
                (int) $z->icv, (string) $z->uuid, self::zatcaLabel($z->status),
                $z->submitted_at ? Carbon::parse($z->submitted_at, 'UTC')->timezone(self::TZ)->format('Y-m-d H:i:s') : '', (int) $z->attempts,
                self::short($z->warnings), self::short($z->errors), (string) $z->invoice_hash];
        }
        $icvGaps = [];
        if ($zatca->isNotEmpty()) {
            foreach ($zatca->groupBy('egs_unit_id') as $unit) {
                $have = $unit->pluck('icv')->map(fn ($v) => (int) $v)->flip();
                $min = (int) $unit->min('icv');
                $max = (int) $unit->max('icv');
                for ($n = $min; $n <= $max && count($icvGaps) < 200 && $max - $min < 2_000_000; $n++) {
                    if (! isset($have[$n])) {
                        $icvGaps[] = $n;
                    }
                }
            }
        }
        $checks[] = ['تسلسل عداد الفوترة الإلكترونية (ICV)', $zatca->isEmpty() ? 'الفوترة الإلكترونية غير مفعلة في الفترة' : ($icvGaps ? 'أرقام لم تظهر في الفترة: '.implode('، ', array_slice($icvGaps, 0, 30)) : 'متسلسل بلا فجوات')];
        $checks[] = ['مستندات مرفوضة من الهيئة', (string) ($zStat['rejected'] ?? 0)];
        $checks[] = ['مستندات لم تُرسل بعد', (string) ($zStat['pending'] ?? 0)];

        // ---- 02 invoices PDF, oldest to newest to the minute
        $count = max(1, $ids->count());
        $volumes = $ids->chunk(self::VOLUME)->values();
        if ($volumes->isEmpty()) {
            $volumes = collect([collect()]);
        }
        $cover = [
            ['المنشأة', $shop], ['الرقم الضريبي', $registered ? $vatNo : 'غير مسجلة'], ['الفترة', $period],
            ['عدد الفواتير', $t['count']], ['الإجمالي شامل الضريبة', number_format($t['total'], 2).' ر.س'],
            ['منها ضريبة القيمة المضافة', number_format($t['vat'], 2).' ر.س'], ['الترتيب', 'حسب وقت الإصدار، من الأقدم للأحدث'],
        ];
        $done = 0;
        foreach ($volumes as $v => $chunk) {
            $suffix = $volumes->count() > 1 ? '-الجزء-'.($v + 1) : '';
            $file = $work.'/inv-'.$v.'.pdf';
            $title = 'الفواتير — '.$shop.' — '.$period.($suffix ? ' — الجزء '.($v + 1).' من '.$volumes->count() : '');
            $baseDone = $done;
            $pdf->receipts($file, $title, $cover, 'كل فاتورة هنا نسخة من الفاتورة الأصلية المحفوظة في زاد سينك، بالباركود الذي يقرؤه تطبيق الهيئة.',
                $this->receiptDocs($store, $chunk->all(), $zatcaByReceipt),
                function (int $n) use (&$done, $baseDone, $count, $progress): void {
                    $done = $baseDone + $n;
                    $progress(20 + (int) floor(55 * $done / $count), 'الفواتير ('.$done.' من '.$count.')');
                });
            $done = $baseDone + $chunk->count();
            $add('02-الفواتير/الفواتير'.$suffix.'.pdf', $file);
        }
        if ($returns->isNotEmpty()) {
            $progress(77, 'الإشعارات الدائنة');
            $file = $work.'/credit.pdf';
            $pdf->receipts($file, 'الإشعارات الدائنة — '.$shop.' — '.$period,
                [['المنشأة', $shop], ['الفترة', $period], ['عدد الإشعارات', $ret['count']], ['الإجمالي', number_format($ret['total'], 2).' ر.س'],
                    ['منها الضريبة', number_format($ret['vat'], 2).' ر.س']],
                'كل إشعار دائن مربوط برقم فاتورته الأصلية.', $this->returnDocs($store, $returns, $invoiceNumbers, $zatcaByReturn));
            $add('03-الإشعارات-الدائنة/الإشعارات-الدائنة.pdf', $file);
        }

        // ---- 04 sales workbook
        $progress(82, 'ملف المبيعات');
        $register[] = [];
        $register[] = ['الإجمالي', '', $t['count'].' فاتورة', '', '', '', '', '', '', self::money($t['gross']), self::money($t['discount']),
            self::money($t['net']), '', self::money($t['vat']), self::money($t['total']), '', '', '', ''];
        $dayRows = [['التاريخ', 'عدد الفواتير', 'الصافي قبل الضريبة', 'الضريبة', 'الإجمالي', 'الخصومات', 'نقداً', 'شبكة', 'تحويل/إلكتروني', 'آجل', 'مدفوع مسبقاً', 'المرتجعات', 'صافي اليوم']];
        foreach ($days as $day => $d) {
            $tend = $this->tenders($store, $day);
            $dayRows[] = [$day, $d['n'], self::money($d['net']), self::money($d['vat']), self::money($d['total']), self::money($d['disc']),
                self::money($tend['1101']), self::money($tend['1102']), self::money($tend['1103']), self::money($tend['1104']), self::money($tend['2102']), self::money($d['ret']), self::money($d['total'] - $d['ret'])];
        }
        $methodRows = [['طريقة الدفع', 'عدد الفواتير', 'المبلغ', 'النسبة']];
        foreach ($methods as $m => $x) {
            $methodRows[] = [self::METHODS[$m] ?? $m, $x['n'], self::money($x['v']), $t['total'] > 0 ? round(100 * $x['v'] / $t['total'], 1).'%' : '0%'];
        }
        $staffRows = [['الموظف', 'عدد الفواتير', 'المبيعات شامل الضريبة', 'منها الضريبة', 'متوسط الفاتورة']];
        foreach ($staff as $s => $x) {
            $staffRows[] = [$s, $x['n'], self::money($x['v']), self::money($x['vat']), self::money($x['n'] ? $x['v'] / $x['n'] : 0)];
        }
        uasort($products, fn ($a, $b) => $b['v'] <=> $a['v']);
        $prodRows = [['الصنف', 'الكمية المباعة', 'قيمة المبيعات', 'عدد الفواتير']];
        foreach ($products as $name => $x) {
            $prodRows[] = [$name, $x['q'], self::money($x['v']), $x['n']];
        }
        $cancelRows = [['التاريخ والوقت', 'الرقم', 'الإجمالي', 'ملاحظة']];
        foreach ($cancelled as $c) {
            $cancelRows[] = [$c->issued_at?->copy()->timezone(self::TZ)->format('Y-m-d H:i:s') ?? '', (string) $c->number, self::money((float) $c->total), 'ملغاة — غير محسوبة في المبيعات'];
        }
        $addString('04-المبيعات/سجل-المبيعات.xlsx', PartnerXlsx::build([
            'سجل الفواتير' => $register, 'تفاصيل الأصناف' => $lines, 'المبيعات اليومية' => $dayRows, 'طرق الدفع' => $methodRows,
            'الموظفين' => $staffRows, 'الأصناف' => $prodRows, 'المرتجعات' => $retRows, 'الملغاة' => $cancelRows,
        ]));

        // ---- 05 journal and trial balance
        $progress(88, 'القيود المحاسبية');
        $chart = [['رقم الحساب', 'اسم الحساب', 'النوع']];
        foreach (self::ACCOUNTS as $acc => $name) {
            $chart[] = [$acc, $name, match (((string) $acc)[0]) { '1' => 'أصول', '2' => 'خصوم', '4' => 'إيرادات', default => 'مصروفات' }];
        }
        $addString('05-القيود-المحاسبية/دفتر-اليومية-وميزان-المراجعة.xlsx', PartnerXlsx::build([
            'دفتر اليومية' => $journal, 'ميزان المراجعة' => $tbRows, 'دليل الحسابات' => $chart,
        ]));

        // ---- 06 e-invoicing, 07 shifts and expenses
        $addString('06-الفوترة-الإلكترونية/حالة-المستندات-لدى-الهيئة.xlsx', PartnerXlsx::build([
            'المستندات' => $einv,
            'الملخص' => [['الحالة', 'العدد'], ['مُبلّغ عنها (مبسطة)', $zStat['reported'] ?? 0], ['معتمدة (ضريبية)', $zStat['cleared'] ?? 0],
                ['بانتظار الإرسال', $zStat['pending'] ?? 0], ['مرفوضة', $zStat['rejected'] ?? 0]],
        ]));
        $shiftRows = [['الموظف', 'فتح', 'إغلاق', 'النقد الافتتاحي', 'النقد المتوقع', 'النقد المعدود', 'الفرق', 'ملاحظة']];
        if (Schema::hasTable('cashier_shifts')) {
            foreach (DB::table('cashier_shifts')->where('store_id', $store->id)->whereBetween('opened_at', [$from, $to])->orderBy('opened_at')->get() as $s) {
                $diff = $s->counted_cash !== null && $s->expected_cash !== null ? (float) $s->counted_cash - (float) $s->expected_cash : null;
                $shiftRows[] = [(string) $s->staff_name, Carbon::parse($s->opened_at, 'UTC')->timezone(self::TZ)->format('Y-m-d H:i'),
                    $s->closed_at ? Carbon::parse($s->closed_at, 'UTC')->timezone(self::TZ)->format('Y-m-d H:i') : 'مفتوحة',
                    self::money((float) $s->opening_cash), $s->expected_cash !== null ? self::money((float) $s->expected_cash) : '',
                    $s->counted_cash !== null ? self::money((float) $s->counted_cash) : '', $diff !== null ? self::money($diff) : '', (string) $s->note];
            }
        }
        $addString('07-الورديات-والمصروفات/الورديات-والمصروفات.xlsx', PartnerXlsx::build(['الورديات' => $shiftRows, 'المصروفات' => $expRows]));

        // ---- 08 purchases, 09 expenses: every photo with its details, oldest to newest
        $progress(90, 'فواتير المشتريات والمصروفات');
        $svc = app(\App\Services\App\CashierBillService::class);
        foreach (['purchase' => ['08-المشتريات', 'فواتير-المشتريات', 'فواتير المشتريات'], 'expense' => ['09-المصروفات', 'إيصالات-المصروفات', 'إيصالات المصروفات']] as $kind => [$dir, $fileName, $label]) {
            $group = $bills->where('status', 'approved')->where('kind', $kind)->values();
            if ($group->isEmpty()) {
                continue;
            }
            $items = (function () use ($group, $svc, $work, $billCats) {
                foreach ($group as $b) {
                    $bytes = $svc->photoBytes($b);
                    $img = null;
                    if ($bytes !== null) {
                        $img = $work.'/b'.$b->id.'.'.(pathinfo((string) $b->photo_path, PATHINFO_EXTENSION) ?: 'jpg');
                        file_put_contents($img, $bytes);
                    }
                    yield ['rows' => [
                        ['التاريخ والوقت', Carbon::parse($b->invoice_at, 'UTC')->timezone(self::TZ)->format('Y-m-d H:i:s')],
                        ['المورد', trim(($b->supplier_name ?? '').($b->supplier_vat ? ' — الرقم الضريبي '.$b->supplier_vat : ''))],
                        ['البند', ($billCats[$b->category] ?? $b->category).($b->invoice_number ? ' • فاتورة '.$b->invoice_number : '')],
                        ['المبالغ', 'الصافي '.number_format((float) $b->total - (float) $b->vat_amount, 2).' • الضريبة '.number_format((float) $b->vat_amount, 2)
                            .' • الإجمالي '.number_format((float) $b->total, 2).' ر.س'],
                        ['التوثيق', 'سجّلها '.$b->created_by_name.' ('.($b->captured_via === 'gallery' ? 'من الصور' : 'بالكاميرا').') • اعتمدها '.$b->decided_by_name
                            .' • بصمة الصورة '.substr((string) $b->photo_sha256, 0, 16)],
                    ], 'image' => $img];
                    if ($img) {
                        register_shutdown_function(fn () => @unlink($img));
                    }
                }
            })();
            $file = $work.'/'.$kind.'.pdf';
            $sum = (float) $group->sum('total');
            $pdf->photos($file, $label.' — '.$shop.' — '.$period,
                [['المنشأة', $shop], ['الفترة', $period], ['العدد', $group->count()], ['الإجمالي', number_format($sum, 2).' ر.س'],
                    ['الترتيب', 'حسب تاريخ ووقت الفاتورة، من الأقدم للأحدث']],
                'كل فاتورة هنا صورتها الأصلية كما صُوّرت في المحل، مع من سجّلها ومن اعتمدها.', $items);
            $add($dir.'/'.$fileName.'.pdf', $file);
        }
        if ($bills->isNotEmpty()) {
            $addString('08-المشتريات/المشتريات-والمصروفات.xlsx', PartnerXlsx::build([
                'المعتمدة' => $billRows, 'غير محسوبة' => $pendingRows,
                'الملخص' => [['البند', 'المبلغ'], ['المشتريات', self::money($in['purchases'])], ['المصروفات', self::money($in['expenses'])],
                    ['صافي المشتريات الخاضعة للضريبة (الخانة 7)', self::money($in['net'])], ['ضريبة المدخلات القابلة للخصم', self::money($in['vat'])]],
            ]));
        }

        // ---- 01 VAT return (Excel + PDF) and 00 summary
        $progress(93, 'نموذج الإقرار الضريبي');
        $steps = [['الخطوة', 'ماذا تفعل'],
            ['1', 'ادخل بوابة هيئة الزكاة والضريبة والجمارك ← الضرائب غير المباشرة ← ضريبة القيمة المضافة ← تقديم الإقرار.'],
            ['2', 'انسخ أرقام الخانة 1 من ورقة «نموذج الإقرار» (المبلغ، التعديلات، الضريبة) كما هي.'],
            ['3', 'انسخ الخانة 7 (المشتريات) كما هي؛ هي من فواتير الموردين المعتمدة. لو عندك فواتير شراء ما صوّرتها أضفها قبل التقديم.'],
            ['4', 'راجع ورقة «الفحوصات» قبل الإرسال، ثم احفظ رقم الإقرار وإيصال السداد مع هذا الملف.'],
            ['ملاحظة', 'هذا الملف يجهز الأرقام ولا يرسل الإقرار للهيئة؛ أنت المسؤول عن مراجعته وتقديمه.']];
        $addString('01-إقرار-ضريبة-القيمة-المضافة/نموذج-الإقرار.xlsx', PartnerXlsx::build([
            'نموذج الإقرار' => $vatReturn, 'الفحوصات' => $checks, 'طريقة التقديم' => $steps,
        ]));
        $file = $work.'/vat.pdf';
        $pdf->table($file, 'إقرار ضريبة القيمة المضافة — '.$shop, [
            ['المنشأة', $shop], ['الرقم الضريبي', $registered ? $vatNo : 'غير مسجلة'], ['فترة الإقرار', $period],
            ['ضريبة المبيعات', number_format($box1Vat, 2).' ر.س'], ['ضريبة المشتريات', number_format($in['vat'], 2).' ر.س'],
            ['صافي الضريبة', number_format($netDue, 2).' ر.س'],
        ], array_map(fn ($r) => array_slice($r, 0, 5), $vatReturn),
            'الأرقام محسوبة من الفواتير والإشعارات الدائنة الأصلية. ضريبة المشتريات تُضاف من فواتير الشراء قبل التقديم.');
        $add('01-إقرار-ضريبة-القيمة-المضافة/نموذج-الإقرار.pdf', $file);

        $progress(96, 'الملخص');
        $summary = [
            'invoices' => $t['count'], 'tax_invoices' => $t['tax_count'], 'net' => self::money($t['net']), 'vat' => self::money($t['vat']),
            'total' => self::money($t['total']), 'returns' => $ret['count'], 'returns_total' => self::money($ret['total']),
            'output_vat' => $box1Vat, 'input_vat' => self::money($in['vat']), 'vat_due' => $netDue,
            'purchases' => self::money($in['purchases']), 'expenses' => self::money($expTotal + $in['expenses']), 'balanced' => $balanced,
            'bills_pending' => $in['pending'],
            'zatca_rejected' => (int) ($zStat['rejected'] ?? 0), 'zatca_pending' => (int) ($zStat['pending'] ?? 0),
        ];
        $file = $work.'/summary.pdf';
        $pdf->table($file, 'الملف الضريبي والمحاسبي — '.$shop, [
            ['المنشأة', $shop], ['الرقم الضريبي', $registered ? $vatNo : 'غير مسجلة'], ['الفترة', $period],
            ['عدد الفواتير', $t['count'].' (منها '.$t['simplified'].' مبسطة و'.$t['standard'].' ضريبية)'],
            ['المبيعات قبل الضريبة', number_format($t['net'], 2).' ر.س'], ['ضريبة المبيعات', number_format($t['vat'], 2).' ر.س'],
            ['الإجمالي شامل الضريبة', number_format($t['total'], 2).' ر.س'],
            ['المرتجعات (إشعارات دائنة)', $ret['count'].' — '.number_format($ret['total'], 2).' ر.س'],
            ['ضريبة المبيعات (الخانة 1)', number_format($box1Vat, 2).' ر.س'],
            ['ضريبة المشتريات القابلة للخصم (الخانة 7)', number_format($in['vat'], 2).' ر.س'],
            ['صافي الضريبة المستحقة', number_format($netDue, 2).' ر.س'],
            ['المشتريات المعتمدة', number_format($in['purchases'], 2).' ر.س'],
            ['المصروفات', number_format($expTotal + $in['expenses'], 2).' ر.س'],
            ['ميزان المراجعة', $balanced ? 'متوازن' : 'غير متوازن'],
        ], $checks, 'أُعد هذا الملف من السجلات الأصلية في زاد سينك بتاريخ '.now(self::TZ)->toDateTimeString().' بواسطة '.$actor.'.');
        $add('00-الملخص/ملخص-الفترة.pdf', $file);

        $readme = "الملف الضريبي والمحاسبي — {$shop}\n"
            .($registered ? "الرقم الضريبي: {$vatNo}\n" : '')
            ."الفترة: {$period} (بتوقيت الرياض)\n\n"
            ."00-الملخص: الفترة في صفحة واحدة مع الفحوصات.\n"
            ."01-إقرار-ضريبة-القيمة-المضافة: الأرقام خانة بخانة مثل نموذج الهيئة، وطريقة التقديم.\n"
            ."02-الفواتير: كل الفواتير في ملف واحد مرتبة بالدقيقة من الأقدم للأحدث، كل فاتورة بباركود الهيئة.\n"
            ."03-الإشعارات-الدائنة: المرتجعات، كل إشعار مربوط بفاتورته.\n"
            ."04-المبيعات: سجل الفواتير، تفاصيل الأصناف، المبيعات اليومية، طرق الدفع، الموظفين، الأصناف، المرتجعات، الملغاة.\n"
            ."05-القيود-المحاسبية: دفتر اليومية (مدين/دائن)، ميزان المراجعة، دليل الحسابات.\n"
            ."06-الفوترة-الإلكترونية: حالة كل مستند لدى الهيئة (UUID، العداد، البصمة).\n"
            ."07-الورديات-والمصروفات.\n"
            ."08-المشتريات و09-المصروفات: صور فواتير الموردين وإيصالات المصروفات المعتمدة مرتبة بالوقت، وملف Excel لها.\n\n"
            ."الملف يجهز الأرقام ولا يرسل الإقرار للهيئة. الإيصالات المجمّعة للعملاء ليست مستندات ضريبية ولا تدخل الملف.\n"
            ."الفهرس.json فيه بصمة SHA-256 لكل ملف للتحقق من سلامته.\n";
        $addString('اقرأني.txt', $readme);
        $zip->addFromString('الفهرس.json', json_encode(['shop' => $shop, 'vat_number' => $vatNo ?: null, 'from' => $fromLocal->toDateString(),
            'to' => $toLocal->toDateString(), 'generated_at' => now(self::TZ)->toIso8601String(), 'summary' => $summary, 'files' => $manifest],
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $files = count($manifest) + 1;
        $zip->close();
        foreach ($temp as $f) {
            @unlink($f);
        }
        @rmdir($work);
        $name = 'zad-tax-file-'.$store->id.'-'.$fromLocal->format('Ymd').'-'.$toLocal->format('Ymd').'.zip';

        return ['path' => $zipPath, 'name' => $name, 'files' => $files, 'bytes' => (int) filesize($zipPath),
            'sha256' => hash_file('sha256', $zipPath), 'summary' => $summary];
    }

    /** What the sales of one day were paid with, by journal account. */
    private function tenders(Store $store, string $day): array
    {
        $from = Carbon::parse($day, self::TZ)->startOfDay()->utc();
        $to = Carbon::parse($day, self::TZ)->endOfDay()->utc();
        $out = ['1101' => 0.0, '1102' => 0.0, '1103' => 0.0, '1104' => 0.0, '2102' => 0.0];
        foreach (SaleReceipt::query()->where('store_id', $store->id)->where('status', '!=', 'cancelled')->whereBetween('issued_at', [$from, $to])
            ->groupBy('payment_method')->selectRaw('payment_method, SUM(total) as v')->get() as $row) {
            $out[self::methodGroup($row->payment_method)] += (float) $row->v;
        }

        return $out;
    }

    private function refundTenders(Store $store, string $day): array
    {
        $from = Carbon::parse($day, self::TZ)->startOfDay()->utc();
        $to = Carbon::parse($day, self::TZ)->endOfDay()->utc();
        $out = ['1101' => 0.0, '1102' => 0.0, '1103' => 0.0, '1104' => 0.0, '2102' => 0.0];
        foreach (DB::table('sale_returns')->where('store_id', $store->id)->whereBetween('issued_at', [$from, $to])
            ->groupBy('refund_method')->selectRaw('refund_method, SUM(total) as v')->get() as $row) {
            $out[self::methodGroup($row->refund_method)] += (float) $row->v;
        }

        return array_filter($out, fn ($v) => $v != 0.0);
    }

    private static function zatcaLabel(?string $s): string
    {
        return ['reported' => 'مُبلّغ عنها', 'cleared' => 'معتمدة', 'pending' => 'بانتظار الإرسال', 'rejected' => 'مرفوضة'][$s] ?? (string) $s;
    }

    private static function short(mixed $json): string
    {
        if ($json === null || $json === '') {
            return '';
        }
        $v = is_string($json) ? json_decode($json, true) : $json;
        if (! is_array($v) || $v === []) {
            return '';
        }

        return mb_substr(collect($v)->map(fn ($x) => is_array($x) ? ($x['message'] ?? json_encode($x, JSON_UNESCAPED_UNICODE)) : (string) $x)->implode(' | '), 0, 300);
    }

    /** Receipts in the tile shape PartnerArchivePdf draws. */
    private function receiptDocs(Store $store, array $ids, $zatcaByReceipt): \Generator
    {
        $receipts = app(\App\Services\SaleReceiptService::class);
        $seller = (string) ($store->tax_trade_name ?: $store->name_ar);
        foreach (array_chunk($ids, 300) as $chunk) {
            foreach (SaleReceipt::query()->whereIn('id', $chunk)->orderBy('issued_at')->orderBy('id')->get() as $r) {
                $tax = $receipts->taxPayload($r);
                $z = $zatcaByReceipt->get($r->id);
                $method = (string) ($r->payment_method ?? 'other');
                yield [[
                    'agency' => false, 'title' => $tax['title'] ?? 'فاتورة بيع', 'seller' => $seller, 'fl' => null,
                    'vat_number' => $tax['seller_vat_number'] ?? null, 'number' => $r->number,
                    'issued_local' => $r->issued_at?->copy()->timezone(self::TZ), 'cashier' => $r->staff_name ?: 'المالك',
                    'method_label' => self::METHODS[$method] ?? $method,
                    'items' => collect((array) $r->items)->map(fn ($i) => ['name' => (string) ($i['name'] ?? ''), 'qty' => (int) ($i['quantity'] ?? $i['qty'] ?? 1),
                        'total' => round((float) ($i['quantity'] ?? $i['qty'] ?? 1) * (float) ($i['unit_price'] ?? $i['price'] ?? 0), 2)])->all(),
                    'before_tax' => $tax ? (float) $tax['net'] : (float) $r->total, 'discount' => (float) $r->discount,
                    'vat' => $tax ? (float) $tax['vat'] : null, 'total' => (float) $r->total,
                    'qr' => $z->qr ?? ($tax['qr'] ?? ''), 'partner' => ['legal' => $seller, 'name' => $seller],
                    'buyer' => $r->customer_name ?? null, 'buyer_vat' => $r->customer_vat_number ?? null,
                ], $z ? 'الفوترة الإلكترونية: '.self::zatcaLabel($z->status).' • ICV '.$z->icv : null];
            }
        }
    }

    private function returnDocs(Store $store, $returns, $invoiceNumbers, $zatcaByReturn): \Generator
    {
        $seller = (string) ($store->tax_trade_name ?: $store->name_ar);
        foreach ($returns as $x) {
            $vat = (float) $x->vat_amount;
            $z = $zatcaByReturn->get($x->id);
            $items = json_decode((string) $x->items, true) ?: [];
            yield [[
                'agency' => false, 'title' => $vat > 0 ? 'إشعار دائن ضريبي' : 'إشعار دائن', 'seller' => $seller, 'fl' => null,
                'vat_number' => $vat > 0 ? $store->vat_number : null, 'number' => $x->number,
                'issued_local' => Carbon::parse($x->issued_at, 'UTC')->timezone(self::TZ), 'cashier' => $x->staff_name,
                'method_label' => 'استرداد: '.(self::METHODS[$x->refund_method] ?? $x->refund_method),
                'items' => collect($items)->map(fn ($i) => ['name' => (string) ($i['name'] ?? ''), 'qty' => (int) ($i['quantity'] ?? $i['qty'] ?? 1),
                    'total' => round((float) ($i['quantity'] ?? $i['qty'] ?? 1) * (float) ($i['unit_price'] ?? $i['price'] ?? 0), 2)])->all(),
                'before_tax' => (float) $x->total - $vat, 'discount' => (float) $x->discount, 'vat' => $vat > 0 ? $vat : null,
                'total' => (float) $x->total, 'qr' => $z->qr ?? '', 'partner' => ['legal' => $seller, 'name' => $seller],
                'buyer' => null, 'buyer_vat' => null,
            ], 'على الفاتورة '.($invoiceNumbers[$x->sale_receipt_id] ?? '').' • السبب: '.mb_substr((string) $x->reason, 0, 80)];
        }
    }
}
