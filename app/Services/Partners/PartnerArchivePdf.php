<?php

namespace App\Services\Partners;

use Mpdf\Mpdf;

/**
 * PDFs of the financial archive. Invoices and credit notes are laid out as their real receipts, three per row,
 * filling A4 pages, each with its QR code (ZATCA TLV for VAT invoices, the public link otherwise).
 * Every document is written in small batches so a family with thousands of invoices never sits in memory at once.
 */
class PartnerArchivePdf
{
    /** Receipts per WriteHTML call: keeps mPDF's HTML parser fast. */
    private const BATCH = 60;

    private function mpdf(string $title): Mpdf
    {
        $temp = storage_path('app/private/archive-mpdf');
        if (! is_dir($temp)) {
            @mkdir($temp, 0775, true);
        }
        $pdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $temp,
            'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 12, 'margin_bottom' => 12, 'margin_header' => 4, 'margin_footer' => 4,
            'default_font' => 'dejavusans', 'default_font_size' => 7,
        ]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle($title);
        $pdf->SetCreator('ZAD Sync');
        $pdf->shrink_tables_to_fit = 1;
        $pdf->SetHTMLFooter('<div style="text-align:center;font-size:7pt;color:#777">'.e($title).' — صفحة {PAGENO} من {nbpg}</div>');
        $pdf->WriteHTML($this->css(), \Mpdf\HTMLParserMode::HEADER_CSS);

        return $pdf;
    }

    private function css(): string
    {
        return 'body{font-family:dejavusans;direction:rtl;color:#111}'
            .'table.grid{width:100%;border-collapse:separate;border-spacing:4px}'
            .'table.grid td.cell{width:33.33%;vertical-align:top;border:0.4pt solid #999;padding:4px;page-break-inside:avoid}'
            .'.t{font-weight:bold;font-size:8pt;text-align:center;border-bottom:0.3pt solid #bbb;padding-bottom:2px;margin-bottom:2px}'
            .'.m{font-size:6.6pt;line-height:1.35}'
            .'table.it{width:100%;border-collapse:collapse;margin-top:2px}'
            .'table.it td{font-size:6.4pt;border-bottom:0.2pt dotted #bbb;padding:1px 0}'
            .'.tot{font-weight:bold;font-size:7.4pt;margin-top:2px}'
            .'.q{text-align:center;margin-top:2px}'
            .'.cover h1{font-size:16pt;margin:0 0 6px}'
            .'.cover table{border-collapse:collapse;width:100%}'
            .'.cover td{border:0.4pt solid #bbb;padding:5px;font-size:9.5pt}'
            .'.cover td.k{background:#f3f3f3;width:40%;font-weight:bold}'
            .'.note{font-size:8pt;color:#555;margin-top:8px}';
    }

    private static function money(float $v): string
    {
        return number_format($v, 2);
    }

    /** One invoice (shape of PartnerAgencyInvoiceService::data / fromReceipt) as a receipt tile. */
    private function tile(array $d, ?string $extra): string
    {
        $issued = $d['issued_local'] ?? null;
        $rows = '';
        foreach ($d['items'] as $i) {
            $rows .= '<tr><td>'.e($i['name']).'</td><td style="text-align:center">'.(int) $i['qty'].'</td><td style="text-align:left">'.self::money((float) $i['total']).'</td></tr>';
        }
        $lines = [
            'البائع: '.e((string) $d['seller']).(! empty($d['fl']) ? ' • وثيقة عمل حر '.e($d['fl']) : ''),
        ];
        if (! empty($d['agency'])) {
            $lines[] = 'الوكيل: '.e((string) ($d['partner']['legal'] ?: $d['partner']['name'])).' • عقد '.e((string) $d['contract']);
        }
        if (! empty($d['vat_number'])) {
            $lines[] = 'الرقم الضريبي: '.e($d['vat_number']);
        }
        $lines[] = 'رقم: '.e((string) $d['number']).' • '.($issued ? $issued->format('Y-m-d H:i') : '');
        $lines[] = 'الكاشير: '.e((string) ($d['cashier'] ?? '—')).' • الدفع: '.e((string) $d['method_label']);
        if (! empty($d['buyer'])) {
            $lines[] = 'العميل: '.e($d['buyer']).(! empty($d['buyer_vat']) ? ' • ضريبي '.e($d['buyer_vat']) : '');
        }
        if ($extra) {
            $lines[] = e($extra);
        }
        $totals = '';
        if (($d['discount'] ?? 0) > 0) {
            $totals .= 'الخصم: '.self::money((float) $d['discount']).'<br>';
        }
        if ($d['vat'] !== null) {
            $totals .= 'قبل الضريبة: '.self::money((float) $d['before_tax']).' • الضريبة 15%: '.self::money((float) $d['vat']).'<br>';
        }
        $totals .= 'الإجمالي: '.self::money((float) $d['total']).' ر.س';
        $qr = (string) ($d['qr'] ?? '');

        return '<td class="cell"><div class="t">'.e((string) $d['title']).'</div><div class="m">'.implode('<br>', $lines).'</div>'
            .'<table class="it">'.$rows.'</table><div class="tot">'.$totals.'</div>'
            .($qr !== '' ? '<div class="q"><barcode code="'.e($qr).'" type="QR" size="0.55" error="M" disableborder="1" /></div>' : '')
            .'</td>';
    }

    /** @param array<int, array{0: array, 1: ?string}> $docs */
    private function grid(array $docs): string
    {
        $html = '<table class="grid">';
        foreach (array_chunk($docs, 3) as $row) {
            $html .= '<tr>';
            foreach ($row as [$d, $extra]) {
                $html .= $this->tile($d, $extra);
            }
            for ($i = count($row); $i < 3; $i++) {
                $html .= '<td></td>';
            }
            $html .= '</tr>';
        }

        return $html.'</table>';
    }

    private function cover(string $title, array $rows, ?string $note): string
    {
        $html = '<div class="cover"><h1>'.e($title).'</h1><table>';
        foreach ($rows as [$k, $v]) {
            $html .= '<tr><td class="k">'.e($k).'</td><td>'.e((string) $v).'</td></tr>';
        }

        return $html.'</table>'.($note ? '<div class="note">'.e($note).'</div>' : '').'</div>';
    }

    /**
     * Writes a document with a cover page followed by the receipts, pulled in batches from $docs.
     *
     * @param iterable<array{0: array, 1: ?string}> $docs
     * @param callable(int): void|null $tick called after each batch with the number written
     */
    public function receipts(string $path, string $title, array $cover, ?string $note, iterable $docs, ?callable $tick = null): int
    {
        $pdf = $this->mpdf($title);
        $pdf->WriteHTML($this->cover($title, $cover, $note), \Mpdf\HTMLParserMode::HTML_BODY);
        $pdf->AddPage();
        $batch = [];
        $count = 0;
        foreach ($docs as $doc) {
            $batch[] = $doc;
            if (count($batch) === self::BATCH) {
                $pdf->WriteHTML($this->grid($batch), \Mpdf\HTMLParserMode::HTML_BODY);
                $count += count($batch);
                $batch = [];
                if ($tick) {
                    $tick($count);
                }
            }
        }
        if ($batch) {
            $pdf->WriteHTML($this->grid($batch), \Mpdf\HTMLParserMode::HTML_BODY);
            $count += count($batch);
            if ($tick) {
                $tick($count);
            }
        }
        if ($count === 0) {
            $pdf->WriteHTML('<p>لا توجد مستندات في هذه الفترة.</p>', \Mpdf\HTMLParserMode::HTML_BODY);
        }
        $pdf->Output($path, \Mpdf\Output\Destination::FILE);

        return $count;
    }

    /** A signed agency contract: its full text, the parties and the family's signature (and the partner's stamp). */
    public function contract(string $path, object $c, string $familyName): void
    {
        $pdf = $this->mpdf('عقد '.$c->contract_number);
        $pdf->SetDefaultFontSize(10);
        $img = fn (?string $data) => is_string($data) && preg_match('#^data:image/(png|jpe?g);base64,#', $data)
            ? '<img src="'.e($data).'" style="max-height:110px;max-width:260px">' : '';
        $html = '<h1 style="font-size:15pt">'.e($c->title).'</h1>'
            .'<table style="width:100%;border-collapse:collapse;font-size:9pt">'
            .'<tr><td style="border:0.4pt solid #bbb;padding:4px;background:#f3f3f3">رقم العقد</td><td style="border:0.4pt solid #bbb;padding:4px">'.e($c->contract_number).'</td>'
            .'<td style="border:0.4pt solid #bbb;padding:4px;background:#f3f3f3">الإصدار</td><td style="border:0.4pt solid #bbb;padding:4px">'.(int) $c->version.'</td></tr>'
            .'<tr><td style="border:0.4pt solid #bbb;padding:4px;background:#f3f3f3">الأسرة</td><td style="border:0.4pt solid #bbb;padding:4px">'.e($familyName).'</td>'
            .'<td style="border:0.4pt solid #bbb;padding:4px;background:#f3f3f3">تاريخ التوقيع</td><td style="border:0.4pt solid #bbb;padding:4px">'
            .e(\Illuminate\Support\Carbon::parse($c->signed_at)->timezone('Asia/Riyadh')->format('Y-m-d H:i')).'</td></tr>'
            .'<tr><td style="border:0.4pt solid #bbb;padding:4px;background:#f3f3f3">الحالة</td><td colspan="3" style="border:0.4pt solid #bbb;padding:4px">'
            .($c->status === 'signed' ? 'موقّع وساري' : 'ملغى'.($c->revoked_at ? ' في '.e((string) $c->revoked_at) : '').($c->revoke_reason ? ' — '.e($c->revoke_reason) : '')).'</td></tr>'
            .'</table><div style="margin-top:10px;font-size:10pt;line-height:1.8">'.nl2br(e($c->body)).'</div>'
            .'<table style="width:100%;margin-top:18px"><tr>'
            .'<td style="width:50%;vertical-align:top">توقيع الأسرة (الموكِّل):<br>'.$img($c->signature).'</td>'
            .'<td style="width:50%;vertical-align:top">ختم الوكيل:<br>'.$img($c->stamp ?? null).'</td>'
            .'</tr></table>'
            .'<div class="note">وُقّع إلكترونياً'.(! empty($c->ip) ? ' من العنوان '.e($c->ip) : '').'. نسخة مستخرجة من السجل الأصلي في زاد سينك.</div>';
        $pdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
        $pdf->Output($path, \Mpdf\Output\Destination::FILE);
    }

    /** A simple table document (the partner summary). */
    public function table(string $path, string $title, array $cover, array $rows, ?string $note = null): void
    {
        $pdf = $this->mpdf($title);
        $html = $this->cover($title, $cover, $note);
        if ($rows) {
            $html .= '<table style="width:100%;border-collapse:collapse;margin-top:10px">';
            foreach ($rows as $n => $row) {
                $html .= '<tr>';
                foreach ($row as $v) {
                    $html .= '<td style="border:0.3pt solid #bbb;padding:3px;font-size:7.5pt'.($n === 0 ? ';background:#f3f3f3;font-weight:bold' : '').'">'
                        .e(is_float($v) ? self::money($v) : (string) $v).'</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</table>';
        }
        $pdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
        $pdf->Output($path, \Mpdf\Output\Destination::FILE);
    }

    /**
     * Photographed documents (supplier invoices, expense receipts): a cover, then each photo with its details,
     * two to a page, in the order given (oldest to newest).
     *
     * @param iterable<array{rows: array<int, array{0: string, 1: string}>, image: ?string}> $items image = local file path
     */
    public function photos(string $path, string $title, array $cover, ?string $note, iterable $items): int
    {
        $pdf = $this->mpdf($title);
        $pdf->WriteHTML($this->cover($title, $cover, $note), \Mpdf\HTMLParserMode::HTML_BODY);
        $n = 0;
        foreach ($items as $it) {
            if ($n % 2 === 0) {
                $pdf->AddPage();
            }
            $html = '<div style="border:0.4pt solid #999;padding:5px;margin-bottom:6px;page-break-inside:avoid">'
                .'<table style="width:100%;border-collapse:collapse">';
            foreach ($it['rows'] as [$k, $v]) {
                $html .= '<tr><td style="width:28%;background:#f3f3f3;border:0.3pt solid #ccc;padding:2px 4px;font-size:7.5pt;font-weight:bold">'.e($k)
                    .'</td><td style="border:0.3pt solid #ccc;padding:2px 4px;font-size:7.5pt">'.e((string) $v).'</td></tr>';
            }
            $html .= '</table>';
            $html .= ! empty($it['image']) && is_file($it['image'])
                ? '<div style="text-align:center;margin-top:4px"><img src="'.e($it['image']).'" style="max-height:95mm;max-width:180mm" /></div>'
                : '<div style="text-align:center;color:#999;padding:20px">الصورة غير متاحة</div>';
            $pdf->WriteHTML($html.'</div>', \Mpdf\HTMLParserMode::HTML_BODY);
            $n++;
        }
        if ($n === 0) {
            $pdf->WriteHTML('<p>لا توجد مستندات في هذه الفترة.</p>', \Mpdf\HTMLParserMode::HTML_BODY);
        }
        $pdf->Output($path, \Mpdf\Output\Destination::FILE);

        return $n;
    }
}
