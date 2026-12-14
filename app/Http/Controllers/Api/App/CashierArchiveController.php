<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\App\CashierArchiveService;
use App\Services\App\CashierStaffService;
use App\Services\App\CashierZadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** «الملف الضريبي والمحاسبي»: the owner asks for a period, the scheduler builds it, the page follows its progress. */
class CashierArchiveController extends Controller
{
    public function __construct(
        private readonly CashierArchiveService $archive,
        private readonly CashierStaffService $staff,
        private readonly CashierZadService $cashier,
    ) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->archive->status($this->store($request))]);
    }

    public function request(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $d = $request->validate(['scope' => ['required', 'in:month,quarter,half,year'], 'month' => ['nullable', 'date_format:Y-m']]);
        $waiting = DB::table('cashier_archive_jobs')->where('store_id', $store->id)->whereIn('status', ['queued', 'running'])->count();
        abort_if($waiting >= 3, 429, 'عندك 3 ملفات قيد التجهيز. انتظر واحد منها يخلص.');
        $job = $this->archive->request($store, $d['scope'], $d['month'] ?? null, $this->actor($request));

        return response()->json(['data' => $this->archive->jobPayload($job), 'message' => 'بدأ تجهيز الملف. تقدر تطلع من الصفحة وترجع له.'], 202);
    }

    public function job(Request $request, int $job): JsonResponse
    {
        return response()->json(['data' => $this->archive->jobPayload($this->find($request, $job))]);
    }

    public function link(Request $request, int $job): JsonResponse
    {
        $j = $this->find($request, $job);
        abort_unless($j->status === 'ready', 409, $j->status === 'expired' ? 'انتهت مدة حفظ هذا الملف. جهّزه من جديد.' : 'الملف لسه ما جهز.');
        $url = $this->archive->link($j);
        if ($url !== null) {
            $this->archive->recordDownload($j, $this->actor($request));
        }

        return response()->json(['data' => ['url' => $url, 'file_name' => $j->file_name, 'sha256' => $j->sha256]]);
    }

    public function file(Request $request, int $job)
    {
        $j = $this->find($request, $job);
        abort_unless($j->status === 'ready' && $j->path, 409, 'الملف لسه ما جهز.');
        $this->archive->recordDownload($j, $this->actor($request));
        $disk = Storage::disk($j->disk ?: 'local');

        return response()->streamDownload(function () use ($disk, $j): void {
            $in = $disk->readStream($j->path);
            fpassthru($in);
            if (is_resource($in)) {
                fclose($in);
            }
        }, $j->file_name ?: 'zad-tax-file.zip', ['Content-Type' => 'application/zip', 'X-Archive-Sha256' => (string) $j->sha256]);
    }

    private function find(Request $request, int $id): object
    {
        $store = $this->store($request);
        $j = DB::table('cashier_archive_jobs')->where('id', $id)->where('store_id', $store->id)->first();
        abort_if($j === null, 404);

        return $j;
    }

    private function store(Request $request): Store
    {
        abort_unless($this->archive->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');
        $ctx = $this->staff->resolve($request);
        abort_unless($ctx->isOwner(), 403, 'الملف الضريبي لصاحب المحل فقط.');
        abort_unless(($this->cashier->entitlement($ctx->store->productiveFamily)['tier'] ?? null) === 'pro', 403, 'هذي الميزة ضمن كاشير زاد برو.');

        return $ctx->store;
    }

    private function actor(Request $request): string
    {
        return (string) ($request->user()?->name ?: 'صاحب المحل');
    }
}
