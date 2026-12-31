<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Services\App\CashierContext;
use App\Services\App\CashierCustomerBook;
use App\Services\App\CashierStaffService;
use App\Services\App\MapLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's name, phone and place at the counter: search what was written before, and read a pasted map link. */
class CashierCustomerController extends Controller
{
    public function __construct(private readonly CashierStaffService $staff) {}

    public function index(Request $request, CashierCustomerBook $book): JsonResponse
    {
        $ctx = $this->ctx($request);
        $q = $request->validate(['q' => ['required', 'string', 'max:60']])['q'];

        return response()->json(['data' => $book->search($ctx->store, $q)]);
    }

    public function place(Request $request, MapLinkService $maps): JsonResponse
    {
        $this->ctx($request);
        $text = $request->validate(['text' => ['required', 'string', 'max:2000']], ['text.required' => 'الصق رابط الموقع.'])['text'];
        $point = $maps->resolve($text);
        abort_if($point === null, 422, 'ما قدرنا نقرأ الموقع من هذا الرابط. افتحه في خرائط قوقل، واضغط «مشاركة» ثم «نسخ الرابط»، والصقه من جديد.');

        return response()->json(['data' => $point + ['map_url' => self::mapUrl($point['latitude'], $point['longitude'])]]);
    }

    public static function mapUrl(float $lat, float $lng): string
    {
        return 'https://www.google.com/maps/search/?api=1&query='.$lat.','.$lng;
    }

    private function ctx(Request $request): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_unless($ctx->can('sell') || $ctx->can('credit'), 403, 'ما عندك صلاحية البيع.');

        return $ctx;
    }
}
