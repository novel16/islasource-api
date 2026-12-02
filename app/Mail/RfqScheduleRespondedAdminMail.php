<?php

namespace App\Mail;

use App\Models\Rfq;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RfqScheduleRespondedAdminMail extends Mailable implements ShouldQueue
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
        $action = $this->rfq->schedule_status === 'Accepted'
            ? 'Agreed to Wait'
            : 'Cancelled Request';

        return new Envelope(
            subject: "[IslaSource Admin] {$this->rfq->customer_name} {$action} ({$this->rfq->reference})",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.rfq-schedule-responded-admin',
            text: 'mail.rfq-schedule-responded-admin-text',
            with: [
                'rfq' => $this->rfq,
                'adminUrl' => $this->adminUrl,
            ],
        );
    }
}
