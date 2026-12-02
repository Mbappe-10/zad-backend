<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Mail\SubscriptionReceiptMail;
use App\Models\AppProfile;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Services\App\FamilySubscriptionReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails a paid subscription receipt to the shop. Free: it uses whatever SMTP
 * the server has (a Gmail app password works). With no mail set up it says so
 * and the app offers the WhatsApp support button instead.
 */
class SubscriptionReceiptEmailController extends Controller
{
    public function __construct(private readonly FamilySubscriptionReceiptService $receipts) {}

    public static function mailReady(): bool
    {
        return ! in_array((string) config('mail.default'), ['log', 'array', ''], true)
            && filled(config('mail.from.address')) && config('mail.from.address') !== 'hello@example.com';
    }

    public function __invoke(Request $request, FamilyStorePurchase $purchase): JsonResponse
    {
        $profile = AppProfile::query()->where('user_id', $request->user()->id)->first();
        abort_unless($profile?->productive_family_id && $purchase->productive_family_id === $profile->productive_family_id, 404);
        abort_unless($purchase->status === 'paid', 422, 'الفاتورة تطلع بعد الدفع.');
        $family = ProductiveFamily::query()->findOrFail($purchase->productive_family_id);
        $email = $family->email ?: $request->user()->email;

        if (! self::mailReady() || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['sent' => false, 'message' => 'الإيميل غير مفعّل. استلم فاتورتك من الدعم واتساب.']);
        }
        // One email per purchase every 10 minutes is enough.
        if (! Cache::add('receipt-email:'.$purchase->id, true, now()->addMinutes(10))) {
            return response()->json(['sent' => true, 'email' => $email, 'message' => "أرسلنا الفاتورة على {$email}."]);
        }
        try {
            $storeName = (string) (Store::query()->where('productive_family_id', $family->id)->value('name_ar') ?: $family->owner_name);
            Mail::to($email)->send(new SubscriptionReceiptMail($purchase, $storeName, $this->receipts->pdf($purchase)));
        } catch (Throwable $e) {
            Cache::forget('receipt-email:'.$purchase->id);
            report($e);

            return response()->json(['sent' => false, 'message' => 'ما قدرنا نرسل الإيميل الحين. استلم فاتورتك من الدعم واتساب.']);
        }

        return response()->json(['sent' => true, 'email' => $email, 'message' => "أرسلنا الفاتورة على {$email}."]);
    }
}
