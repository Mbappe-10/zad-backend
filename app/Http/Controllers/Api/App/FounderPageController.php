<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\Store;
use App\Services\App\FounderPageService;
use App\Support\FounderPhoto;
use App\Support\StorefrontShapes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The store owner edits «صفحة المؤسس» here. */
class FounderPageController extends Controller
{
    public function __construct(private readonly FounderPageService $founder) {}

    public function show(Request $request): JsonResponse
    {
        return $this->state($this->store($request));
    }

    public function update(Request $request): JsonResponse
    {
        $store = $this->editable($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'string', 'min:2', 'max:60'],
            'title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'story' => ['sometimes', 'nullable', 'string', 'max:'.FounderPageService::STORY_MAX],
            'shape' => ['sometimes', Rule::in(array_keys(FounderPageService::SHAPES))],
            'color' => ['sometimes', Rule::in([FounderPageService::BRAND_COLOR, ...array_keys(StorefrontShapes::COLORS)])],
            'main' => ['required_if:color,'.FounderPageService::BRAND_COLOR, 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent' => ['required_if:color,'.FounderPageService::BRAND_COLOR, 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'tiktok' => ['sometimes', 'nullable', 'string', 'max:200'],
            'instagram' => ['sometimes', 'nullable', 'string', 'max:200'],
            'snapchat' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        foreach (['name', 'title', 'story'] as $field) {
            if (! empty($data[$field]) && FounderPageService::leaks($data[$field])) {
                throw ValidationException::withMessages([$field => ['اكتبها بدون أرقام جوال أو روابط. حساباتك لها خانات تحت، والطلب من متجرك.']]);
            }
        }
        foreach (array_keys(FounderPageService::ACCOUNTS) as $key) {
            if (! empty($data[$key])) {
                $data[$key] = FounderPageService::handle($key, $data[$key])
                    ?? throw ValidationException::withMessages([$key => ['اكتب اسم الحساب مثل ‎@sobo أو الصق رابطه.']]);
            }
        }
        if (isset($data['main'], $data['accent']) && ! FounderPageService::colorsApart($data['main'], $data['accent'])) {
            throw ValidationException::withMessages(['accent' => ['اللونين قريبين من بعض وما ينقرأ الكلام. اختر لون أفتح أو أغمق.']]);
        }

        return $this->change($store, function (array $page) use ($data): array {
            $page = array_replace($page, $data);
            abort_if(! empty($page['enabled']) && (empty($page['photo_path']) || empty($page['name'])), 422,
                'أضف صورتك واسمك أول، وبعدها شغّل الصفحة.');

            return $page;
        });
    }

    public function photo(Request $request): JsonResponse
    {
        $store = $this->editable($request);
        $request->validate(['image' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:6144',
            'dimensions:min_width=600,min_height=800,max_width=3000,max_height=4500']], [
                'image.dimensions' => 'الصورة صغيرة أو كبيرة مرة. المقاس الأفضل 1000 × 1500.',
            ]);
        $size = getimagesize($request->file('image')->getRealPath());
        abort_if(! $size || $size[1] < $size[0] * 1.1, 422, 'الصورة لازم تكون طولية. المقاس الأفضل 1000 × 1500.');
        $photo = FounderPhoto::prepare((string) file_get_contents($request->file('image')->getRealPath()));
        abort_if($photo === null, 422, 'تعذر قراءة الصورة. جرّب صورة ثانية.');
        $path = $this->founder->upload($photo['bytes']);

        return $this->change($store, fn (array $page): array => array_replace($page, ['photo_path' => $path, 'cutout' => $photo['cutout']]));
    }

    private function change(Store $store, callable $edit): JsonResponse
    {
        DB::transaction(function () use ($store, $edit): void {
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $locked->founder_page = $edit($this->founder->saved($locked));
            $locked->save();
        });

        return $this->state($store->fresh('productiveFamily'));
    }

    private function state(Store $store): JsonResponse
    {
        $page = $this->founder->saved($store);

        return response()->json(['data' => [
            'available' => $this->founder->available($store),
            'allowed' => $this->founder->allowed($store),
            'blocked' => ! empty($page['blocked']),
            'granted_until' => $store->founder_page_granted_until?->toISOString(),
            'store_id' => $store->id,
            'page' => array_intersect_key($page, array_flip(['enabled', 'name', 'title', 'story', 'shape', 'color', 'main', 'accent', 'tiktok', 'instagram', 'snapchat'])) ?: null,
            'preview' => $this->founder->payload($page),
            'shapes' => array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys(FounderPageService::SHAPES), FounderPageService::SHAPES),
            'colors' => StorefrontShapes::colorList(),
            'story_max' => FounderPageService::STORY_MAX,
        ]]);
    }

    private function editable(Request $request): Store
    {
        $store = $this->store($request);
        abort_unless($this->founder->allowed($store), 403, 'صفحة المؤسس متاحة في الباقة الذهبية.');

        return $store;
    }

    private function store(Request $request): Store
    {
        $profile = AppProfile::query()->where('user_id', $request->user()->id)->first();
        abort_unless($profile && in_array('productive_family', $profile->roles ?? [], true) && $profile->productive_family_id, 403, 'حساب أسرة منتجة مطلوب.');

        return Store::query()->with('productiveFamily')->where('productive_family_id', $profile->productive_family_id)->firstOrFail();
    }
}
