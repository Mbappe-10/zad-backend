@php $pdf = $pdf ?? false; $money = fn ($v) => number_format((float) $v, 2); @endphp
@if(! $pdf)<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ملخص المشتريات — {{ $p['name'] }}</title>@endif
<style>
    body{font-family:{{ $pdf ? 'sans-serif' : '-apple-system,"SF Arabic","Segoe UI",Tahoma,sans-serif' }};font-size:{{ $pdf ? '9pt' : '15px' }};{{ $pdf ? '' : 'background:#eef0f3' }};margin:0;color:#000}
    .paper{ {{ $pdf ? '' : 'max-width:380px;margin:16px auto;background:#fff;padding:18px 16px;box-shadow:0 8px 30px rgba(0,0,0,.08)' }} }
    .c{text-align:center}.mu{color:#333}.b{font-weight:bold}
    table{width:100%;border-collapse:collapse} td{padding:{{ $pdf ? '1.2mm 0' : '8px 0' }};border-bottom:{{ $pdf ? '0.2mm' : '1px' }} dashed #777;vertical-align:top}
    .n{direction:ltr;text-align:left;font-weight:bold;white-space:nowrap}
    a{color:#000;text-decoration:none}
</style>
@if(! $pdf)</head><body>@endif
<div class="paper">
<div class="c">
    <div class="b" style="font-size:{{ $pdf ? '17pt' : '26px' }}">{{ $p['name'] }}</div>
    <div class="b" style="font-size:{{ $pdf ? '11pt' : '17px' }}">ملخص المشتريات</div>
    <div class="mu" style="font-size:{{ $pdf ? '8pt' : '13px' }}">طلب واحد من أكثر من بائع: لكل بائع فاتورته المستقلة</div>
    @if($orderNumber)<div style="margin-top:1mm">رقم الطلب: <b dir="ltr">{{ $orderNumber }}</b></div>@endif
</div>
<table style="margin-top:{{ $pdf ? '2mm' : '10px' }}">
@foreach($sales as $s)
    <tr><td><a href="{{ $invoices->publicUrl($s) }}"><b>{{ ((array) $s->seller)['store_name'] ?? '' }}</b><br><span class="mu" dir="ltr">{{ $s->invoice_number }}</span>@if((float) $s->vat > 0)<br><span class="mu">شامل الضريبة {{ $money($s->vat) }}</span>@endif</a></td>
        <td class="n">{{ $money($s->total) }} SAR</td></tr>
@endforeach
    <tr><td class="b" style="font-size:{{ $pdf ? '13pt' : '20px' }};border-bottom:{{ $pdf ? '0.6mm' : '2px' }} solid #000">الإجمالي ({{ $sales->count() }} فواتير)</td>
        <td class="n" style="font-size:{{ $pdf ? '13pt' : '20px' }};border-bottom:{{ $pdf ? '0.6mm' : '2px' }} solid #000">{{ $money($sales->sum('total')) }} SAR</td></tr>
</table>
<div class="c" style="margin-top:{{ $pdf ? '3mm' : '12px' }}">
    @if($pdf)<barcode code="{{ $url }}" type="QR" size="1.25" error="M" disableborder="1" />@else{!! $qr !!}@endif
    <div class="b" style="font-size:{{ $pdf ? '8.5pt' : '13px' }}">امسح لفتح جميع الفواتير</div>
</div>
<div class="c mu" style="margin-top:2mm;font-size:{{ $pdf ? '7.5pt' : '12px' }}">Powered by ZAD Sync</div>
</div>
@if(! $pdf)</body></html>@endif
