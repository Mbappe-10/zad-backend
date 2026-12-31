<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\WalletTopup;
use App\Services\App\CashierAccountService;
use App\Services\App\ShopWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Bank transfers shops sent to their wallets, and the account they send them to. */
class ShopWalletAdminController extends Controller
{
    public function __construct(private readonly ShopWalletService $wallets) {}

    public function index(): JsonResponse
    {
        $rows = ShopWalletService::ready()
            ? WalletTopup::query()->with('store.productiveFamily')->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest('id')->limit(100)->get()
            : collect();

        return response()->json(['data' => [
            'bank' => $this->wallets->bank(),
            'pending' => $rows->where('status', 'pending')->count(),
            'topups' => $rows->map(fn (WalletTopup $t) => $this->wallets->topupRow($t) + [
                'wallet_id' => $t->wallet_id, 'store_name' => $t->store?->name_ar, 'owner_name' => $t->store?->productiveFamily?->owner_name,
                'phone' => $t->store?->productiveFamily?->phone, 'cashier_only' => CashierAccountService::isCashierOnly($t->store),
            ])->values(),
        ]]);
    }

    public function saveBank(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->isPlatformOwner(), 403, 'بيانات الحساب لمالك المنصة فقط.');
        $request->merge(['iban' => strtoupper((string) preg_replace('/\s+/', '', (string) $request->input('iban')))]);
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:80'], 'account_name' => ['required', 'string', 'max:120'],
            'iban' => ['required', 'regex:/^SA\d{22}$/', function (string $a, mixed $v, \Closure $fail): void {
                if (! self::validIban((string) $v)) {
                    $fail('رقم الآيبان غير صحيح. راجعه رقم رقم.');
                }
            }],
            'minimum' => ['required', 'numeric', 'min:10', 'max:10000'], 'maximum' => ['required', 'numeric', 'gte:minimum', 'max:100000'],
        ], ['iban.regex' => 'الآيبان السعودي يبدأ بـ SA وبعده 22 رقم.']);
        $this->wallets->saveBank($data, $request->user()?->id);

        return $this->index();
    }

    public function confirm(Request $request, WalletTopup $topup): JsonResponse
    {
        $amount = (float) $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'max:100000', 'decimal:0,2']])['amount'];
        $this->wallets->confirmTopup($topup, $amount, $request->user()?->id);

        return $this->index();
    }

    public function reject(Request $request, WalletTopup $topup): JsonResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:200']], ['note.required' => 'اكتب السبب عشان يوصل للمحل.'])['note'];
        $this->wallets->rejectTopup($topup, $note, $request->user()?->id);

        return $this->index();
    }

    private static function validIban(string $iban): bool
    {
        if (preg_match('/^SA\d{22}$/', $iban) !== 1) {
            return false;
        }
        $rest = 0;
        foreach (str_split(substr($iban, 4).'2810'.substr($iban, 2, 2)) as $digit) { // S = 28, A = 10
            $rest = ($rest * 10 + (int) $digit) % 97;
        }

        return $rest === 1;
    }
}
