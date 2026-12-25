<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Store;
use App\Services\App\CashierAccountService;
use App\Services\App\ProductVideoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The platform manages the clips of every family, whatever its plan: watches, replaces, publishes and removes the
 * family's own clip, or adds one itself. A standalone cashier's clips are its own and out of reach here.
 */
class ProductVideoController extends Controller
{
    public function __construct(private readonly ProductVideoService $videos) {}

    public function store(Request $request, Product $product): JsonResponse
    {
        $this->check($product);
        $data = $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime,video/webm,video/x-m4v', 'max:'.ProductVideoService::MAX_UPLOAD_KB],
        ], [
            'video.required' => 'اختر مقطع الفيديو.',
            'video.max' => 'المقطع كبير. اختر مقطع أقل من 20 ميجا.',
            'video.mimetypes' => 'اختر مقطع فيديو (MP4 أو MOV أو WebM).',
        ]);
        try {
            $product = $this->videos->attach($product, $data['video'], source: ProductVideoService::PLATFORM);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['video' => [$e->getMessage()]]);
        }

        return $this->answer($product, 'المقطع جاهز للمعاينة. شوفه ثم اضغط «اعتماد ونشر».');
    }

    public function publish(Product $product): JsonResponse
    {
        $this->check($product);
        try {
            $product = $this->videos->publish($product);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['video' => [$e->getMessage()]]);
        }

        return $this->answer($product, 'تم نشر المقطع في «يتجهز الحين».');
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->check($product);
        $this->videos->remove($product);

        return $this->answer($product->fresh(), 'تم حذف المقطع.');
    }

    private function check(Product $product): void
    {
        abort_unless(ProductVideoService::available(), 503, 'رفع المقاطع غير متاح حالياً.');
        // A standalone cashier's products are its own and never in the market.
        abort_if(CashierAccountService::isCashierOnly(Store::query()->find($product->store_id)), 422, 'منتجات الكاشير المستقل ما تظهر في السوق.');
    }

    private function answer(Product $product, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => [
            'id' => $product->id,
            'video_url' => ProductVideoService::deliveryUrl($product->video_url),
            'video_published_at' => $product->video_published_at?->toIso8601String(),
            'video_source' => $product->video_source ?? null,
        ]]);
    }
}
