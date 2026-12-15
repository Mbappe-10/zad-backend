<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Services\App\CashierAccountService;
use App\Services\App\CashierStaffService;
use App\Services\App\CashierZadService;
use App\Services\App\ReceiptStyleService;
use Cloudinary\Cloudinary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * «إدارة الحساب» of a standalone cashier (كاشير مستقل), for its owner: the shop's details, the logo (the same
 * logo the receipt prints), the tax details, the owner's PIN for shop devices, and the subscription with its
 * paid invoices. There is no contract between the platform and a standalone cashier.
 */
class CashierAccountManageController extends Controller
{
    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly CashierStaffService $staff,
        private readonly ReceiptStyleService $receipt,
    ) {}

    public function show(Request $request): JsonResponse
    {
        [$user, $store] = $this->owned($request);

        return response()->json(['data' => $this->payload($user, $store)]);
    }

    public function update(Request $request): JsonResponse
    {
        [$user, $store] = $this->owned($request);
        $data = $request->validate([
            'store_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            // The brand in English, written on the menu screens (e.g. JOINT).
            'store_name_en' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 &\'.\-]*$/'],
            'owner_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'phone' => ['sometimes', 'string', 'max:20'],
            'address' => ['sometimes', 'nullable', 'string', 'max:160'],
            'vat_number' => ['sometimes', 'nullable', 'regex:/^3\d{13}3$/'],
            'tax_trade_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'pin' => ['sometimes', 'digits:4', 'confirmed'],
        ], [
            'vat_number.regex' => 'الرقم الضريبي 15 رقم، يبدأ بـ 3 وينتهي بـ 3.',
            'pin.digits' => 'الرمز 4 أرقام.',
            'pin.confirmed' => 'الرمزين مو متطابقين.',
            'store_name_en.regex' => 'الاسم الإنجليزي بالحروف الإنجليزية فقط.',
        ]);
        $family = $store->productiveFamily;
        if (array_key_exists('phone', $data)) {
            $phone = CashierAccountService::normalizePhone($data['phone']);
            if (preg_match('/^05[0-9]{8}$/', $phone) !== 1) {
                throw ValidationException::withMessages(['phone' => ['اكتب رقم جوال سعودي صحيح 05XXXXXXXX.']]);
            }
            if (ProductiveFamily::withTrashed()->where('phone', $phone)->whereKeyNot($family->id)->exists()) {
                throw ValidationException::withMessages(['phone' => ['هذا الرقم مسجّل بمحل ثاني.']]);
            }
            $family->phone = $phone;
            $user->forceFill(['phone' => $phone])->save();
        }
        if (array_key_exists('owner_name', $data)) {
            $family->owner_name = trim($data['owner_name']);
            $this->staff->ownerRow($store)->forceFill(['name' => trim($data['owner_name'])])->save();
        }
        $family->save();
        if (array_key_exists('store_name', $data)) {
            $store->name_ar = trim($data['store_name']);
        }
        if (array_key_exists('store_name_en', $data)) {
            $store->name_en = ($en = trim((string) $data['store_name_en'])) === '' ? null : preg_replace('/\s+/', ' ', $en);
        }
        foreach (['vat_number', 'tax_trade_name'] as $k) {
            if (array_key_exists($k, $data)) {
                $store->{$k} = ($v = trim((string) $data[$k])) === '' ? null : preg_replace('/\s+/', $k === 'vat_number' ? '' : ' ', $v);
            }
        }
        $store->save();
        if (array_key_exists('address', $data)) {
            // One address: the receipt prints it.
            $this->receipt->save($store, ['address' => $data['address'], 'show_address' => filled($data['address'])]);
        }
        if (array_key_exists('pin', $data)) {
            $this->staff->ownerRow($store)->forceFill(['pin_hash' => Hash::make($data['pin'])])->save();
        }

        return response()->json(['message' => 'تم حفظ التعديلات.', 'data' => $this->payload($user, $store->fresh('productiveFamily'))]);
    }

    /** The shop's logo: one image, used by the receipt («شكل الفاتورة») and shown here. */
    public function logo(Request $request): JsonResponse
    {
        [$user, $store] = $this->owned($request);
        $request->validate(['image' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120']]);
        $url = trim((string) config('filesystems.disks.public.cloudinary_url'));
        abort_if($url === '', 503, 'رفع الصور غير متاح حالياً.');
        $prefix = trim((string) config('filesystems.disks.public.cloudinary_prefix', 'zad-sync'), '/');
        $result = (new Cloudinary($url))->uploadApi()->upload($request->file('image')->getRealPath(), [
            'folder' => $prefix.'/stores/logo', 'resource_type' => 'image', 'unique_filename' => true, 'overwrite' => false,
        ]);
        $path = trim((string) ($result['secure_url'] ?? ''));
        abort_if($path === '', 503, 'تعذر رفع الصورة.');
        $store->forceFill(['logo_path' => $path])->save();
        $this->receipt->save($store, ['show_logo' => true]);

        return response()->json(['message' => 'تم تحديث الشعار.', 'data' => $this->payload($user, $store)]);
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function owned(Request $request): array
    {
        $user = $request->user();
        $familyId = AppProfile::query()->where('user_id', $user?->id)->value('productive_family_id');
        $store = $familyId ? Store::query()->with('productiveFamily')->where('productive_family_id', $familyId)->first() : null;
        abort_unless($store && CashierAccountService::isCashierOnly($store), 403, 'إدارة الحساب لصاحب الكاشير المستقل.');

        return [$user, $store];
    }

    private function payload($user, Store $store): array
    {
        $family = $store->productiveFamily;
        $receipt = $this->receipt->payload($store);
        $owner = $this->staff->ownerRow($store);
        $invoices = Schema::hasTable('family_store_purchases') ? FamilyStorePurchase::query()
            ->where('productive_family_id', $family->id)->where('plan_code', 'cashier_pro')->where('status', 'paid')
            ->latest('paid_at')->limit(24)->get()
            ->map(fn (FamilyStorePurchase $p) => [
                'id' => $p->id, 'number' => $p->receipt_number, 'amount' => round(((int) $p->amount_halalas) / 100, 2),
                'days' => (int) $p->duration_days, 'paid_at' => $p->paid_at?->toISOString(),
            ])->values() : collect();

        return [
            'store' => [
                'name' => $store->name_ar,
                'name_en' => $store->name_en,
                'logo_url' => $receipt['store']['logo_url'] ?? null,
                'address' => $receipt['address'] ?? null,
                'default_address' => $receipt['default_address'] ?? null,
                'vat_number' => $store->vat_number,
                'tax_trade_name' => $store->tax_trade_name,
            ],
            'owner' => [
                'name' => $family->owner_name,
                'phone' => $family->phone,
                'email' => $user->email,
                'google' => $user->auth_provider === 'google',
                'has_pin' => filled($owner->pin_hash),
            ],
            'subscription' => $this->cashier->entitlement($family),
            'invoices' => $invoices,
            'support_whatsapp' => \App\Services\App\CashierGrowthService::supportWhatsapp(),
        ];
    }
}
