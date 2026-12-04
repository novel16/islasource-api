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

class OrderPaidCustomerMail extends Mailable implements ShouldQueue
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
            subject: "Payment Confirmed for Your IslaSource Order ({$this->order->reference})",
        );
    }

    public function content(): Content
    {
        $this->order->loadMissing(['quotation.items', 'payments']);
        $items = $this->order->quotation->items->where('is_available', true)->values();
        $paidPayment = $this->order->payments->firstWhere('status', 'Paid')
            ?? $this->order->payments->first();
        $methodLabel = OrderPayment::methodLabel($paidPayment?->payment_method);

        return new Content(
            view: 'mail.order-paid-customer',
            text: 'mail.order-paid-customer-text',
            with: [
                'order' => $this->order,
                'items' => $items,
                'orderUrl' => $this->orderUrl,
                'paymentMethodLabel' => $methodLabel,
                'paymentReference' => trim((string) ($paidPayment?->reference_number ?? '')),
                'paidAtManila' => $this->order->paid_at
                    ? $this->order->paid_at->copy()->timezone('Asia/Manila')->format('M j, Y, g:i A').' PHT'
                    : '',
                'formatPeso' => static fn (int $centavos): string => 'PHP '.number_format($centavos / 100, 2),
            ],
        );
    }
}
