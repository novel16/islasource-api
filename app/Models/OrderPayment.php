<?php

namespace App\Models;

use Database\Factories\OrderPaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_id', 'provider', 'payment_method', 'status', 'amount_centavos',
    'reference_number',
    'paymongo_checkout_session_id', 'paymongo_payment_id', 'paymongo_payment_intent_id',
    'checkout_url',
    'proof_path', 'proof_mime', 'proof_original_name', 'submitted_at',
    'reviewed_by', 'reviewed_at',
    'paid_at', 'failure_reason', 'rejection_reason',
])]
class OrderPayment extends Model
{
    /** @use HasFactory<OrderPaymentFactory> */
    use HasFactory;

    public const array MANUAL_METHODS = ['gcash', 'maya'];

    public static function methodLabel(?string $method): string
    {
        return match (strtolower(trim((string) $method))) {
            'gcash' => 'GCash',
            'maya' => 'Maya',
            'qrph' => 'QR Ph',
            default => 'QR Ph',
        };
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_centavos' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
