<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderStatusUpdatedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Order $order,
        public string $orderUrl,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Order Update ({$this->order->reference}): {$this->order->status}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-status-updated',
            text: 'mail.order-status-updated-text',
            with: [
                'order' => $this->order,
                'orderUrl' => $this->orderUrl,
            ],
        );
    }
}
