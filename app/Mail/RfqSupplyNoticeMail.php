<?php

namespace App\Mail;

use App\Models\Rfq;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RfqSupplyNoticeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Rfq $rfq,
        public string $mode,
        public string $actionUrl,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $subject = $this->mode === 'reschedule'
            ? "Supply & Delivery Schedule Update for Request {$this->rfq->reference}"
            : "Availability Update for Your Request ({$this->rfq->reference})";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.rfq-supply-notice',
            text: 'mail.rfq-supply-notice-text',
            with: [
                'rfq' => $this->rfq,
                'mode' => $this->mode,
                'actionUrl' => $this->actionUrl,
            ],
        );
    }
}
