<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerArchiveService;
use App\Services\Partners\PartnerClosingService;
use App\Services\Partners\PartnerTaxCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** P2 tax calculator, P3 reconciliation and closings, P4 archive. Partner-only, each partner sees only its own. */
class PartnerAccountingController extends Controller
{
    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly PartnerTaxCalculatorService $tax,
        private readonly PartnerClosingService $closings,
        private readonly PartnerArchiveService $archive,
    ) {}

    public function tax(Request $request)
    {
        $partner = $this->partner($request);
        $c = $this->tax->compute($partner, $request->filled('as_of') ? Carbon::parse($request->string('as_of')) : null);
        if ($request->query('format') === 'xlsx') {
            return response($this->tax->xlsx($c), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="zad-tax-'.$c['period']['to'].'.xlsx"']);
        }
        if ($request->query('format') === 'csv') {
            return response($this->tax->csv($c), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="zad-tax-'.$c['period']['to'].'.csv"']);
        }

        return response()->json(['data' => $c]);
    }

    public function storeEstimate(Request $request): JsonResponse
    {
        $partner = $this->writer($request);
        $d = $request->validate(['family_id' => ['nullable', 'integer'], 'kind' => ['required', 'in:external,expected'],
            'label' => ['required', 'string', 'max:160'], 'amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'month' => ['required', 'date_format:Y-m']]);
        if (! empty($d['family_id'])) {
            abort_unless(DB::table('partner_families')->where('partner_account_id', $partner->id)->where('id', $d['family_id'])->exists(), 404);
        }
        $id = DB::table('partner_tax_estimates')->insertGetId(['partner_account_id' => $partner->id, 'partner_family_id' => $d['family_id'] ?? null,
            'kind' => $d['kind'], 'label' => $d['label'], 'amount' => $d['amount'], 'month' => $d['month'].'-01',
            'created_by_name' => $request->user()->name, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => ['id' => $id], 'message' => 'انحفظت.'], 201);
    }

    public function reconcile(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'cashier' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $this->closings->reconcile($partner, Carbon::parse($d['from'])->startOfDay(), Carbon::parse($d['to'])->endOfDay(), $d['cashier'] ?? null)]);
    }

    public function closings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->closings->list($this->partner($request))]);
    }

    public function close(Request $request): JsonResponse
    {
        $partner = $this->writer($request);
        $d = $request->validate(['kind' => ['required', 'in:shift,day,month'], 'date' => ['required_unless:kind,shift', 'nullable', 'date'],
            'shift_id' => ['required_if:kind,shift', 'nullable', 'integer'],
            'counted_cash' => ['nullable', 'numeric', 'min:0'], 'counted_card' => ['nullable', 'numeric', 'min:0'],
            'cashier' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:500']]);
        $shift = null;
        [$from, $to] = match ($d['kind']) {
            'day' => [Carbon::parse($d['date'])->startOfDay(), Carbon::parse($d['date'])->endOfDay()],
            'month' => [Carbon::parse($d['date'])->startOfMonth(), Carbon::parse($d['date'])->endOfMonth()],
            default => (function () use ($partner, $d, &$shift) {
                $shift = $this->closings->shift($partner, (int) $d['shift_id']);

                return [Carbon::parse($shift->opened_at), Carbon::parse($shift->closed_at)];
            })(),
        };
        $out = $this->closings->close($partner, $d['kind'], $from, $to, isset($d['counted_cash']) ? (float) $d['counted_cash'] : null,
            isset($d['counted_card']) ? (float) $d['counted_card'] : null, $d['note'] ?? null, $shift?->staff_name ?? ($d['cashier'] ?? null),
            $request->user()->name, $shift?->id);

        return response()->json(['data' => $out, 'message' => 'تم الإغلاق.'], 201);
    }

    public function adjust(Request $request): JsonResponse
    {
        $partner = $this->writer($request);
        $d = $request->validate(['closing_id' => ['nullable', 'integer'], 'family_id' => ['nullable', 'integer'],
            'kind' => ['required', 'in:cash_shortage,cash_overage,card_difference,correction'], 'amount' => ['required', 'numeric', 'between:-10000000,10000000', 'not_in:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'], 'reference' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $this->closings->adjust($partner, $d, $request->user()->name), 'message' => 'انسجل قيد التسوية.'], 201);
    }

    public function importStatement(Request $request): JsonResponse
    {
        $partner = $this->writer($request);
        $d = $request->validate(['csv' => ['required', 'string', 'max:1000000'], 'source' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $this->closings->importStatement($partner, $d['csv'], $d['source'], $request->user()->name)]);
    }

    public function archiveStatus(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->archive->status($this->partner($request))]);
    }

    public function archiveDownload(Request $request)
    {
        $partner = $this->partner($request);
        $d = $request->validate(['scope' => ['required', 'in:month,quarter,half,year'], 'month' => ['nullable', 'date_format:Y-m'],
            'parts' => ['nullable', 'array'], 'parts.*' => ['in:contracts,invoices,sales,settlements,reports']]);
        // Right away only for one month; longer periods are prepared in the background (archiveRequest).
        abort_unless($d['scope'] === 'month', 422, 'الفترات الأطول تتجهز في الخلفية: اضغط «تجهيز الأرشيف».');
        $a = $this->archive->build($partner, $d['scope'], $d['month'] ?? null, $d['parts'] ?? [], $request->user()->name);

        return response()->download($a['path'], $a['name'], ['Content-Type' => 'application/zip', 'X-Archive-Sha256' => $a['sha256']])->deleteFileAfterSend(true);
    }

    /** Queues an archive; the scheduler builds it in the background and the page shows its progress. */
    public function archiveRequest(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        abort_unless($this->archive->ready(), 503, 'تجهيز الأرشيف في الخلفية غير متاح بعد.');
        $d = $request->validate(['scope' => ['required', 'in:month,quarter,half,year'], 'month' => ['nullable', 'date_format:Y-m'],
            'parts' => ['nullable', 'array'], 'parts.*' => ['in:contracts,invoices,sales,settlements,reports']]);
        $waiting = DB::table('partner_archive_jobs')->where('partner_account_id', $partner->id)->whereIn('status', ['queued', 'running'])->count();
        abort_if($waiting >= 3, 429, 'عندك 3 أرشيفات قيد التجهيز. انتظر واحداً منها يخلص.');
        $job = $this->archive->request($partner, $d['scope'], $d['month'] ?? null, $d['parts'] ?? [], $request->user()->name);

        return response()->json(['data' => $this->archive->jobPayload($job), 'message' => 'بدأ تجهيز الأرشيف. تقدر تطلع من الصفحة، ونبلغك أول ما يجهز.'], 202);
    }

    public function archiveJob(Request $request, int $job): JsonResponse
    {
        return response()->json(['data' => $this->archive->jobPayload($this->job($request, $job))]);
    }

    /** A short-lived signed link to the ZIP on R2; without R2 the app downloads it from archiveFile. */
    public function archiveLink(Request $request, int $job): JsonResponse
    {
        $j = $this->job($request, $job);
        abort_unless($j->status === 'ready', 409, $j->status === 'expired' ? 'انتهت مدة حفظ هذا الملف. اطلب تجهيز الأرشيف من جديد.' : 'الأرشيف لسه ما جهز.');
        $url = $this->archive->link($j);
        if ($url !== null) {
            $this->archive->recordDownload($j, $request->user()->name);
        }

        return response()->json(['data' => ['url' => $url, 'file_name' => $j->file_name, 'sha256' => $j->sha256]]);
    }

    public function archiveFile(Request $request, int $job)
    {
        $j = $this->job($request, $job);
        abort_unless($j->status === 'ready' && $j->path, 409, 'الأرشيف لسه ما جهز.');
        $this->archive->recordDownload($j, $request->user()->name);
        $disk = \Illuminate\Support\Facades\Storage::disk($j->disk ?: 'local');

        return response()->streamDownload(function () use ($disk, $j): void {
            $in = $disk->readStream($j->path);
            fpassthru($in);
            if (is_resource($in)) {
                fclose($in);
            }
        }, $j->file_name ?: 'zad-archive.zip', ['Content-Type' => 'application/zip', 'X-Archive-Sha256' => (string) $j->sha256]);
    }

    private function job(Request $request, int $id): object
    {
        $partner = $this->partner($request);
        $j = DB::table('partner_archive_jobs')->where('id', $id)->where('partner_account_id', $partner->id)->first();
        abort_if($j === null, 404);

        return $j;
    }

    /** owner: all; accountant: reads and accounting writes; auditor (financial reviewer): reads and archive downloads only. */
    private function partner(Request $request, array $roles = ['owner', 'accountant', 'auditor']): PartnerAccount
    {
        return app(\App\Services\Partners\PartnerAccess::class)->require($request->user(), $roles)[0];
    }

    private function writer(Request $request): PartnerAccount
    {
        return $this->partner($request, ['owner', 'accountant']);
    }

    // ---- members (owner only)

    public function members(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\Partners\PartnerAccess::class)->list($this->partner($request, ['owner']))]);
    }

    public function addMember(Request $request): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['email' => ['required', 'email', 'max:191'], 'role' => ['required', 'in:accountant,auditor']]);

        return response()->json(['data' => app(\App\Services\Partners\PartnerAccess::class)->add($partner, $d['email'], $d['role'], $request->user()->name),
            'message' => 'انضاف. يدخل بحساب جوجل نفسه من «حساب شريك».'], 201);
    }

    public function revokeMember(Request $request, int $member): JsonResponse
    {
        app(\App\Services\Partners\PartnerAccess::class)->revoke($this->partner($request, ['owner']), $member, $request->user()->name);

        return response()->json(['message' => 'انسحبت الصلاحية.']);
    }

    /** What the signed-in user is here: owner, accountant or auditor, and of which partner. */
    public function access(Request $request): JsonResponse
    {
        [$partner, $role] = app(\App\Services\Partners\PartnerAccess::class)->require($request->user(), ['owner', 'accountant', 'auditor']);

        return response()->json(['data' => ['role' => $role, 'partner' => ['id' => $partner->id, 'name' => $partner->store_name ?? $partner->legal_name ?? null]]]);
    }
}
