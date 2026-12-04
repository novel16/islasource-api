<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderPaymentRejectedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Order $order,
        public OrderPayment $payment,
        public string $orderUrl,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Action Needed: Please Re-upload Payment Receipt ({$this->order->reference})",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-payment-rejected',
            text: 'mail.order-payment-rejected-text',
            with: [
                'order' => $this->order,
                'payment' => $this->payment,
                'orderUrl' => $this->orderUrl,
                'walletLabel' => OrderPayment::methodLabel($this->payment->payment_method),
            ],
        );
    }
}
