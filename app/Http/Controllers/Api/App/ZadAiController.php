<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Services\App\CashierContext;
use App\Services\App\CashierStaffService;
use App\Services\App\ZadAi\ZadAiFoodLibrary;
use App\Services\App\ZadAi\ZadAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «زاد AI» in the cashier (standalone, family and partner stores alike). The store always comes
 * from the signed-in cashier context, never from the request, so one store can never read another.
 * Owner, or staff with the «reports» permission, from their own account (not a shared shop device).
 */
final class ZadAiController extends Controller
{
    public function __construct(private readonly CashierStaffService $staff, private readonly ZadAiService $ai) {}

    private function ctx(Request $request): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_unless(ZadAiService::allowed($ctx), 403, 'زاد AI للمالك ومن عنده صلاحية التقارير، من حسابه الخاص.');

        return $ctx;
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return response()->json(['data' => [
            'name' => 'زاد AI',
            'tagline' => 'مساعدك الذكي',
            'messages' => $this->ai->history($ctx),
            'chips' => ZadAiService::CHIPS,
            'keep_hours' => ZadAiService::KEEP_HOURS,
            'library_items' => ZadAiFoodLibrary::count(),
            'store_name' => $ctx->store->name_ar,
        ]]);
    }

    public function ask(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:500']]);

        return response()->json(['data' => $this->ai->ask($ctx, trim($data['text']))]);
    }

    public function clear(Request $request): JsonResponse
    {
        $this->ai->clear($this->ctx($request));

        return response()->json(['message' => 'انحذفت الدردشة.']);
    }
}
