<?php

namespace App\Mail;

use App\Models\Quotation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class QuotationSentMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        public Quotation $quotation,
        public string $shareUrl,
        public ?int $queuedAtTimestamp = null,
    ) {
        $this->queuedAtTimestamp ??= now()->getTimestamp();
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $suffix = $this->quotation->version > 1 ? " (Revised v{$this->quotation->version})" : '';

        return new Envelope(
            subject: "Your IslaSource Seafoods Quotation ({$this->quotation->reference}){$suffix}",
        );
    }

    public function content(): Content
    {
        $this->quotation->loadMissing(['items', 'rfq']);
        $availableItems = $this->quotation->items->where('is_available', true)->values();
        $unavailableItems = $this->quotation->items->where('is_available', false)->values();
        $validUntilManila = $this->quotation->valid_until
            ? $this->quotation->valid_until->copy()->timezone('Asia/Manila')->format('M j, Y, g:i A').' PHT'
            : '';

        return new Content(
            view: 'mail.quotation-sent',
            text: 'mail.quotation-sent-text',
            with: [
                'quotation' => $this->quotation,
                'rfq' => $this->quotation->rfq,
                'shareUrl' => $this->shareUrl,
                'availableItems' => $availableItems,
                'unavailableItems' => $unavailableItems,
                'validUntilManila' => $validUntilManila,
                'formatPeso' => static fn (int $centavos): string => 'PHP '.number_format($centavos / 100, 2),
            ],
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Queued quotation email failed permanently.', [
            'quotation_id' => $this->quotation->id,
            'reference' => $this->quotation->reference,
            'exception' => $exception->getMessage(),
        ]);

        try {
            $fresh = $this->quotation->fresh();
            if ($fresh === null || $fresh->status !== 'Sent') {
                return;
            }

            if (
                $this->queuedAtTimestamp !== null
                && $fresh->last_emailed_at !== null
                && $fresh->last_emailed_at->getTimestamp() > $this->queuedAtTimestamp
            ) {
                return;
            }

            $fresh->forceFill([
                'last_email_error' => 'Email delivery failed. You can copy the quote link or retry sending.',
            ])->save();
        } catch (Throwable $saveException) {
            Log::error('Failed to record permanent quotation email failure.', [
                'quotation_id' => $this->quotation->id,
                'exception' => $saveException->getMessage(),
            ]);
        }
    }
}
