<?php

namespace App\Http\Resources\Api\V1\Admin\Orders;

use App\Models\OrderPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrderPayment */
class OrderPaymentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'provider' => $this->provider,
            'payment_method' => $this->payment_method,
            'method_label' => OrderPayment::methodLabel($this->payment_method),
            'status' => $this->status,
            'amount_centavos' => (int) $this->amount_centavos,
            'reference_number' => $this->reference_number ?? '',
            'has_proof' => is_string($this->proof_path) && $this->proof_path !== '',
            'proof_mime' => $this->proof_mime ?? '',
            'proof_original_name' => $this->proof_original_name ?? '',
            'submitted_at' => $this->submitted_at?->toISOString(),
            'reviewed_at' => $this->reviewed_at?->toISOString(),
            'reviewed_by_name' => $this->relationLoaded('reviewer') ? ($this->reviewer?->name ?? '') : '',
            'rejection_reason' => $this->rejection_reason ?? '',
            'paymongo_checkout_session_id' => $this->paymongo_checkout_session_id,
            'paymongo_payment_id' => $this->paymongo_payment_id,
            'paid_at' => $this->paid_at?->toISOString(),
            'failure_reason' => $this->failure_reason ?? '',
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
