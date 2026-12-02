<?php

namespace App\Mail;

use App\Models\Rfq;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RfqReceivedAdminMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Rfq $rfq,
        public string $adminUrl,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "New Quote Request ({$this->rfq->reference}) — {$this->rfq->customer_name}",
        );
    }

    public function content(): Content
    {
        $this->rfq->loadMissing('items');

        return new Content(
            view: 'mail.rfq-received-admin',
            text: 'mail.rfq-received-admin-text',
            with: [
                'rfq' => $this->rfq,
                'items' => $this->rfq->items,
                'adminUrl' => $this->adminUrl,
                'submittedAtManila' => $this->rfq->created_at
                    ? $this->rfq->created_at->copy()->timezone('Asia/Manila')->format('M j, Y, g:i A').' PHT'
                    : '',
            ],
        );
    }
}
