<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderPayment;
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
        public ?OrderPayment $payment = null,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->alertType) {
            'review' => "[IslaSource Admin] New Customer Review (Pending) on {$this->order->reference}",
            'payment_submitted' => "[IslaSource Admin] Payment Receipt Submitted for Verification ({$this->order->reference})",
            default => "[IslaSource Admin] Customer Confirmed Order Received ({$this->order->reference})",
        };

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
                'payment' => $this->payment,
                'walletLabel' => $this->payment ? OrderPayment::methodLabel($this->payment->payment_method) : 'Manual Payment',
            ],
        );
    }
}
