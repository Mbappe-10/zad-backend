<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\App\FeatureRollout;
use App\Services\App\FounderPageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** The owner opens new features: closed, on trial with chosen stores, or open for everyone. */
class FeatureRolloutController extends Controller
{
    public function __construct(
        private readonly FeatureRollout $rollout,
        private readonly FounderPageService $founder,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->owner($request);
        $features = [];
        foreach (FeatureRollout::FEATURES as $key => $info) {
            $setting = $this->rollout->setting($key);
            $names = Store::query()->whereIn('id', $setting['stores'])->pluck('name_ar', 'id');
            $features[] = ['key' => $key, ...$info, 'mode' => $setting['mode'],
                'stores' => array_map(fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? "متجر {$id}"], $setting['stores'])];
        }
        $pages = Store::query()->with('productiveFamily')
            ->where(fn ($q) => $q->whereNotNull('founder_page')->orWhereNotNull('founder_page_granted_until'))
            ->latest('updated_at')->limit(200)->get()
            ->map(function (Store $store): array {
                $page = $this->founder->saved($store);

                return ['store_id' => $store->id, 'store_name' => $store->name_ar,
                    'name' => $page['name'] ?? null, 'photo_url' => $this->founder->payload($page)['photo_url'],
                    'enabled' => ! empty($page['enabled']), 'blocked' => ! empty($page['blocked']),
                    'visible' => $this->founder->publicPage($store) !== null,
                    'granted_until' => $store->founder_page_granted_until?->toISOString()];
            });

        return response()->json(['data' => ['features' => $features, 'founder_pages' => $pages]]);
    }

    public function update(Request $request, string $feature): JsonResponse
    {
        $this->owner($request);
        abort_unless(array_key_exists($feature, FeatureRollout::FEATURES), 404);
        $data = $request->validate([
            'mode' => ['required', Rule::in(FeatureRollout::MODES)],
            'stores' => ['required_if:mode,pilot', 'array', 'max:50'],
            'stores.*' => ['integer', 'exists:stores,id'],
        ], ['stores.required_if' => 'اختر محل واحد على الأقل للتجربة.']);
        $stores = $data['stores'] ?? $this->rollout->setting($feature)['stores'];
        abort_if($data['mode'] === 'pilot' && $stores === [], 422, 'اختر محل واحد على الأقل للتجربة.');
        $before = $this->rollout->setting($feature);
        $this->rollout->save($feature, $data['mode'], $stores, $request->user()->id);
        Log::info('feature rollout changed', ['by' => $request->user()->id, 'feature' => $feature, 'before' => $before, 'after' => $this->rollout->setting($feature)]);

        return $this->index($request);
    }

    /** Stores by name or number, to choose who tries a feature or gets a gift. */
    public function stores(Request $request): JsonResponse
    {
        $this->owner($request);
        $q = trim((string) $request->validate(['q' => ['nullable', 'string', 'max:80']])['q'] ?? '');
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';

        return response()->json(['data' => Store::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name_ar', 'like', $like)->when(ctype_digit($q), fn ($y) => $y->orWhere('id', (int) $q))))
            ->orderBy('name_ar')->limit(20)->get(['id', 'name_ar'])
            ->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name_ar])]);
    }

    /** Gift: a store without the gold plan gets the founder page for some days. Zero ends the gift. */
    public function grantFounder(Request $request, Store $store): JsonResponse
    {
        $this->owner($request);
        $days = (int) $request->validate(['days' => ['required', 'integer', 'between:0,3650']])['days'];
        $store->forceFill(['founder_page_granted_until' => $days > 0 ? now()->addDays($days) : null])->save();
        Log::info('founder page gift', ['by' => $request->user()->id, 'store' => $store->id, 'days' => $days]);

        return $this->index($request);
    }

    /** Hides one founder page from customers without deleting anything the store wrote. */
    public function blockFounder(Request $request, Store $store): JsonResponse
    {
        $this->owner($request);
        $blocked = (bool) $request->validate(['blocked' => ['required', 'boolean']])['blocked'];
        DB::transaction(function () use ($store, $blocked): void {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $locked->founder_page = array_replace($this->founder->saved($locked), ['blocked' => $blocked]);
            $locked->save();
        });

        return $this->index($request);
    }

    private function owner(Request $request): void
    {
        abort_unless($request->user()?->isPlatformOwner(), 403, 'فتح المزايا الجديدة خاص بمالك المنصة.');
    }
}
