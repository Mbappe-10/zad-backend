<div dir="rtl" style="font-family: Tahoma, Arial, sans-serif; max-width: 520px; margin: auto; color: #1E2430; line-height: 1.8;">
  <h2 style="color: #102B4E; margin-bottom: 4px;">يعطيك العافية، تم اشتراكك في {{ $planTitle }}</h2>
  <p>هلا {{ $storeName }}، اشتراكك مفعّل الحين في زاد سينك. فاتورتك مرفقة في هذا الإيميل.</p>
  <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
    <tr><td style="padding: 6px 0; color: #5A6270;">رقم الفاتورة</td><td style="padding: 6px 0; text-align: left;">{{ $purchase->receipt_number }}</td></tr>
    <tr><td style="padding: 6px 0; color: #5A6270;">المبلغ</td><td style="padding: 6px 0; text-align: left;">{{ $amount }} ر.س</td></tr>
    <tr><td style="padding: 6px 0; color: #5A6270;">المدة</td><td style="padding: 6px 0; text-align: left;">{{ $purchase->plan_code === 'cashier_pro' ? \App\Services\App\CashierZadService::periodLabel((int) $purchase->duration_days) : $purchase->duration_days.' يوم' }}</td></tr>
    <tr><td style="padding: 6px 0; color: #5A6270;">تاريخ الدفع</td><td style="padding: 6px 0; text-align: left;">{{ optional($purchase->paid_at)->timezone('Asia/Riyadh')->format('Y-m-d H:i') }}</td></tr>
    @if($endsAt)
    <tr><td style="padding: 6px 0; color: #5A6270;">ينتهي الاشتراك</td><td style="padding: 6px 0; text-align: left;">{{ \Illuminate\Support\Carbon::parse($endsAt)->timezone('Asia/Riyadh')->format('Y-m-d H:i') }}</td></tr>
    @endif
  </table>
  <p style="color: #5A6270; font-size: 13px;">لأي استفسار تواصل معنا من «حسابي ← الدعم» في التطبيق.</p>
</div>
