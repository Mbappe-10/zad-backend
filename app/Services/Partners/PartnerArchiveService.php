<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerSale;
use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * P4 «الأرشيف المالي والمحاسبي» — what a partner hands to its accountant and to ZATCA.
 *
 * The records stay in the database; the archive is a file built from them. A partner asks for a period, the
 * scheduler builds it in the background (progress shown), the ZIP is kept on R2 for a limited time and then
 * deleted. Rebuilding the same period gives the same documents because every invoice is frozen when issued.
 *
 * Layout: 00-الملخص, 01-الأسر/<family - contract>/ (contract PDF, every invoice tiled with its QR, credit notes,
 * sales workbook), 02-مبيعات-الشريك (the partner's own cashier sales, company invoices included),
 * 03-التسويات, 04-التقارير, plus a manifest with the SHA-256 of every file. Merged customer receipts are not
 * tax documents and are never included.
 */
class PartnerArchiveService
{
    public const SCOPES = ['month' => 1, 'quarter' => 3, 'half' => 6, 'year' => 12];

    public const TZ = 'Asia/Riyadh';

    /** Invoices per PDF volume: bounded memory and time for families with thousands of invoices. */
    public const VOLUME = 2000;

    public function __construct(
        private readonly PartnerTaxCalculatorService $tax,
        private readonly PartnerClosingService $closings,
        private readonly PartnerSettings $settings,
    ) {}

    // ------------------------------------------------------------------ periods

    /**
     * The calendar period containing $month (Riyadh time): that month, its quarter, its half-year or its year.
     * Without a month it is the current one. A period that has not ended yet stops at the current moment.
     *
     * @return array{0: Carbon, 1: Carbon} Riyadh-time bounds
     */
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

    /** The quarter before the one $at falls in (what the automatic archive prepares). */
    public function previousQuarter(?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy()->timezone(self::TZ)->startOfMonth()->subMonthsNoOverflow(3);

        return $this->range('quarter', $at->format('Y-m'));
    }

    // ------------------------------------------------------------------ jobs

    public function ready(): bool
    {
        return Schema::hasTable('partner_archive_jobs');
    }

    /** Queues an archive (or returns the same one already waiting). */
    public function request(PartnerAccount $partner, string $scope, ?string $month, array $parts, string $actor, bool $auto = false): object
    {
        [$from, $to] = $this->range($scope, $month);
        $parts = array_values(array_unique($parts));
        sort($parts);
        $same = DB::table('partner_archive_jobs')->where('partner_account_id', $partner->id)
            ->where('from', $from->toDateString())->where('to', $to->toDateString())->where('auto', $auto)
            ->whereIn('status', ['queued', 'running'])->get()
            ->first(fn ($j) => json_decode((string) $j->parts, true) === ($parts ?: null));
        if ($same) {
            return $same;
        }
        $id = DB::table('partner_archive_jobs')->insertGetId([
            'partner_account_id' => $partner->id, 'scope' => $scope, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'parts' => $parts ? json_encode($parts) : null, 'auto' => $auto, 'status' => 'queued', 'progress' => 0,
            'stage' => 'في الطابور', 'requested_by_name' => mb_substr($actor, 0, 120), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('partner_archive_jobs')->find($id);
    }

    /** Builds waiting archives, one at a time, oldest first. Called by the scheduler, never by a web request. */
    public function work(int $max = 1): int
    {
        if (! $this->ready()) {
            return 0;
        }
        // A job a crashed worker left "running" for over an hour goes back to the queue.
        DB::table('partner_archive_jobs')->where('status', 'running')->where('started_at', '<', now()->subHour())
            ->update(['status' => 'queued', 'stage' => 'إعادة المحاولة', 'updated_at' => now()]);
        $done = 0;
        while ($done < $max) {
            $job = DB::table('partner_archive_jobs')->where('status', 'queued')->orderBy('id')->first();
            if (! $job) {
                break;
            }
            $claimed = DB::table('partner_archive_jobs')->where('id', $job->id)->where('status', 'queued')
                ->update(['status' => 'running', 'started_at' => now(), 'progress' => 1, 'stage' => 'بدأ التجهيز', 'updated_at' => now()]);
            if (! $claimed) {
                continue;
            }
            $this->run($job);
            $done++;
        }

        return $done;
    }

    private function run(object $job): void
    {
        $partner = PartnerAccount::query()->find($job->partner_account_id);
        $tmp = null;
        try {
            abort_if($partner === null, 404);
            $from = Carbon::parse($job->from, self::TZ)->startOfDay();
            $to = Carbon::parse($job->to, self::TZ)->endOfDay();
            $now = now(self::TZ);
            if ($to->greaterThan($now)) {
                $to = $now;
            }
            $progress = function (int $pct, string $stage) use ($job): void {
                DB::table('partner_archive_jobs')->where('id', $job->id)->update(['progress' => max(1, min(99, $pct)), 'stage' => mb_substr($stage, 0, 160), 'updated_at' => now()]);
            };
            $built = $this->buildZip($partner, $from, $to, json_decode((string) $job->parts, true) ?: [], $job->requested_by_name ?: 'زاد سينك', $progress);
            $tmp = $built['path'];
            $progress(99, 'حفظ الملف');
            $disk = $this->disk();
            $path = 'archives/partner-'.$partner->id.'/'.$job->id.'-'.$built['ascii_name'];
            $stream = fopen($tmp, 'rb');
            Storage::disk($disk)->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            $days = max(1, (int) $this->settings->number('archiveFileRetentionDays'));
            DB::table('partner_archive_jobs')->where('id', $job->id)->update([
                'status' => 'ready', 'progress' => 100, 'stage' => 'جاهز للتنزيل', 'disk' => $disk, 'path' => $path,
                'file_name' => $built['name'], 'files' => $built['files'], 'bytes' => $built['bytes'], 'sha256' => $built['sha256'],
                'finished_at' => now(), 'expires_at' => now()->addDays($days), 'error' => null, 'updated_at' => now(),
            ]);
            DB::table('partner_archive_exports')->insert([
                'partner_account_id' => $partner->id, 'scope' => $job->scope, 'from' => $job->from, 'to' => $job->to,
                'files' => $built['files'], 'bytes' => $built['bytes'], 'sha256' => $built['sha256'],
                'created_by_name' => $job->requested_by_name ?: 'زاد سينك', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->notifyReady($partner, DB::table('partner_archive_jobs')->find($job->id));
        } catch (\Throwable $e) {
            Log::error('partner archive failed', ['job' => $job->id, 'error' => $e->getMessage()]);
            DB::table('partner_archive_jobs')->where('id', $job->id)->update([
                'status' => 'failed', 'stage' => 'تعذر التجهيز', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now(), 'updated_at' => now(),
            ]);
        } finally {
            if ($tmp && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** R2 when it is configured (the contracts bucket, under archives/), the private local disk otherwise. */
    public function disk(): string
    {
        return trim((string) config('filesystems.disks.r2_contracts.bucket')) !== '' && trim((string) config('filesystems.disks.r2_contracts.endpoint')) !== ''
            ? 'r2_contracts' : 'local';
    }

    /** A short-lived signed link on R2, or null when the file must be streamed by the API. */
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
            Log::warning('archive signed link failed', ['job' => $job->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function recordDownload(object $job, string $actor): void
    {
        DB::table('partner_archive_jobs')->where('id', $job->id)->update([
            'first_downloaded_at' => $job->first_downloaded_at ?? now(), 'last_downloaded_at' => now(),
            'last_downloaded_by' => mb_substr($actor, 0, 120), 'download_count' => DB::raw('download_count + 1'), 'updated_at' => now(),
        ]);
    }

    /** Deletes archive files past their keep date. The records they were built from are untouched. */
    public function expire(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $n = 0;
        foreach (DB::table('partner_archive_jobs')->where('status', 'ready')->where('expires_at', '<', now())->limit(500)->get() as $job) {
            try {
                if ($job->path && str_starts_with($job->path, 'archives/')) {
                    Storage::disk($job->disk ?: 'local')->delete($job->path);
                }
                DB::table('partner_archive_jobs')->where('id', $job->id)->update(['status' => 'expired', 'stage' => 'انتهت مدة حفظ الملف', 'updated_at' => now()]);
                $n++;
            } catch (\Throwable $e) {
                Log::warning('archive expiry failed', ['job' => $job->id, 'error' => $e->getMessage()]);
            }
        }
        // Failed and never-claimed jobs older than a month are just noise.
        DB::table('partner_archive_jobs')->where('status', 'failed')->where('created_at', '<', now()->subDays(31))->update(['status' => 'expired', 'updated_at' => now()]);

        return $n;
    }

    /** The quarterly archive: queued once per partner for the quarter that just ended, only when it had activity. */
    public function queueQuarterly(?Carbon $at = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        [$from, $to] = $this->previousQuarter($at);
        $n = 0;
        foreach (PartnerAccount::query()->where('status', '!=', 'suspended')->get() as $partner) {
            $exists = DB::table('partner_archive_jobs')->where('partner_account_id', $partner->id)->where('auto', true)
                ->where('from', $from->toDateString())->where('to', $to->toDateString())->exists();
            if ($exists || ! $this->hadActivity($partner, $from, $to)) {
                continue;
            }
            $this->request($partner, 'quarter', $from->format('Y-m'), [], 'زاد سينك (تلقائي)', true);
            $n++;
        }

        return $n;
    }

    private function hadActivity(PartnerAccount $partner, Carbon $from, Carbon $to): bool
    {
        $f = $from->copy()->utc();
        $t = $to->copy()->utc();
        if (DB::table('partner_sales')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$f, $t])->exists()) {
            return true;
        }
        $store = $this->store($partner);

        return $store !== null && SaleReceipt::query()->where('store_id', $store->id)->whereBetween('issued_at', [$f, $t])->exists();
    }

    private function notifyReady(PartnerAccount $partner, object $job): void
    {
        try {
            $title = $job->auto ? 'أرشيفك المالي للربع جاهز' : 'أرشيفك المالي جاهز';
            $body = 'أرشيف الفترة من '.$job->from.' إلى '.$job->to.' جاهز للتنزيل من «الأرشيف المالي والمحاسبي»'
                .($job->auto ? '، مرتب لمحاسبك ولإقرار هيئة الزكاة والضريبة والجمارك' : '')
                .'. نزّله واحفظه عندك؛ يبقى الملف متاحاً حتى '.Carbon::parse($job->expires_at)->timezone(self::TZ)->toDateString().'.';
            $users = \App\Models\AppProfile::query()->where('productive_family_id', $partner->productive_family_id)->pluck('user_id');
            if (Schema::hasTable('partner_members')) {
                $users = $users->merge(DB::table('partner_members')->where('partner_account_id', $partner->id)->where('status', 'active')->pluck('user_id')->filter());
            }
            foreach ($users->unique() as $userId) {
                DB::table('in_app_notifications')->insertOrIgnore([
                    'user_id' => $userId, 'type' => 'transactional', 'locale' => 'ar', 'title' => $title, 'body' => mb_substr($body, 0, 1000),
                    'data' => json_encode(['archive_job_id' => $job->id, 'open' => 'partner_archive'], JSON_UNESCAPED_UNICODE),
                    'idempotency_key' => hash('sha256', 'partner-archive|'.$job->id.'|'.$userId), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Database times are UTC; clients get ISO-8601 so they can show Riyadh time. */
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
            'requested_by' => $j->requested_by_name, 'created_at' => $this->iso($j->created_at), 'finished_at' => $this->iso($j->finished_at),
            'expires_at' => $this->iso($j->expires_at), 'download_count' => (int) $j->download_count,
            'first_downloaded_at' => $this->iso($j->first_downloaded_at), 'last_downloaded_at' => $this->iso($j->last_downloaded_at ?? null),
            'last_downloaded_by' => $j->last_downloaded_by,
            'error' => $j->status === 'failed' ? 'تعذر تجهيز الأرشيف. اطلبه مرة ثانية، ولو تكرر تواصل مع الدعم.' : null,
        ];
    }

    // ------------------------------------------------------------------ building

    private function store(PartnerAccount $partner): ?Store
    {
        return $partner->productive_family_id ? Store::query()->where('productive_family_id', $partner->productive_family_id)->first() : null;
    }

    private static function safe(string $name): string
    {
        $name = trim(preg_replace('/[\/\\\\:*?"<>|\x00-\x1F]+/u', '-', $name));

        return mb_substr($name !== '' ? $name : 'x', 0, 80);
    }

    /**
     * Builds the archive ZIP on local disk. Synchronous: only the scheduler (or a small test) calls it.
     *
     * @param callable(int, string): void|null $progress
     * @return array{path: string, name: string, ascii_name: string, files: int, bytes: int, sha256: string}
     */
    public function buildZip(PartnerAccount $partner, Carbon $fromLocal, Carbon $toLocal, array $parts, string $actor, ?callable $progress = null): array
    {
        @set_time_limit(0);
        $want = fn (string $p) => $parts === [] || in_array($p, $parts, true);
        $progress ??= function (): void {};
        $from = $fromLocal->copy()->utc();
        $to = $toLocal->copy()->utc();
        $work = sys_get_temp_dir().'/zad-archive-'.bin2hex(random_bytes(6));
        @mkdir($work, 0775, true);
        $zipPath = $work.'.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $manifest = [];
        $tempFiles = [];
        $add = function (string $name, string $file) use ($zip, &$manifest, &$tempFiles): void {
            $zip->addFile($file, $name);
            // PDFs and workbooks are already compressed: storing them saves CPU for nothing lost.
            if (preg_match('/\.(pdf|xlsx|png|jpe?g)$/i', $name)) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
            $manifest[$name] = hash_file('sha256', $file);
            $tempFiles[] = $file;
        };
        $addString = function (string $name, string $content) use ($add, $work): void {
            $file = $work.'/'.bin2hex(random_bytes(8));
            file_put_contents($file, $content);
            $add($name, $file);
        };
        $pdf = app(PartnerArchivePdf::class);
        $set = PartnerAgencyInvoiceService::settings($partner);
        $period = $fromLocal->toDateString().' إلى '.$toLocal->toDateString();
        $partnerName = $set['legal'] ?: $set['name'];

        // ---- which families appear: any with documents in the period or a contract signed by its end.
        $families = DB::table('partner_families')->where('partner_account_id', $partner->id)->get()->keyBy('id');
        $contracts = DB::table('partner_agency_signatures')->where('partner_account_id', $partner->id)
            ->where('signed_at', '<=', $to)->orderBy('id')->get()->groupBy('partner_family_id');
        $saleCounts = DB::table('partner_sales')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to])
            ->groupBy('partner_family_id')->selectRaw('partner_family_id, COUNT(*) as n')->pluck('n', 'partner_family_id');
        $returnFamilies = DB::table('partner_returns')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to])
            ->distinct()->pluck('partner_family_id');
        $familyIds = collect($saleCounts->keys())->merge($returnFamilies)->merge($contracts->keys())->unique()
            ->filter(fn ($id) => $families->has($id))->sortBy(fn ($id) => $families[$id]->store_name)->values();
        $totalInvoices = max(1, (int) $saleCounts->sum());
        $doneInvoices = 0;
        $summary = [];

        $progress(2, 'تجهيز ملفات الأسر');
        foreach ($familyIds as $fid) {
            $f = $families[$fid];
            $famContracts = $contracts[$fid] ?? collect();
            $latest = $famContracts->last();
            $dir = '01-الأسر/'.self::safe($f->store_name.($latest ? ' - '.$latest->contract_number : '')).'/';
            if ($want('contracts')) {
                foreach ($famContracts as $c) {
                    $file = $work.'/c'.$c->id.'.pdf';
                    $pdf->contract($file, $c, $f->store_name);
                    $add($dir.'العقد-'.self::safe($c->contract_number).'.pdf', $file);
                }
            }
            $stats = $this->familyStats($partner, (int) $fid, $from, $to);
            $summary[] = [$f->store_name, $latest->contract_number ?? '—', (string) ($f->fl_number ?? ''),
                ($f->tax_status ?? '') === 'registered' ? (string) ($f->vat_number ?? 'مسجلة') : 'غير مسجلة',
                $stats['invoices'], $stats['gross'], $stats['vat'], $stats['returns'], round($stats['gross'] - $stats['returns'], 2),
                $stats['commission'], $stats['family_due'], $stats['zad']];

            if ($want('invoices')) {
                $ids = DB::table('partner_sales')->where('partner_account_id', $partner->id)->where('partner_family_id', $fid)
                    ->whereBetween('created_at', [$from, $to])->orderBy('sequence')->pluck('id');
                $volumes = $ids->chunk(self::VOLUME)->values();
                $cover = [
                    ['الأسرة (البائع)', $f->store_name], ['المسؤول عن الحساب', $f->owner_name ?? ''], ['وثيقة العمل الحر', $f->fl_number ?? '—'],
                    ['الرقم الضريبي', ($f->tax_status ?? '') === 'registered' ? ($f->vat_number ?? '—') : 'غير مسجلة ضريبياً — فواتير وكالة بلا ضريبة'],
                    ['الوكيل', $partnerName], ['رقم عقد الوكالة', $latest->contract_number ?? '—'], ['الفترة', $period],
                    ['عدد الفواتير', $stats['invoices']], ['إجمالي المبيعات', number_format($stats['gross'], 2).' ر.س'],
                    ['منها ضريبة القيمة المضافة', number_format($stats['vat'], 2).' ر.س'], ['المرتجعات (إشعارات دائنة)', number_format($stats['returns'], 2).' ر.س'],
                    ['الصافي', number_format($stats['gross'] - $stats['returns'], 2).' ر.س'],
                ];
                if ($volumes->isEmpty()) {
                    $volumes = collect([collect()]);
                }
                foreach ($volumes as $v => $chunk) {
                    $suffix = $volumes->count() > 1 ? '-الجزء-'.($v + 1) : '';
                    $file = $work.'/i'.$fid.'-'.$v.'.pdf';
                    $title = 'فواتير '.$f->store_name.' — '.$period.($suffix ? ' — الجزء '.($v + 1).' من '.$volumes->count() : '');
                    $base = $doneInvoices;
                    $pdf->receipts($file, $title, $cover, 'كل فاتورة هنا نسخة من الفاتورة الأصلية المحفوظة في زاد سينك، مرتبة من الأقدم للأحدث.',
                        $this->saleDocs($partner, $chunk->all(), $set),
                        function (int $n) use (&$doneInvoices, $base, $totalInvoices, $progress, $f): void {
                            $doneInvoices = $base + $n;
                            $progress(2 + (int) floor(80 * $doneInvoices / $totalInvoices), 'فواتير '.$f->store_name.' ('.$doneInvoices.' من '.$totalInvoices.')');
                        });
                    $doneInvoices = $base + $chunk->count();
                    $add($dir.'الفواتير-والإيصالات'.$suffix.'.pdf', $file);
                }
                $returns = DB::table('partner_returns')->where('partner_account_id', $partner->id)->where('partner_family_id', $fid)
                    ->whereBetween('created_at', [$from, $to])->orderBy('sequence')->pluck('id');
                if ($returns->isNotEmpty()) {
                    $file = $work.'/r'.$fid.'.pdf';
                    $pdf->receipts($file, 'الإشعارات الدائنة — '.$f->store_name.' — '.$period,
                        [['الأسرة', $f->store_name], ['الفترة', $period], ['عدد الإشعارات', $returns->count()], ['الإجمالي', number_format($stats['returns'], 2).' ر.س']],
                        'كل إشعار دائن مربوط برقم فاتورته الأصلية.', $this->returnDocs($returns->all(), $set));
                    $add($dir.'الإشعارات-الدائنة.pdf', $file);
                }
            }
            if ($want('sales')) {
                $addString($dir.'المبيعات.xlsx', $this->familyWorkbook($partner, (int) $fid, $from, $to));
            }
        }

        // ---- 02: the partner's own cashier sales (its products, and company invoices sold in its name).
        $store = $this->store($partner);
        $own = ['count' => 0, 'total' => 0.0, 'vat' => 0.0];
        if ($store !== null && ($want('invoices') || $want('sales'))) {
            $progress(84, 'مبيعات كاشير الشريك');
            $receiptIds = SaleReceipt::query()->where('store_id', $store->id)->whereBetween('issued_at', [$from, $to])->orderBy('id')->pluck('id');
            $own['count'] = $receiptIds->count();
            $own['total'] = round((float) SaleReceipt::query()->whereIn('id', $receiptIds)->sum('total'), 2);
            $own['vat'] = Schema::hasColumn('sale_receipts', 'vat_amount') ? round((float) SaleReceipt::query()->whereIn('id', $receiptIds)->sum('vat_amount'), 2) : 0.0;
            if ($receiptIds->isNotEmpty() && $want('invoices')) {
                $volumes = $receiptIds->chunk(self::VOLUME)->values();
                foreach ($volumes as $v => $chunk) {
                    $suffix = $volumes->count() > 1 ? '-الجزء-'.($v + 1) : '';
                    $file = $work.'/own-'.$v.'.pdf';
                    $pdf->receipts($file, 'فواتير كاشير '.$partnerName.' — '.$period,
                        [['البائع', $partnerName], ['الرقم الضريبي', $store->vat_number ?: 'غير مسجل'], ['الفترة', $period],
                            ['عدد الفواتير', $own['count']], ['الإجمالي', number_format($own['total'], 2).' ر.س'], ['منها الضريبة', number_format($own['vat'], 2).' ر.س']],
                        'مبيعات الشريك باسمه: منتجاته الخاصة، وفواتير الشركات التي باعها باسمه ورقمه الضريبي.',
                        $this->receiptDocs($partner, $chunk->all()));
                    $add('02-مبيعات-الشريك/فواتير-الكاشير'.$suffix.'.pdf', $file);
                }
            }
            if ($receiptIds->isNotEmpty() && $want('sales')) {
                $addString('02-مبيعات-الشريك/المبيعات.xlsx', $this->ownWorkbook($receiptIds->all()));
            }
        }

        // ---- 03: settlements, family acknowledgements and payment proofs.
        if ($want('settlements')) {
            $progress(88, 'التسويات وإثباتات الصرف');
            $this->settlementsSection($partner, $from, $to, $addString, $add, $work);
        }

        // ---- 04: reports.
        $rec = null;
        if ($want('reports')) {
            $progress(92, 'التقارير والمطابقة');
            $addString('04-التقارير/حاسبة-الضريبة.xlsx', $this->tax->xlsx($this->tax->compute($partner, $to)));
            $rec = $this->closings->reconcile($partner, $from, $to);
            $gaps = $this->sequenceGaps($partner, $from, $to);
            $rows = [['الأسرة', 'المحصّل بالوكالة', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد']];
            foreach ($rec['agency'] as $a) {
                $rows[] = [$a['family'], (float) $a['collected_on_behalf'], (float) $a['partner_commission'], (float) $a['family_due'], (float) $a['zad']];
            }
            $checks = [['الفحص', 'النتيجة'],
                ['تقسيم كل سطر (عمولة + مستحق = قيمة السطر)', $rec['checks']['line_split_mismatches'] ? 'فيه '.count($rec['checks']['line_split_mismatches']).' فرق' : 'سليم'],
                ['مستندات الطلبات الإلكترونية', $rec['checks']['online_document_gaps'] ? 'ناقص '.count($rec['checks']['online_document_gaps']) : 'سليم'],
                ['تسلسل أرقام فواتير الوكالة', $gaps ? 'أرقام مفقودة: '.implode('، ', array_slice($gaps, 0, 50)) : 'متسلسل بلا فجوات'],
                ['النتيجة العامة', $rec['checks']['ok'] && ! $gaps ? 'المطابقة سليمة' : 'راجع البنود أعلاه']];
            $addString('04-التقارير/العمولات-والمحصل-بالوكالة.xlsx', PartnerXlsx::build(['المحصل بالوكالة' => $rows,
                'المطابقة' => [['البند', 'القيمة'], ['نقداً', (float) $rec['books']['cash']], ['شبكة', (float) $rec['books']['card']],
                    ['إلكتروني', (float) $rec['books']['online']], ['مرتجعات', (float) $rec['books']['returns']], ['الإجمالي', (float) $rec['books']['total']]],
                'الفحوصات' => $checks]));
            $addString('04-التقارير/المطابقة.json', json_encode($rec + ['sequence_gaps' => $gaps], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        // ---- 00: the summary first thing the accountant opens.
        $progress(96, 'الملخص');
        $head = ['الأسرة', 'رقم عقد الوكالة', 'وثيقة العمل الحر', 'الحالة الضريبية', 'عدد الفواتير', 'المبيعات', 'منها الضريبة', 'المرتجعات', 'الصافي', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد'];
        $sum = fn (int $i) => round(array_sum(array_map(fn ($r) => (float) $r[$i], $summary)), 2);
        $totalRow = ['الإجمالي', '', '', '', (int) $sum(4), $sum(5), $sum(6), $sum(7), $sum(8), $sum(9), $sum(10), $sum(11)];
        $addString('00-الملخص/ملخص-الشريك.xlsx', PartnerXlsx::build(['الأسر' => array_merge([$head], $summary, [$totalRow]),
            'مبيعات الشريك' => [['البند', 'القيمة'], ['عدد فواتير كاشير الشريك', $own['count']], ['الإجمالي', (float) $own['total']], ['منها الضريبة', (float) $own['vat']]]]));
        $file = $work.'/summary.pdf';
        $pdf->table($file, 'ملخص الأرشيف المالي — '.$partnerName, [
            ['الشريك (الوكيل)', $partnerName], ['السجل/الرقم الموحد', $set['cr'] ?? '—'], ['الفترة', $period], ['عدد الأسر', count($summary)],
            ['فواتير الوكالة', (int) $sum(4)], ['مبيعات الأسر عبر الشريك', number_format($sum(5), 2).' ر.س'],
            ['مبيعات الشريك باسمه', number_format($own['total'], 2).' ر.س ('.$own['count'].' فاتورة)'],
            ['المطابقة', $rec === null ? '—' : ($rec['checks']['ok'] ? 'سليمة' : 'فيها ملاحظات — انظر 04-التقارير')],
        ], array_merge([$head], $summary, [$totalRow]), 'الإيصالات المجمّعة للعملاء ليست مستندات ضريبية ولا تدخل هذا الأرشيف؛ الفواتير الرسمية لكل أسرة هي المرجع.');
        $add('00-الملخص/ملخص-الشريك.pdf', $file);

        $readme = "أرشيف زاد سينك المالي — {$partnerName}\n"
            ."الفترة: {$period} (بتوقيت الرياض)\n"
            .'أُنشئ من السجلات الأصلية بتاريخ '.now(self::TZ)->toDateTimeString()." بواسطة {$actor}.\n\n"
            ."المحتوى:\n00-الملخص: ملخص الأسر والمبيعات والمطابقة.\n"
            ."01-الأسر: مجلد لكل أسرة باسمها ورقم عقد الوكالة: العقد الموقّع، الفواتير بالباركود، الإشعارات الدائنة، ملف المبيعات.\n"
            ."02-مبيعات-الشريك: فواتير كاشير الشريك باسمه (منتجاته وفواتير الشركات).\n"
            ."03-التسويات: التسويات وإقرارات الأسر وإثباتات الصرف.\n04-التقارير: حاسبة الضريبة، العمولات، المطابقة.\n\n"
            ."الإيصالات المجمّعة للعملاء ليست مستندات ضريبية ولا تدخل الأرشيف.\n"
            ."تنزيل الأرشيف لا يحذف أي سجل. الفهرس.json فيه بصمة SHA-256 لكل ملف للتحقق من سلامته.\n";
        $addString('اقرأني.txt', $readme);
        $zip->addFromString('الفهرس.json', json_encode(['partner' => $partnerName, 'from' => $fromLocal->toDateString(), 'to' => $toLocal->toDateString(),
            'generated_at' => now(self::TZ)->toIso8601String(), 'files' => $manifest], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $files = count($manifest) + 1;
        $zip->close();
        foreach ($tempFiles as $t) {
            @unlink($t);
        }
        @rmdir($work);

        $ascii = 'zad-archive-'.$partner->id.'-'.$fromLocal->format('Ymd').'-'.$toLocal->format('Ymd').'.zip';

        return ['path' => $zipPath, 'name' => $ascii, 'ascii_name' => $ascii, 'files' => $files,
            'bytes' => (int) filesize($zipPath), 'sha256' => hash_file('sha256', $zipPath)];
    }

    /** Compatibility: builds a small archive right away (one month) for the old download button. */
    public function build(PartnerAccount $partner, string $scope, ?string $month, array $parts, string $actor): array
    {
        [$from, $to] = $this->range($scope, $month);
        $built = $this->buildZip($partner, $from, $to, $parts, $actor);
        DB::table('partner_archive_exports')->insert([
            'partner_account_id' => $partner->id, 'scope' => $scope, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'files' => $built['files'], 'bytes' => $built['bytes'], 'sha256' => $built['sha256'], 'created_by_name' => $actor,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $built;
    }

    // ------------------------------------------------------------------ documents

    private function familyStats(PartnerAccount $partner, int $fid, Carbon $from, Carbon $to): array
    {
        $s = DB::table('partner_sales')->where('partner_account_id', $partner->id)->where('partner_family_id', $fid)->whereBetween('created_at', [$from, $to]);
        $items = DB::table('partner_sale_items as i')->join('partner_sales as s', 's.id', '=', 'i.partner_sale_id')
            ->where('s.partner_account_id', $partner->id)->where('s.partner_family_id', $fid)->whereBetween('s.created_at', [$from, $to]);

        return [
            'invoices' => (int) (clone $s)->count(),
            'gross' => round((float) (clone $s)->sum('total'), 2),
            'vat' => round((float) (clone $s)->sum('vat'), 2),
            'returns' => round((float) DB::table('partner_returns')->where('partner_account_id', $partner->id)->where('partner_family_id', $fid)
                ->whereBetween('created_at', [$from, $to])->sum('total'), 2),
            'commission' => round((float) (clone $items)->sum('i.commission_amount'), 2),
            'family_due' => round((float) (clone $items)->sum('i.family_amount'), 2),
            'zad' => round((float) (clone $items)->sum('i.zad_commission'), 2),
        ];
    }

    /** Agency invoices as the receipt the customer got (same fields as PartnerAgencyInvoiceService::data), 500 at a time. */
    private function saleDocs(PartnerAccount $partner, array $ids, array $set): \Generator
    {
        $invoices = app(PartnerAgencyInvoiceService::class);
        foreach (array_chunk($ids, 500) as $chunk) {
            $sales = PartnerSale::query()->with('items')->whereIn('id', $chunk)->orderBy('sequence')->get();
            $resale = [];
            if (Schema::hasColumn('partner_sales', 'resale_receipt_id')) {
                $resale = SaleReceipt::query()->whereIn('id', $sales->pluck('resale_receipt_id')->filter())->pluck('number', 'id')->all();
            }
            foreach ($sales as $sale) {
                $seller = (array) $sale->seller;
                $vatOn = (float) $sale->vat > 0 && ! empty($seller['vat_number']);
                $url = $invoices->publicUrl($sale);
                $total = (float) $sale->total;
                $d = [
                    'agency' => true, 'title' => $vatOn ? 'فاتورة ضريبية مبسطة بالوكالة' : 'فاتورة بيع بالوكالة',
                    'seller' => $seller['store_name'] ?? '', 'fl' => $seller['fl_number'] ?? null, 'contract' => $sale->contract_number,
                    'vat_number' => $vatOn ? $seller['vat_number'] : null, 'number' => $sale->invoice_number,
                    'issued_local' => $sale->created_at?->copy()->timezone(self::TZ), 'cashier' => $sale->cashier_name,
                    'method_label' => PartnerAgencyInvoiceService::METHODS[$sale->payment_method] ?? ($sale->payment_method ?: '—'),
                    'items' => $sale->items->map(fn ($i) => ['name' => $i->name, 'qty' => (int) $i->qty, 'total' => (float) $i->line_total])->all(),
                    'before_tax' => $vatOn ? (float) $sale->subtotal : $total, 'discount' => 0.0, 'vat' => $vatOn ? (float) $sale->vat : null,
                    'total' => $total, 'qr' => $vatOn && $sale->qr ? $sale->qr : $url, 'partner' => $set,
                    'buyer' => $sale->customer_name ?? null, 'buyer_vat' => $sale->customer_vat_number ?? null,
                ];
                $extra = null;
                if (($sale->sale_kind ?? 'agency') === 'supply_to_partner') {
                    $extra = 'توريد للوكيل لإعادة البيع باسمه'.(! empty($resale[$sale->resale_receipt_id ?? 0]) ? ' — فاتورة الشركة '.$resale[$sale->resale_receipt_id] : '');
                } elseif (($sale->channel ?? 'pos') === 'online') {
                    $extra = 'القناة: المتجر الإلكتروني';
                }
                yield [$d, $extra];
            }
        }
    }

    private function returnDocs(array $ids, array $set): \Generator
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $returns = \App\Models\PartnerReturn::query()->with('items')->whereIn('id', $chunk)->orderBy('sequence')->get();
            $invoiceNumbers = PartnerSale::query()->whereIn('id', $returns->pluck('partner_sale_id'))->pluck('invoice_number', 'id');
            foreach ($returns as $r) {
                $seller = (array) $r->seller;
                $vatOn = (float) $r->vat > 0;
                yield [[
                    'agency' => true, 'title' => $vatOn ? 'إشعار دائن ضريبي بالوكالة' : 'إشعار دائن بالوكالة',
                    'seller' => $seller['store_name'] ?? '', 'fl' => $seller['fl_number'] ?? null, 'contract' => $r->contract_number,
                    'vat_number' => $vatOn ? ($seller['vat_number'] ?? null) : null, 'number' => $r->number,
                    'issued_local' => $r->created_at?->copy()->timezone(self::TZ), 'cashier' => $r->created_by_name,
                    'method_label' => 'استرداد: '.(PartnerAgencyInvoiceService::METHODS[$r->refund_method] ?? $r->refund_method),
                    'items' => $r->items->map(fn ($i) => ['name' => $i->name, 'qty' => (int) $i->qty, 'total' => (float) $i->line_total])->all(),
                    'before_tax' => $vatOn ? (float) $r->subtotal : (float) $r->total, 'discount' => 0.0, 'vat' => $vatOn ? (float) $r->vat : null,
                    'total' => (float) $r->total, 'qr' => $r->qr ?: '', 'partner' => $set, 'buyer' => null, 'buyer_vat' => null,
                ], 'على الفاتورة '.($invoiceNumbers[$r->partner_sale_id] ?? '').' • السبب: '.mb_substr((string) $r->reason, 0, 80)];
            }
        }
    }

    private function receiptDocs(PartnerAccount $partner, array $ids): \Generator
    {
        $invoices = app(PartnerAgencyInvoiceService::class);
        foreach (array_chunk($ids, 300) as $chunk) {
            foreach (SaleReceipt::query()->whereIn('id', $chunk)->orderBy('id')->get() as $r) {
                $d = $invoices->fromReceipt($r, $partner);
                $d['buyer'] = $r->customer_name ?? null;
                $d['buyer_vat'] = $r->customer_vat_number ?? null;
                yield [$d, null];
            }
        }
    }

    private function familyWorkbook(PartnerAccount $partner, int $fid, Carbon $from, Carbon $to): string
    {
        $kind = Schema::hasColumn('partner_sales', 'sale_kind');
        $rows = [['التاريخ (الرياض)', 'الفاتورة', 'النوع', 'القناة', 'طريقة الدفع', 'الكاشير', 'المنتج', 'الكمية', 'السعر', 'الإجمالي', 'نسبة العمولة', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد']];
        DB::table('partner_sale_items as i')->join('partner_sales as s', 's.id', '=', 'i.partner_sale_id')
            ->where('s.partner_account_id', $partner->id)->where('s.partner_family_id', $fid)->whereBetween('s.created_at', [$from, $to])
            ->orderBy('s.sequence')->orderBy('i.id')
            ->select(['i.id', 's.created_at', 's.invoice_number', 's.channel', 's.payment_method', 's.cashier_name', 'i.name', 'i.qty', 'i.unit_price',
                'i.line_total', 'i.commission_rate', 'i.commission_amount', 'i.family_amount', 'i.zad_commission'])
            ->when($kind, fn ($q) => $q->addSelect('s.sale_kind'))
            ->lazyById(1000, 'i.id', 'id')->each(function ($x) use (&$rows): void {
                $rows[] = [Carbon::parse($x->created_at)->timezone(self::TZ)->format('Y-m-d H:i'), $x->invoice_number,
                    ($x->sale_kind ?? 'agency') === 'supply_to_partner' ? 'توريد للشريك' : 'بيع بالوكالة', $x->channel === 'online' ? 'إلكتروني' : 'كاشير',
                    PartnerAgencyInvoiceService::METHODS[$x->payment_method] ?? $x->payment_method, (string) $x->cashier_name, $x->name, (int) $x->qty,
                    (float) $x->unit_price, (float) $x->line_total, (float) $x->commission_rate, (float) $x->commission_amount, (float) $x->family_amount,
                    (float) ($x->zad_commission ?? 0)];
            });
        $returns = [['التاريخ (الرياض)', 'الإشعار الدائن', 'الفاتورة', 'المنتج', 'الكمية', 'الإجمالي', 'عمولة الشريك', 'مستحق الأسرة', 'عمولة زاد المعكوسة', 'حالة المنتج', 'السبب']];
        foreach (DB::table('partner_returns as r')->join('partner_return_items as i', 'i.partner_return_id', '=', 'r.id')
            ->leftJoin('partner_sales as s', 's.id', '=', 'r.partner_sale_id')
            ->where('r.partner_account_id', $partner->id)->where('r.partner_family_id', $fid)->whereBetween('r.created_at', [$from, $to])
            ->orderBy('r.sequence')->get(['r.created_at', 'r.number', 's.invoice_number', 'i.name', 'i.qty', 'i.line_total', 'i.commission_amount',
                'i.family_amount', 'i.zad_commission', 'i.condition', 'r.reason']) as $x) {
            $returns[] = [Carbon::parse($x->created_at)->timezone(self::TZ)->format('Y-m-d H:i'), $x->number, $x->invoice_number, $x->name, (int) $x->qty,
                (float) $x->line_total, (float) $x->commission_amount, (float) $x->family_amount, (float) ($x->zad_commission ?? 0), $x->condition, $x->reason];
        }

        return PartnerXlsx::build(['المبيعات' => $rows, 'المرتجعات' => $returns]);
    }

    private function ownWorkbook(array $ids): string
    {
        $rows = [['التاريخ (الرياض)', 'الفاتورة', 'طريقة الدفع', 'الكاشير', 'العميل', 'الرقم الضريبي للعميل', 'المنتج', 'الكمية', 'السعر', 'الإجمالي قبل الخصم', 'الخصم (الفاتورة)', 'الضريبة (الفاتورة)', 'الإجمالي (الفاتورة)']];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (SaleReceipt::query()->whereIn('id', $chunk)->orderBy('id')->get() as $r) {
                $first = true;
                foreach ((array) $r->items as $i) {
                    $q = (float) ($i['quantity'] ?? 1);
                    $p = (float) ($i['unit_price'] ?? 0);
                    $rows[] = [$r->issued_at?->copy()->timezone(self::TZ)->format('Y-m-d H:i'), $r->number,
                        PartnerAgencyInvoiceService::METHODS[$r->payment_method] ?? $r->payment_method, (string) ($r->staff_name ?? ''),
                        (string) ($r->customer_name ?? ''), (string) ($r->customer_vat_number ?? ''), (string) ($i['name'] ?? ''), $q, $p, round($q * $p, 2),
                        $first ? (float) $r->discount : 0.0, $first ? (float) ($r->vat_amount ?? 0) : 0.0, $first ? (float) $r->total : 0.0];
                    $first = false;
                }
            }
        }

        return PartnerXlsx::build(['مبيعات الشريك' => $rows]);
    }

    private function settlementsSection(PartnerAccount $partner, Carbon $from, Carbon $to, callable $addString, callable $add, string $work): void
    {
        $sets = DB::table('partner_settlements')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to])->orderBy('id')->get();
        if ($sets->isEmpty()) {
            return;
        }
        $families = DB::table('partner_families')->where('partner_account_id', $partner->id)->pluck('store_name', 'id');
        $rows = [['رقم التسوية', 'من', 'إلى', 'المبيعات', 'العمولة', 'مستحق الأسر', 'عدد السطور', 'ملاحظة', 'التاريخ (الرياض)']];
        foreach ($sets as $s) {
            $rows[] = [$s->number, (string) $s->period_from, (string) $s->period_to, (float) $s->sales_total, (float) $s->commission_total,
                (float) $s->family_total, (int) $s->items_count, (string) $s->note, Carbon::parse($s->created_at)->timezone(self::TZ)->format('Y-m-d H:i')];
        }
        $payouts = DB::table('partner_settlement_payouts')->whereIn('partner_settlement_id', $sets->pluck('id'))->orderBy('id')->get();
        $prow = [['رقم التسوية', 'الأسرة', 'المبلغ', 'الطريقة', 'المرجع', 'تاريخ الصرف', 'نفّذه', 'بصمة الإثبات', 'ملاحظة']];
        $numbers = $sets->pluck('number', 'id');
        foreach ($payouts as $p) {
            $prow[] = [$numbers[$p->partner_settlement_id] ?? '', $families[$p->partner_family_id] ?? '', (float) $p->amount, $p->method, (string) $p->reference,
                Carbon::parse($p->paid_at)->timezone(self::TZ)->format('Y-m-d H:i'), (string) $p->executed_by_name, (string) $p->proof_sha256, (string) $p->note];
            if (is_string($p->proof) && preg_match('#^data:(image/png|image/jpeg|application/pdf);base64,(.+)$#', $p->proof, $m)) {
                $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'application/pdf' => 'pdf'][$m[1]];
                $file = $work.'/p'.$p->id.'.'.$ext;
                file_put_contents($file, (string) base64_decode($m[2]));
                $add('03-التسويات/إثباتات-الصرف/'.self::safe(($numbers[$p->partner_settlement_id] ?? 'تسوية').'-'.($families[$p->partner_family_id] ?? $p->partner_family_id)).'.'.$ext, $file);
            }
        }
        $acks = DB::table('partner_settlement_acks')->whereIn('partner_settlement_id', $sets->pluck('id'))->orderBy('id')->get();
        $arow = [['رقم التسوية', 'الأسرة', 'التاريخ (الرياض)', 'التفاصيل']];
        foreach ($acks as $a) {
            $detail = collect((array) $a)->except(['id', 'partner_settlement_id', 'partner_family_id', 'signature', 'created_at', 'updated_at'])
                ->map(fn ($v, $k) => $k.': '.(is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)))->implode(' • ');
            $arow[] = [$numbers[$a->partner_settlement_id] ?? '', $families[$a->partner_family_id] ?? '',
                $a->created_at ? Carbon::parse($a->created_at)->timezone(self::TZ)->format('Y-m-d H:i') : '', $detail];
        }
        $addString('03-التسويات/التسويات-والإقرارات.xlsx', PartnerXlsx::build(['التسويات' => $rows, 'الصرف' => $prow, 'إقرارات الأسر' => $arow]));
    }

    /** Agency invoice numbers missing between the first and last of the period (numbers are per partner, gapless). */
    private function sequenceGaps(PartnerAccount $partner, Carbon $from, Carbon $to): array
    {
        $q = DB::table('partner_sales')->where('partner_account_id', $partner->id)->whereBetween('created_at', [$from, $to]);
        $min = (int) (clone $q)->min('sequence');
        $max = (int) (clone $q)->max('sequence');
        if ($max === 0 || $max - $min > 2_000_000) {
            return [];
        }
        $have = (clone $q)->pluck('sequence')->map(fn ($v) => (int) $v)->flip();
        $gaps = [];
        for ($n = $min; $n <= $max && count($gaps) < 500; $n++) {
            if (! isset($have[$n])) {
                $gaps[] = sprintf('AGI-%d-%06d', $partner->id, $n);
            }
        }

        return $gaps;
    }

    // ------------------------------------------------------------------ status

    /** What the archive page shows: the archives being prepared or ready, and recent downloads. */
    public function status(PartnerAccount $partner): array
    {
        $jobs = $this->ready()
            ? DB::table('partner_archive_jobs')->where('partner_account_id', $partner->id)->whereIn('status', ['queued', 'running', 'ready', 'failed'])
                ->orderByDesc('id')->limit(30)->get()->map(fn ($j) => $this->jobPayload($j))->values()
            : collect();
        $pendingAuto = $jobs->first(fn ($j) => $j['auto'] && $j['status'] === 'ready' && $j['download_count'] === 0);
        [$qFrom, $qTo] = $this->previousQuarter();

        return [
            'jobs' => $jobs,
            'exports' => DB::table('partner_archive_exports')->where('partner_account_id', $partner->id)->latest('id')->limit(30)
                ->get(['id', 'scope', 'from', 'to', 'files', 'bytes', 'sha256', 'created_by_name', 'created_at']),
            'reminder' => $pendingAuto !== null,
            'reminder_text' => $pendingAuto ? 'أرشيف الربع من '.$pendingAuto['from'].' إلى '.$pendingAuto['to'].' جاهز. نزّله واحفظه عندك وسلّمه لمحاسبك.' : null,
            'last_quarter' => ['from' => $qFrom->toDateString(), 'to' => $qTo->toDateString()],
            'reminder_days' => $this->settings->reminderDays(),
            'last_month' => now(self::TZ)->subMonthNoOverflow()->format('Y-m'),
            'storage' => ['mode' => 'background', 'keep_days' => (int) $this->settings->number('archiveFileRetentionDays'),
                'note' => 'الأرشيف يتجهز في الخلفية من السجلات الأصلية، ويبقى الملف متاحاً للتنزيل '.(int) $this->settings->number('archiveFileRetentionDays')
                    .' يوماً ثم يُحذف الملف فقط؛ السجلات نفسها تبقى ويمكن إعادة تجهيزه في أي وقت.'],
        ];
    }
}
