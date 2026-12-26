<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DigitalEmployee;
use App\Services\Company\CompanyBrain;
use App\Services\Company\CompanyNewsReader;
use App\Services\Company\CompanyWatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Owner only: «زاد AI» on every page, the approvals, the shops worth calling and the researcher. */
final class CompanyBrainController extends Controller
{
    public static function settings(): object
    {
        $row = DB::table('company_settings')->orderBy('id')->first();

        return (object) ['id' => $row->id, 'enabled' => (bool) $row->enabled, 'morning_report' => (bool) $row->morning_report,
            'feeds' => json_decode((string) $row->feeds, true) ?: [], 'news_read_at' => $row->news_read_at];
    }

    /** The floating button: hidden while off. */
    public function brief(Request $request): JsonResponse
    {
        $page = (string) $request->query('page', 'team');
        $on = self::settings()->enabled;

        return response()->json(['data' => ['enabled' => $on, 'questions' => CompanyBrain::PAGES[$page] ?? CompanyBrain::PAGES['team'],
            'open' => $on ? DB::table('company_findings')->where('status', 'open')->count() : 0]]);
    }

    public function ask(Request $request, CompanyBrain $brain): JsonResponse
    {
        $this->on();
        $data = $request->validate(['question' => ['required', 'string', 'max:300'], 'previous' => ['nullable', 'string', 'max:20'],
            'department' => ['nullable', Rule::in(['general', 'operations', 'marketing', 'finance', 'strategy'])]]);

        return response()->json(['data' => $brain->answer($data['question'], $data['department'] ?? null, $data['previous'] ?? null)]);
    }

    public function index(CompanyBrain $brain, CompanyWatch $watch): JsonResponse
    {
        $s = self::settings();
        if ($s->enabled) {
            $watch->record();
        }

        return response()->json(['data' => ['settings' => $s, 'report' => $s->enabled ? $brain->morning() : null,
            'findings' => DB::table('company_findings')->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END")->orderByDesc('id')->limit(60)->get()
                ->map(fn ($f) => [...(array) $f, 'facts' => json_decode((string) $f->facts, true) ?: [], 'useful' => $f->useful === null ? null : (bool) $f->useful]),
            'leads' => DB::table('company_leads')->orderByDesc('id')->limit(300)->get(),
            'news' => DB::table('company_news')->whereNull('hidden_at')->orderByDesc('published_at')->limit(60)->get(['id', 'topic', 'title', 'url', 'published_at'])]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['sometimes', 'boolean'], 'morning_report' => ['sometimes', 'boolean'],
            'feeds' => ['sometimes', 'array', 'max:10'], 'feeds.*' => ['string', 'max:300']]);
        foreach ($data['feeds'] ?? [] as $url) {
            if (! CompanyNewsReader::allowed($url)) {
                throw ValidationException::withMessages(['feeds' => ['الرابط لازم يكون من تنبيهات جوجل، ويبدأ بـ https://www.google.com/alerts/feeds/']]);
            }
        }
        if (isset($data['feeds'])) {
            $data['feeds'] = json_encode(array_values(array_unique($data['feeds'])));
        }
        DB::table('company_settings')->where('id', self::settings()->id)->update([...$data, 'updated_at' => now()]);

        return response()->json(['message' => 'انحفظت الإعدادات.', 'data' => self::settings()]);
    }

    /** Approving records the decision and may make a task for an employee. Nothing is carried out by itself. */
    public function decide(Request $request, int $finding): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', Rule::in(['approved', 'dismissed', 'open'])], 'useful' => ['sometimes', 'nullable', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'], 'employee_id' => ['nullable', 'integer']]);
        $row = DB::table('company_findings')->where('id', $finding)->first();
        abort_if($row === null, 404);
        $change = array_intersect_key($data, array_flip(['status', 'useful', 'note']));
        if (isset($data['status'])) {
            $change['decided_at'] = $data['status'] === 'open' ? null : now();
        }
        DB::transaction(function () use ($request, $data, $row, &$change): void {
            if (($data['status'] ?? null) === 'approved' && isset($data['employee_id']) && $row->task_id === null) {
                $employee = DigitalEmployee::query()->where('owner_id', $request->user()->id)->findOrFail($data['employee_id']);
                $change['task_id'] = $employee->tasks()->create(['title' => $row->title, 'instructions' => $row->action."\n".$row->detail, 'priority' => $row->severity])->id;
            }
            DB::table('company_findings')->where('id', $row->id)->update([...$change, 'updated_at' => now()]);
        });

        return response()->json(['message' => 'انسجّل قرارك.']);
    }

    public function storeLeads(Request $request): JsonResponse
    {
        $data = $request->validate(['leads' => ['required', 'array', 'min:1', 'max:50'], ...self::leadRules('leads.*.', true)]);
        $added = 0;
        $skipped = [];
        foreach ($data['leads'] as $lead) {
            $lead['phone'] = $this->phone($lead['phone']);
            $new = DB::table('company_leads')->insertOrIgnore([...$lead, 'created_at' => now(), 'updated_at' => now()]);
            $new ? $added++ : $skipped[] = $lead['name'];
        }

        return response()->json(['message' => "انضاف {$added}.".($skipped === [] ? '' : ' موجود من قبل: '.implode('، ', $skipped).'.')], 201);
    }

    public function updateLead(Request $request, int $lead): JsonResponse
    {
        $data = $request->validate([...self::leadRules('', false), 'status' => ['sometimes', Rule::in(['new', 'contacted', 'interested', 'rejected'])],
            'phone_state' => ['sometimes', Rule::in(['source', 'answered', 'silent', 'wrong'])], 'contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'current_system' => ['sometimes', 'nullable', 'string', 'max:160'], 'visit_note' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $row = DB::table('company_leads')->where('id', $lead)->first();
        abort_if($row === null, 404);
        if (isset($data['phone'])) {
            $data['phone'] = $this->phone($data['phone']);
            if (DB::table('company_leads')->where('phone', $data['phone'])->where('id', '<>', $lead)->exists()) {
                throw ValidationException::withMessages(['phone' => ['الرقم موجود عند محل ثاني.']]);
            }
        }
        if (($data['status'] ?? null) === 'contacted' && $row->contacted_at === null) {
            $data['contacted_at'] = now();
        }
        DB::table('company_leads')->where('id', $lead)->update([...$data, 'updated_at' => now()]);

        return response()->json(['message' => 'انحفظ.']);
    }

    public function readNews(CompanyNewsReader $reader): JsonResponse
    {
        $this->on();
        $s = self::settings();
        if ($s->feeds === []) {
            throw ValidationException::withMessages(['feeds' => ['أضف رابط تنبيه من جوجل أول.']]);
        }
        $new = $reader->read($s->feeds);
        DB::table('company_settings')->where('id', $s->id)->update(['news_read_at' => now()]);

        return response()->json(['message' => $new > 0 ? "وصل {$new} خبر جديد." : 'ما فيه جديد.']);
    }

    public function hideNews(int $news): JsonResponse
    {
        DB::table('company_news')->where('id', $news)->update(['hidden_at' => now()]);

        return response()->json(['message' => 'انخفى الخبر.']);
    }

    private static function leadRules(string $at, bool $new): array
    {
        $need = $new ? 'required' : 'sometimes';

        return [$at.'kind' => [$need, Rule::in(['partner', 'cashier', 'system'])], $at.'name' => [$need, 'string', 'max:160'], $at.'phone' => [$need, 'string', 'max:30'],
            $at.'reason' => [$need, 'string', 'max:600'], $at.'area' => ['nullable', 'string', 'max:120'], $at.'message' => ['nullable', 'string', 'max:1500'],
            $at.'risks' => ['nullable', 'string', 'max:600'], $at.'hours' => ['nullable', 'string', 'max:200'], $at.'source' => ['nullable', 'string', 'max:400'], $at.'checked_on' => ['nullable', 'date_format:Y-m-d']];
    }

    /** One spelling for a Saudi number, so the same shop is not added twice. */
    private function phone(string $raw): string
    {
        $digits = preg_replace('/\D/', '', strtr($raw, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range('0', '9')))) ?? '';
        $digits = preg_replace('/^(00966|966|0)/', '', $digits) ?? '';
        if (preg_match('/^(5\d{8}|1\d{8}|9200\d{5}|800\d{7})$/', $digits) !== 1) {
            throw ValidationException::withMessages(['phone' => ['رقم التواصل غير صحيح: '.$raw]]);
        }

        return (str_starts_with($digits, '9200') || str_starts_with($digits, '800')) ? $digits : '0'.$digits;
    }

    private function on(): void
    {
        abort_unless(self::settings()->enabled, 422, 'زاد AI موقوف. شغّله من «العمل الجماعي».');
    }
}
