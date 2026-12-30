<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\FamilyStorePurchase;
use App\Services\App\SubscriptionReceiptMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Emails a paid subscription receipt to the shop. Free: it uses whatever SMTP
 * the server has (a Gmail app password works). With no mail set up it says so
 * and the app offers the WhatsApp support button instead.
 */
class SubscriptionReceiptEmailController extends Controller
{
    public function __construct(private readonly SubscriptionReceiptMailer $mailer) {}

    public function __invoke(Request $request, FamilyStorePurchase $purchase): JsonResponse
    {
        $profile = AppProfile::query()->where('user_id', $request->user()->id)->first();
        abort_unless($profile?->productive_family_id && $purchase->productive_family_id === $profile->productive_family_id, 404);
        abort_unless($purchase->status === 'paid', 422, 'الفاتورة تطلع بعد الدفع.');
        $email = $this->mailer->recipient($purchase, $request->user());

        return match ($this->mailer->send($purchase, $email)) {
            SubscriptionReceiptMailer::SENT => response()->json(['sent' => true, 'email' => $email, 'message' => "أرسلنا الفاتورة على {$email}."]),
            SubscriptionReceiptMailer::OFF => response()->json(['sent' => false, 'message' => 'الإيميل غير مفعّل. استلم فاتورتك من الدعم واتساب.']),
            default => response()->json(['sent' => false, 'message' => 'ما قدرنا نرسل الإيميل الحين. استلم فاتورتك من الدعم واتساب.']),
        };
    }
}
