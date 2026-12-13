@php $pdf = $pdf ?? false; $money = fn ($v) => number_format((float) $v, 2); @endphp
@if(! $pdf)<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>إيصال مجمّع {{ $m->number }} — {{ $p['name'] }}</title>@endif
<style>
    body{font-family:{{ $pdf ? 'sans-serif' : '-apple-system,"SF Arabic","Segoe UI",Tahoma,sans-serif' }};font-size:{{ $pdf ? '9pt' : '15px' }};{{ $pdf ? '' : 'background:#eef0f3' }};margin:0;color:#000}
    .paper{ {{ $pdf ? '' : 'max-width:380px;margin:16px auto;background:#fff;padding:18px 16px;box-shadow:0 8px 30px rgba(0,0,0,.08)' }} }
    .c{text-align:center}.mu{color:#333}.b{font-weight:bold}
    table{width:100%;border-collapse:collapse} td{padding:{{ $pdf ? '1mm 0' : '6px 0' }};vertical-align:top}
    .inv td{border-top:{{ $pdf ? '0.3mm' : '1px' }} dashed #777}
    .it td{font-size:{{ $pdf ? '8pt' : '13px' }};padding:{{ $pdf ? '0.4mm 0' : '2px 0' }}}
    .n{direction:ltr;text-align:left;white-space:nowrap}
    .warn{border:{{ $pdf ? '0.3mm' : '1px' }} solid #000;padding:{{ $pdf ? '1.5mm' : '8px' }};margin:{{ $pdf ? '2mm 0' : '10px 0' }};font-size:{{ $pdf ? '8pt' : '13px' }}}
    a{color:#000;text-decoration:none}
</style>
@if(! $pdf)</head><body>@endif
<div class="paper">
<div class="c">
    <div class="b" style="font-size:{{ $pdf ? '16pt' : '24px' }}">{{ $p['name'] }}</div>
    <div class="b" style="font-size:{{ $pdf ? '11pt' : '17px' }}">إيصال مجمّع</div>
    <div>رقم: <b dir="ltr">{{ $m->number }}</b></div>
    <div class="mu">{{ $at->format('Y-m-d H:i') }}@if($m->cashier_name) • الكاشير: {{ $m->cashier_name }}@endif</div>
    @if($m->customer_name)<div class="mu">العميل: {{ $m->customer_name }}</div>@endif
</div>
<div class="warn c">هذا إيصال للعميل وليس فاتورة ضريبية. لكل أسرة فاتورتها الرسمية المستقلة أدناه.</div>
<table>
@foreach($sales as $s)
    <tr class="inv"><td colspan="2"><a href="{{ $invoices->publicUrl($s) }}"><b>{{ ((array) $s->seller)['store_name'] ?? '' }}</b> — <span dir="ltr">{{ $s->invoice_number }}</span></a></td></tr>
    @foreach($s->items as $i)
        <tr class="it"><td>{{ (int) $i->qty }} × {{ $i->name }}</td><td class="n">{{ $money($i->line_total) }}</td></tr>
    @endforeach
    <tr class="it"><td class="b">مجموع الفاتورة @if((float) $s->vat > 0)(شامل ضريبة {{ $money($s->vat) }})@endif</td><td class="n b">{{ $money($s->total) }}</td></tr>
@endforeach
    <tr class="inv"><td class="b" style="font-size:{{ $pdf ? '12pt' : '19px' }}">الإجمالي ({{ $sales->count() }} فواتير)</td>
        <td class="n b" style="font-size:{{ $pdf ? '12pt' : '19px' }}">{{ $money($m->total) }} SAR</td></tr>
</table>
<div class="c" style="margin-top:{{ $pdf ? '3mm' : '12px' }}">
    @if($pdf)<barcode code="{{ $url }}" type="QR" size="1.5" error="M" disableborder="1" />@else{!! $qr !!}@endif
    <div class="b" style="font-size:{{ $pdf ? '8.5pt' : '13px' }}">امسح لفتح الإيصال وفواتير الأسر</div>
</div>
@if(! empty($p['policy']))<div class="c mu" style="margin-top:2mm;font-size:{{ $pdf ? '7.5pt' : '12px' }}">{{ $p['policy'] }}</div>@endif
<div class="c mu" style="margin-top:2mm;font-size:{{ $pdf ? '7.5pt' : '12px' }}">Powered by ZAD Sync</div>
</div>
@if(! $pdf)</body></html>@endif
