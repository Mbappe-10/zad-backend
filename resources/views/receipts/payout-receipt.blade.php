@php
    $m = fn ($v) => number_format((float) $v, 2).' ر.س';
    $t = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->timezone('Asia/Riyadh')->format('Y/m/d H:i') : '—';
@endphp
<style>
    body{font-family:sans-serif;font-size:10pt;color:#111}
    .head td{vertical-align:middle}
    h1{font-size:16pt;margin:0}
    .mu{color:#555}.b{font-weight:bold}
    table{width:100%;border-collapse:collapse}
    .grid td{border:0.3mm solid #bbb;padding:2mm}
    .grid td.k{background:#f3f5f8;width:32%;color:#333}
    .sec{font-size:11pt;font-weight:bold;margin:5mm 0 2mm;border-bottom:0.5mm solid #102B4E;padding-bottom:1mm;color:#102B4E}
    .n{direction:ltr;text-align:right;font-weight:bold}
    .total td{font-size:12pt;font-weight:bold;background:#eaf6ee}
    .sig td{vertical-align:top;padding:2mm;border:0.3mm solid #bbb;height:30mm}
</style>
<table class="head"><tr>
    <td style="width:22mm">@if(isset($img['logo']))<img src="{{ $img['logo'] }}" style="width:20mm;height:20mm">@endif</td>
    <td><h1>إقرار استلام مستحقات</h1>
        <div class="b">{{ $d['partner']['name'] }}</div>
        <div class="mu">{{ $d['partner']['legal'] }}@if($d['partner']['unified']) • السجل التجاري / الرقم الموحد <span class="b">{{ $d['partner']['unified'] }}</span>@endif</div></td>
    <td style="width:52mm;text-align:left">
        <div>رقم الإقرار <span class="b">{{ $d['number'] }}</span></div>
        <div>رقم طلب السحب <span class="b">{{ $d['request'] }}</span></div>
        <div>عقد الوكالة <span class="b">{{ $d['contract'] ?? '—' }}</span></div></td>
</tr></table>

<div class="sec">الأطراف</div>
<table class="grid">
    <tr><td class="k">الوكيل (الدافع)</td><td class="b">{{ $d['partner']['legal'] ?: $d['partner']['name'] }}</td></tr>
    <tr><td class="k">الأسرة (المستلم)</td><td class="b">{{ $d['family']['store'] }} — {{ $d['family']['owner'] }}</td></tr>
    <tr><td class="k">وثيقة العمل الحر</td><td class="n">{{ $d['family']['fl'] ?? '—' }}</td></tr>
    <tr><td class="k">الهوية</td><td class="n">******{{ $d['family']['id_last4'] }}</td></tr>
</table>

<div class="sec">التسوية</div>
<table class="grid">
    <tr><td class="k">الفترة</td><td class="n">{{ $d['period']['from'] ?? '—' }} — {{ $d['period']['to'] ?? '—' }}</td></tr>
    <tr><td class="k">عدد فواتير البيع</td><td class="n">{{ $d['lines'] }}</td></tr>
    <tr><td class="k">إجمالي المبيعات</td><td class="n">{{ $m($d['sales']) }}</td></tr>
    <tr><td class="k">المرتجعات</td><td class="n">{{ $m($d['returns']) }}</td></tr>
    <tr><td class="k">عمولة الوكيل</td><td class="n">{{ $m($d['commission']) }}</td></tr>
    <tr><td class="k">ضريبة العمولة</td><td>{{ $d['commission_vat'] === null ? 'غير محتسبة في هذا المستند (بانتظار المراجعة الضريبية)' : $m($d['commission_vat']) }}</td></tr>
    <tr><td class="k">الخصومات والتعديلات المعتمدة</td><td class="n">{{ $m($d['adjustments']) }}</td></tr>
    <tr><td class="k">إجمالي المستحقات</td><td class="n">{{ $m($d['net']) }}</td></tr>
    <tr><td class="k">الرصيد المتاح قبل الطلب</td><td class="n">{{ $m($d['available_before']) }}</td></tr>
    <tr class="total"><td class="k">المبلغ المصروف فعلياً</td><td class="n">{{ $m($d['paid']) }}</td></tr>
</table>

<div class="sec">الصرف</div>
<table class="grid">
    <tr><td class="k">طريقة الاستلام</td><td class="b">{{ $d['method'] }}</td></tr>
    @if($d['bank'])
        <tr><td class="k">صاحب الحساب</td><td class="b">{{ $d['bank']['holder'] }}</td></tr>
        <tr><td class="k">البنك</td><td class="b">{{ $d['bank']['bank'] }}</td></tr>
        <tr><td class="k">الآيبان</td><td class="n">{{ $d['bank']['iban'] }}</td></tr>
        <tr><td class="k">مرجع التحويل</td><td class="n">{{ $d['reference'] ?? '—' }}</td></tr>
    @else
        <tr><td class="k">المستلم نقداً</td><td class="b">{{ $d['handover']['received_by'] ?? '—' }}</td></tr>
        <tr><td class="k">سلّمه</td><td class="b">{{ $d['handover']['handed_by'] ?? '—' }}{{ ! empty($d['handover']['place']) ? ' • '.$d['handover']['place'] : '' }}</td></tr>
    @endif
    <tr><td class="k">تاريخ الصرف</td><td class="n">{{ $t($d['paid_at']) }}</td></tr>
</table>

<p style="margin-top:5mm">أقرّ أنا الموقّعة أدناه باستلام المبلغ الموضح أعلاه كاملاً من الوكيل، من مستحقاتي عن مبيعاتي بموجب عقد الوكالة.</p>
<table class="sig"><tr>
    <td style="width:50%">
        <div class="b">ختم الوكيل</div>
        @if(isset($img['stamp']))<div><img src="{{ $img['stamp'] }}" style="height:26mm"></div>@endif
    </td>
    <td>
        <div class="b">توقيع الأسرة على الاستلام</div>
        @if(isset($img['sig2']))<div><img src="{{ $img['sig2'] }}" style="height:22mm"></div>@else<div class="mu">لم يوقَّع بعد</div>@endif
        <div class="mu">التاريخ: <span dir="ltr">{{ $t($d['receipt_signed_at']) }}</span></div>
    </td>
</tr></table>
<div class="mu" style="margin-top:3mm;font-size:8.5pt">طلب السحب وُقّع إلكترونياً بتاريخ <span dir="ltr">{{ $t($d['request_signed_at']) }}</span>. هذا المستند صادر من سجلات مقفلة ولا يُعدّل بعد اكتماله.</div>
