@php
    $money = fn ($v) => number_format((float) $v, 2);
    $p = $d['partner'];
    $at = $d['issued_local'];
    $mm = fn ($px, $mmv) => $pdf ? $mmv.'mm' : $px.'px';
@endphp
@if(! $pdf)<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $d['title'] }} {{ $d['number'] }} — {{ $p['name'] }}</title>@endif
<style>
    body{font-family:{{ $pdf ? 'sans-serif' : '-apple-system,"SF Arabic","Segoe UI",Tahoma,sans-serif' }};font-size:{{ $pdf ? '9pt' : '15px' }};color:#000;margin:0;{{ $pdf ? '' : 'background:#eef0f3' }}}
    .paper{ {{ $pdf ? '' : 'max-width:380px;margin:16px auto;background:#fff;padding:18px 16px;box-shadow:0 8px 30px rgba(0,0,0,.08)' }} }
    .c{text-align:center}.mu{color:#333}.b{font-weight:bold}
    table{width:100%;border-collapse:collapse}
    td,th{padding:{{ $pdf ? '0.8mm 0' : '4px 0' }};vertical-align:top}
    .n{direction:ltr;text-align:left;font-weight:bold;white-space:nowrap}
    .hr{border-top:{{ $pdf ? '0.4mm' : '1.5px' }} dashed #000;margin:{{ $pdf ? '2mm 0' : '10px 0' }}}
    .hr2{border-top:{{ $pdf ? '0.6mm' : '2px' }} solid #000;margin:{{ $pdf ? '1.5mm 0' : '8px 0' }}}
    .items th{font-size:{{ $pdf ? '8pt' : '13px' }};border-bottom:{{ $pdf ? '0.5mm' : '2px' }} solid #000;border-top:{{ $pdf ? '0.5mm' : '2px' }} solid #000}
    .items td{border-bottom:{{ $pdf ? '0.2mm' : '1px' }} solid #888;font-weight:bold;word-wrap:break-word}
    .items .q,.items .m{text-align:center;direction:ltr;white-space:nowrap}
    .grand td{font-size:{{ $pdf ? '13pt' : '20px' }};font-weight:bold;border-top:{{ $pdf ? '0.6mm' : '2px' }} solid #000;border-bottom:{{ $pdf ? '0.6mm' : '2px' }} solid #000}
    .acts{display:flex;gap:8px;justify-content:center;margin:14px 0 4px}
    .acts a{flex:1;text-align:center;padding:11px 8px;border-radius:12px;background:#102B4E;color:#fff;text-decoration:none;font-weight:bold}
    .acts a.w{background:#1BAA4B}
</style>
@if(! $pdf)</head><body>@endif
<div class="paper">
{{-- 1. Header: everything centred --}}
<div class="c">
    @if($logo)<img src="{{ $logo }}" style="{{ $pdf ? 'width:22mm;height:22mm' : 'width:96px;height:96px;border-radius:50%;object-fit:cover' }}"><br>@endif
    <div class="b" style="font-size:{{ $pdf ? '17pt' : '26px' }}">{{ $p['name'] }}</div>
    <div class="b" style="font-size:{{ $pdf ? '11pt' : '17px' }};margin-top:{{ $mm(4, 1) }}">{{ $d['title'] }}</div>
    <div style="margin-top:{{ $mm(6, 1.5) }}">
        <div>البائع: <b>{{ $d['seller'] }}</b></div>
        @if($d['fl'])<div>وثيقة العمل الحر: <b dir="ltr">{{ $d['fl'] }}</b></div>@endif
        @if($d['agency'])<div>البائع بالوكالة: <b>{{ $p['legal'] ?: $p['name'] }}</b></div>@endif
        @if($p['cr'])<div>السجل التجاري: <b dir="ltr">{{ $p['cr'] }}</b></div>@endif
        @if($d['agency'] && $d['contract'])<div>رقم الوكالة: <b dir="ltr">{{ $d['contract'] }}</b></div>@endif
        @if($d['vat_number'])<div>الرقم الضريبي للبائع: <b dir="ltr">{{ $d['vat_number'] }}</b></div>@endif
    </div>
</div>

{{-- 2. The sale --}}
<div class="hr2"></div>
<table>
    <tr><td>رقم الفاتورة</td><td class="n">{{ $d['number'] }}</td></tr>
    <tr><td>تاريخ البيع</td><td class="n">{{ $at?->format('Y/m/d') }}</td></tr>
    <tr><td>وقت البيع</td><td class="n">{{ $at?->format('H:i') }}</td></tr>
    @if($d['cashier'])<tr><td>الكاشير</td><td style="text-align:left" class="b">{{ $d['cashier'] }}</td></tr>@endif
    @if(!empty($d['buyer']))<tr><td>العميل</td><td style="text-align:left" class="b">{{ $d['buyer'] }}</td></tr>@endif
    @if(!empty($d['buyer_vat']))<tr><td>الرقم الضريبي للعميل</td><td style="text-align:left" class="b" dir="ltr">{{ $d['buyer_vat'] }}</td></tr>@endif
    @if($d['branch'])<tr><td>الفرع</td><td style="text-align:left" class="b">{{ $d['branch'] }}</td></tr>@endif
    <tr><td>طريقة الدفع</td><td style="text-align:left" class="b">{{ $d['method_label'] }}</td></tr>
</table>

{{-- 3. Items: item | qty | price | total --}}
<table class="items" style="margin-top:{{ $mm(8, 2) }};table-layout:fixed">
    <tr><th style="text-align:right;width:46%">بيان الصنف</th><th class="q" style="width:12%">الكمية</th><th class="m" style="width:20%">السعر</th><th class="m" style="width:22%">الإجمالي</th></tr>
    @foreach($d['items'] as $i)
        <tr><td>{{ $i['name'] }}</td><td class="q">{{ $i['qty'] }}</td><td class="m">{{ $money($i['price']) }}</td><td class="m">{{ $money($i['total']) }}</td></tr>
    @endforeach
</table>

{{-- 4. Money --}}
<table style="margin-top:{{ $mm(8, 2) }}">
    <tr><td>{{ $d['vat'] !== null ? 'الإجمالي قبل الضريبة' : 'إجمالي المبيعات' }}</td><td class="n">{{ $money($d['before_tax']) }}</td></tr>
    <tr><td>الخصم</td><td class="n">{{ $money($d['discount']) }}</td></tr>
    @if($d['vat'] !== null)<tr><td>ضريبة القيمة المضافة (15%)</td><td class="n">{{ $money($d['vat']) }}</td></tr>@endif
    <tr class="grand"><td>الإجمالي النهائي</td><td class="n">{{ $money($d['total']) }} SAR</td></tr>
    @if($d['paid'] !== null)<tr><td>الإجمالي المدفوع</td><td class="n">{{ $money($d['paid']) }}</td></tr>@endif
    @if($d['net'] !== null)<tr><td>الصافي</td><td class="n">{{ $money($d['net']) }}</td></tr>@endif
    @if($d['change'] !== null)<tr><td>الباقي</td><td class="n">{{ $money($d['change']) }}</td></tr>@endif
    @if($d['cash'] !== null)<tr><td>المدفوع نقداً</td><td class="n">{{ $money($d['cash']) }}</td></tr>@endif
    @if($d['card'] !== null)<tr><td>المدفوع بالشبكة</td><td class="n">{{ $money($d['card']) }}</td></tr>@endif
    <tr><td>عدد القطع</td><td class="n">{{ $d['count'] }}</td></tr>
</table>

{{-- 5. Thanks and refund policy --}}
<div class="hr"></div>
<div class="c b" style="font-size:{{ $pdf ? '10.5pt' : '16px' }}">{{ $p['thanks'] }}</div>
<div class="c" style="margin-top:{{ $mm(4, 1) }};font-size:{{ $pdf ? '8pt' : '12.5px' }}">{{ $p['policy'] }}</div>
@if($p['phone'] || $p['address'])<div class="c mu" style="margin-top:{{ $mm(4, 1) }};font-size:{{ $pdf ? '8pt' : '12.5px' }}">{{ $p['address'] }}@if($p['phone']) • <span dir="ltr">{{ $p['phone'] }}</span>@endif</div>@endif

{{-- 6. ONE QR: ZATCA's when the seller is VAT-registered, otherwise the verification QR --}}
<div class="c" style="margin-top:{{ $mm(12, 3) }}">
    @if($pdf)
        <barcode code="{{ $d['qr'] }}" type="QR" size="{{ $d['qr_tax'] ? '1.68' : '1.7' }}" error="M" disableborder="1" />
    @elseif($qrSvg)
        {!! $qrSvg !!}
    @endif
    <div class="b" style="font-size:{{ $pdf ? '8.5pt' : '13px' }}">{{ $d['qr_tax'] ? 'رمز الفاتورة الإلكترونية' : 'كود التحقق من الفاتورة' }}</div>
</div>
<div class="c mu" style="margin-top:{{ $mm(8, 2) }};font-size:{{ $pdf ? '7.5pt' : '12px' }}">Powered by ZAD Sync</div>
@if(! $pdf)
    <div class="acts">
        <a href="{{ $d['pdf_url'] }}">تنزيل PDF</a>
        <a class="w" href="https://wa.me/?text={{ rawurlencode('فاتورتي من '.$p['name'].' رقم '.$d['number'].': '.$d['url']) }}">واتساب</a>
    </div>
@endif
</div>
@if(! $pdf)</body></html>@endif
