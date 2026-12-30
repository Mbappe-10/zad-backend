<?php

namespace App\Mail;

use App\Models\FamilyStorePurchase;
use App\Services\App\CashierZadService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The paid subscription receipt (PDF) sent to the shop's email. */
class SubscriptionReceiptMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly FamilyStorePurchase $purchase,
        public readonly string $storeName,
        private readonly string $pdf,
    ) {}

    /** «كاشير زاد برو — الباقة السنوية», or the plan name as the invoice prints it. */
    public function planTitle(): string
    {
        $name = (string) ($this->purchase->receipt_snapshot['plan_name'] ?? 'باقة زاد سينك');
        if ($this->purchase->plan_code !== CashierZadService::PLAN_CODE) {
            return $name;
        }
        $period = match ((int) $this->purchase->duration_days) {
            1 => 'الباقة اليومية', 7 => 'الباقة الأسبوعية', 30 => 'الباقة الشهرية', 365 => 'الباقة السنوية',
            default => $this->purchase->duration_days.' يوم',
        };

        return $name.' — '.$period;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'تم اشتراكك في '.$this->planTitle().' — فاتورة '.$this->purchase->receipt_number);
    }

    public function content(): Content
    {
        return new Content(htmlString: view('mail.subscription-receipt', [
            'purchase' => $this->purchase,
            'storeName' => $this->storeName,
            'planTitle' => $this->planTitle(),
            'endsAt' => $this->purchase->receipt_snapshot['ends_at'] ?? null,
            'amount' => number_format($this->purchase->amount_halalas / 100, 2),
        ])->render());
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, 'zad-receipt-'.$this->purchase->receipt_number.'.pdf')->withMime('application/pdf')];
    }
}
