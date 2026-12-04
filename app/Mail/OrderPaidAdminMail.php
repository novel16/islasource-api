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

class OrderPaidAdminMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Order $order,
        public string $adminUrl,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $methodLabel = $this->resolvedPaymentMethodLabel();

        return new Envelope(
            subject: "Order Paid via {$methodLabel} ({$this->order->reference}) — Ready to Source",
        );
    }

    public function content(): Content
    {
        $this->order->loadMissing(['quotation.items', 'payments']);
        $items = $this->order->quotation->items->where('is_available', true)->values();
        $paidPayment = $this->resolvedPaidPayment();
        $methodLabel = $this->resolvedPaymentMethodLabel();
        $isManual = $paidPayment?->provider === 'manual';

        return new Content(
            view: 'mail.order-paid-admin',
            text: 'mail.order-paid-admin-text',
            with: [
                'order' => $this->order,
                'items' => $items,
                'adminUrl' => $this->adminUrl,
                'paymentMethodLabel' => $methodLabel,
                'isManualPayment' => $isManual,
                'paymentReference' => trim((string) ($paidPayment?->reference_number ?? '')),
                'paidAtManila' => $this->order->paid_at
                    ? $this->order->paid_at->copy()->timezone('Asia/Manila')->format('M j, Y, g:i A').' PHT'
                    : '',
                'formatPeso' => static fn (int $centavos): string => 'PHP '.number_format($centavos / 100, 2),
            ],
        );
    }

    private function resolvedPaidPayment(): ?OrderPayment
    {
        $this->order->loadMissing('payments');

        return $this->order->payments->firstWhere('status', 'Paid')
            ?? $this->order->payments->first();
    }

    private function resolvedPaymentMethodLabel(): string
    {
        return OrderPayment::methodLabel($this->resolvedPaidPayment()?->payment_method);
    }
}
