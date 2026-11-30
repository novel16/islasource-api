<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderReview;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderAdminAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly string $adminUrl,
        public readonly string $alertType,
        public readonly ?OrderReview $review = null,
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->alertType === 'review'
            ? "[IslaSource Admin] New Customer Review (Pending) on {$this->order->reference}"
            : "[IslaSource Admin] Customer Confirmed Order Received ({$this->order->reference})";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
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
