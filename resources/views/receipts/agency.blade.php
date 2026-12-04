@php
    $money = fn ($v) => number_format((float) $v, 2);
    $issued = $d['issued'];
@endphp
@if(! $pdf)<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $d['title'] }} {{ $d['number'] }} — {{ $d['agent']['name'] }}</title>@endif
<style>
    body{font-family:{{ $pdf ? 'sans-serif' : '-apple-system,"SF Arabic","Segoe UI",Tahoma,sans-serif' }};font-size:{{ $pdf ? '9pt' : '15px' }};color:#111;margin:0;{{ $pdf ? '' : 'background:#eef0f3' }}}
    .paper{ {{ $pdf ? '' : 'max-width:380px;margin:16px auto;background:#fff;padding:18px 16px;box-shadow:0 8px 30px rgba(0,0,0,.08)' }} }
    .c{text-align:center}.mu{color:#555}.b{font-weight:bold}
    table{width:100%;border-collapse:collapse}
    td{padding:{{ $pdf ? '0.9mm 0' : '4px 0' }};vertical-align:top}
    .n{direction:ltr;text-align:left;font-weight:bold;white-space:nowrap}
    .hr{border-top:{{ $pdf ? '0.3mm' : '1px' }} dashed #888;margin:{{ $pdf ? '2mm 0' : '10px 0' }}}
    .hr2{border-top:{{ $pdf ? '0.45mm' : '2px' }} solid #111;margin:{{ $pdf ? '1.5mm 0' : '8px 0' }}}
    .box{border:{{ $pdf ? '0.6mm' : '2px' }} solid #111;margin:{{ $pdf ? '2mm 12mm' : '10px 50px' }};padding:{{ $pdf ? '1.2mm' : '6px' }};font-size:{{ $pdf ? '15pt' : '24px' }};font-weight:bold}
    .small{font-size:{{ $pdf ? '7pt' : '12px' }}}
    .head td{font-size:{{ $pdf ? '7pt' : '12px' }};color:#555;border-bottom:{{ $pdf ? '0.3mm' : '1px' }} solid #999}
    .note{border:{{ $pdf ? '0.3mm' : '1px' }} solid #999;padding:{{ $pdf ? '1.2mm' : '6px' }};font-size:{{ $pdf ? '7.5pt' : '12.5px' }};margin-top:{{ $pdf ? '1.5mm' : '8px' }}}
    .acts{display:flex;gap:8px;justify-content:center;margin:14px 0 4px}
    .acts a{flex:1;text-align:center;padding:11px 8px;border-radius:12px;background:#102B4E;color:#fff;text-decoration:none;font-weight:bold}
    .acts a.w{background:#1BAA4B}
</style>
@if(! $pdf)</head><body>@endif
<div class="paper">
<div class="c">
    @if($logo)<img src="{{ $logo }}" style="{{ $pdf ? 'width:20mm;height:20mm' : 'width:84px;height:84px;border-radius:50%;object-fit:cover' }}"><br>@endif
    <b style="font-size:{{ $pdf ? '15pt' : '24px' }}">{{ $d['agent']['name'] }}</b><br>
    @if($d['vat_on'])
        <span>الرقم الضريبي للبائع: <b>{{ $d['seller']['vat'] }}</b></span><br>
    @endif
    <b>{{ $d['title'] }}</b>
    <div class="box">فاتورة # {{ $d['order'] }}</div>
</div>
<table>
    <tr><td class="mu">التاريخ</td><td class="n">{{ $issued?->format('Y/m/d h:i A') }}</td></tr>
    <tr><td class="mu">رقم الفاتورة</td><td class="n">{{ $d['number'] }}</td></tr>
    <tr><td class="mu">نوع البيع</td><td style="text-align:left" class="b">{{ $d['channel'] }}</td></tr>
    @if($d['cashier'])<tr><td class="mu">الكاشير</td><td style="text-align:left" class="b">{{ $d['cashier'] }}</td></tr>@endif
</table>
<div class="hr"></div>
<table>
    <tr><td class="mu">البائع</td><td style="text-align:left" class="b">{{ $d['seller']['store'] }}</td></tr>
    @if($d['seller']['fl'])<tr><td class="mu">وثيقة العمل الحر</td><td class="n">{{ $d['seller']['fl'] }}</td></tr>@endif
    <tr><td class="mu">الوكيل بالعمولة</td><td style="text-align:left" class="b">{{ $d['agent']['legal'] ?: $d['agent']['name'] }}</td></tr>
    @if($d['agent']['unified'])<tr><td class="mu">السجل التجاري / الرقم الموحد</td><td class="n">{{ $d['agent']['unified'] }}</td></tr>@endif
</table>
<div class="note">يبيع الوكيل باسم البائع ولحسابه بموجب عقد وكالة بالعمولة رقم <b dir="ltr">{{ $d['contract'] }}</b></div>
<div class="hr"></div>
<table>
    <tr class="head"><td style="width:12%">الكمية</td><td>المنتج</td><td class="n" style="width:22%;font-weight:normal">سعر الوحدة</td><td class="n" style="width:24%;font-weight:normal">{{ $d['vat_on'] ? 'شامل الضريبة' : 'المبلغ' }}</td></tr>
    @foreach($d['items'] as $i)
        <tr><td class="b">{{ $i['qty'] }}</td><td class="b">{{ $i['name'] }}</td><td class="n">{{ $money($i['unit']) }}</td><td class="n">{{ $money($i['total']) }}</td></tr>
    @endforeach
</table>
<div class="hr2"></div>
<table>
    @if($d['vat_on'])
        <tr><td>المجموع الفرعي</td><td class="n">{{ $money($d['subtotal']) }}</td></tr>
        <tr><td>المبلغ الخاضع للضريبة</td><td class="n">{{ $money($d['subtotal']) }}</td></tr>
        <tr><td>ضريبة القيمة المضافة (15%)</td><td class="n">{{ $money($d['vat']) }}</td></tr>
        <tr><td colspan="2"><div class="hr2"></div></td></tr>
    @endif
    <tr style="font-size:{{ $pdf ? '11pt' : '18px' }}"><td><b>{{ $d['vat_on'] ? 'الإجمالي شامل الضريبة' : 'الإجمالي' }}</b></td><td class="n">{{ $money($d['total']) }} SAR</td></tr>
    <tr><td>طريقة الدفع</td><td style="text-align:left" class="b">{{ $d['method'] }}</td></tr>
    <tr><td>عدد المنتجات</td><td class="n">{{ $d['count'] }}</td></tr>
</table>
@if(! $d['vat_on'])<div class="c mu small" style="margin-top:4px">البائع غير مسجّل في ضريبة القيمة المضافة</div>@endif
@if($d['address'])<div class="hr"></div><div class="c mu">{{ $d['address'] }}</div>@endif
@if($d['vat_on'])
<div class="c" style="margin-top:{{ $pdf ? '2.5mm' : '12px' }}">
    @if($pdf)<barcode code="{{ $d['zatca_qr'] }}" type="QR" size="0.75" error="M" disableborder="1" />@elseif($zatcaSvg){!! $zatcaSvg !!}@endif
    <div class="small mu">رمز الفاتورة الإلكترونية — هيئة الزكاة والضريبة والجمارك</div>
</div>
@endif
<div class="c" style="margin-top:{{ $pdf ? '2.5mm' : '12px' }}">
    @if($pdf)<barcode code="{{ $d['url'] }}" type="QR" size="0.75" error="M" disableborder="1" />@elseif($qrSvg){!! $qrSvg !!}@endif
    <div class="small mu">كود التحقق: امسح الرمز وافتح فاتورتك الرقمية</div>
</div>
<div class="c b" style="margin-top:{{ $pdf ? '2mm' : '10px' }}">شكراً لزيارتكم {{ $d['agent']['name'] }}</div>
<div class="c mu small" style="margin-top:{{ $pdf ? '1.5mm' : '6px' }}">Powered by ZAD Sync</div>
@if(! $pdf)
    <div class="acts">
        <a href="{{ $d['pdf_url'] }}">تنزيل PDF</a>
        <a class="w" href="https://wa.me/?text={{ rawurlencode('فاتورتي من '.$d['agent']['name'].' رقم '.$d['number'].': '.$d['url']) }}">واتساب</a>
    </div>
@endif
</div>
@if(! $pdf)</body></html>@endif
