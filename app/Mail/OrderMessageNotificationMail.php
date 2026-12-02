<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\OrderMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderMessageNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Order $order,
        public OrderMessage $orderMessage,
        public string $replyUrl,
        public bool $forAdmin,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $subject = $this->forAdmin
            ? "[IslaSource Admin] New Customer Message on Order {$this->order->reference}"
            : "New Message on Your IslaSource Order ({$this->order->reference})";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.order-message-notification',
            text: 'mail.order-message-notification-text',
            with: [
                'order' => $this->order,
                'orderMessage' => $this->orderMessage,
                'replyUrl' => $this->replyUrl,
                'forAdmin' => $this->forAdmin,
            ],
        );
    }
}
