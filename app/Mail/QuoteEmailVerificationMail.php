<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class QuoteEmailVerificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 15];

    public function __construct(
        public string $customerName,
        public string $code,
        public int $validMinutes = 10,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->code} is your IslaSource Seafoods verification code",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.quote-email-verification',
            text: 'mail.quote-email-verification-text',
            with: [
                'customerName' => $this->customerName,
                'code' => $this->code,
                'validMinutes' => $this->validMinutes,
            ],
        );
    }
}
