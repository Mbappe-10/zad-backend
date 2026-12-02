<?php

namespace App\Mail;

use App\Models\FamilyStorePurchase;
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

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'فاتورة اشتراكك في ذات سنك — '.$this->purchase->receipt_number);
    }

    public function content(): Content
    {
        return new Content(htmlString: view('mail.subscription-receipt', [
            'purchase' => $this->purchase,
            'storeName' => $this->storeName,
            'amount' => number_format($this->purchase->amount_halalas / 100, 2),
        ])->render());
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, 'zad-receipt-'.$this->purchase->receipt_number.'.pdf')->withMime('application/pdf')];
    }
}
