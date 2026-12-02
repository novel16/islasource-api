<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderReview;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderAdminAlertMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Order $order,
        public string $adminUrl,
        public string $alertType,
        public ?OrderReview $review = null,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $subject = $this->alertType === 'review'
            ? "[IslaSource Admin] New Customer Review (Pending) on {$this->order->reference}"
            : "[IslaSource Admin] Customer Confirmed Order Received ({$this->order->reference})";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        $this->review?->loadMissing('items');

        return new Content(
            view: 'mail.order-admin-alert',
            text: 'mail.order-admin-alert-text',
            with: [
                'order' => $this->order,
                'adminUrl' => $this->adminUrl,
                'alertType' => $this->alertType,
                'review' => $this->review,
            ],
        );
    }
}
