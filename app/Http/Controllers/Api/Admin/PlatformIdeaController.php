<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\App\ZadAi\ZadAiLanguage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Owner only: ideas and updates, wherever they came from. Nothing is deleted; an unwanted one is «ما نسويها». */
final class PlatformIdeaController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => DB::table('platform_ideas')->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderByDesc('id')->limit(1000)->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([...self::rules('required'), 'force' => ['nullable', 'boolean']]);
        $similar = empty($data['force']) ? $this->similar($data['body']) : [];
        if ($similar !== []) {
            return response()->json(['message' => 'عندك فكرة تشبهها.', 'similar' => $similar]);
        }
        unset($data['force']);
        DB::table('platform_ideas')->insert([...$data, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'انحفظت الفكرة.'], 201);
    }

    public function update(Request $request, int $idea): JsonResponse
    {
        $data = $request->validate(self::rules('sometimes'));
        abort_unless(DB::table('platform_ideas')->where('id', $idea)->exists(), 404);
        DB::table('platform_ideas')->where('id', $idea)->update([...$data, 'updated_at' => now()]);

        return response()->json(['message' => 'انحفظ.']);
    }

    private static function rules(string $need): array
    {
        return ['body' => [$need, 'string', 'min:3', 'max:4000'], 'status' => ['sometimes', Rule::in(['new', 'planned', 'doing', 'done', 'rejected'])],
            'priority' => ['sometimes', Rule::in(['high', 'medium', 'low'])], 'source' => ['sometimes', Rule::in(['owner', 'customer', 'family', 'driver', 'cashier', 'partner', 'other'])],
            'source_name' => ['sometimes', 'nullable', 'string', 'max:120'], 'note' => ['sometimes', 'nullable', 'string', 'max:1000']];
    }

    /** Ideas that share most of their words, whichever way they were spelled. */
    private function similar(string $body): array
    {
        $mine = $this->words($body);
        if (count($mine) < 2) {
            return [];
        }

        return DB::table('platform_ideas')->orderByDesc('id')->limit(1000)->get()->filter(function ($idea) use ($mine): bool {
            $theirs = $this->words((string) $idea->body);
            $both = count(array_intersect($mine, $theirs));

            return $both >= 2 && $both / max(1, min(count($mine), count($theirs))) >= 0.6;
        })->take(3)->values()->all();
    }

    private function words(string $text): array
    {
        $common = ['في', 'من', 'على', 'الي', 'اللي', 'عن', 'مع', 'لو', 'ان', 'انه', 'هذا', 'هذي', 'يكون', 'ابغى', 'ابغي', 'نسوي', 'يصير', 'كل', 'او', 'ما', 'لما', 'عشان'];
        $words = array_map(fn (string $w): string => preg_replace('/^(وال|بال|ال|لل)/u', '', $w) ?? $w, explode(' ', ZadAiLanguage::normalize($text)));

        return array_values(array_unique(array_filter($words, fn (string $w): bool => mb_strlen($w) > 2 && ! in_array($w, $common, true))));
    }
}
