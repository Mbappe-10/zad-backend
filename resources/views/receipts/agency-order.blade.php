<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ملخص المشتريات — {{ $agent['name'] ?? '' }}</title>
<style>
    body{font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,sans-serif;background:#eef0f3;margin:0;color:#111}
    .paper{max-width:380px;margin:16px auto;background:#fff;padding:18px 16px;box-shadow:0 8px 30px rgba(0,0,0,.08)}
    .c{text-align:center}.mu{color:#555}.b{font-weight:bold}
    a.row{display:flex;justify-content:space-between;padding:12px 0;border-bottom:1px dashed #999;color:#111;text-decoration:none}
    .n{direction:ltr;font-weight:bold}
</style></head><body><div class="paper">
<div class="c"><b style="font-size:24px">{{ $agent['name'] ?? '' }}</b><br><b>ملخص المشتريات</b>
<div class="mu" style="font-size:13px">طلب واحد من أكثر من مورد: لكل مورد فاتورته المستقلة</div></div>
<div style="margin-top:12px">
@foreach($sales as $s)
    <a class="row" href="{{ $invoices->publicUrl($s) }}"><span><b>{{ ((array) $s->seller)['store_name'] ?? '' }}</b><br><span class="mu" style="font-size:12px">{{ $s->invoice_number }}</span></span><span class="n">{{ number_format((float) $s->total, 2) }} SAR</span></a>
@endforeach
</div>
<div class="c b" style="margin-top:12px;font-size:18px">الإجمالي <span class="n">{{ number_format((float) $sales->sum('total'), 2) }} SAR</span></div>
<div class="c" style="margin-top:12px">{!! $qr !!}<div class="mu" style="font-size:12px">كود التحقق للملخص</div></div>
<div class="c mu" style="margin-top:8px;font-size:12px">Powered by ZAD Sync</div>
</div></body></html>
