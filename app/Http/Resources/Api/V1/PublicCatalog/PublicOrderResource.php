<?php

namespace App\Http\Resources\Api\V1\PublicCatalog;

use App\Http\Resources\Api\V1\Orders\OrderMessageResource;
use App\Http\Resources\Api\V1\Orders\OrderReviewResource;
use App\Models\Order;
use App\Models\OrderReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class PublicOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $availableItems = $this->quotation->items->where('is_available', true)->values();

        return [
            'reference' => $this->reference,
            'quotation_reference' => $this->quotation->reference,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => 'QR Ph',
            'customer_name' => $this->customer_name,
            'delivery_location' => $this->delivery_location,
            'requested_delivery_date' => $this->requested_delivery_date?->toDateString(),
            'confirmed_delivery_date' => $this->confirmed_delivery_date?->toDateString(),
            'items' => PublicQuotationItemResource::collection($availableItems),
            'messages' => $this->whenLoaded('messages', fn () => OrderMessageResource::collection($this->messages)),
            'masked_author_preview' => OrderReview::maskBuyerIdentity($this->customer_name, $this->delivery_location),
            'review' => $this->whenLoaded('review', fn () => $this->review !== null ? new OrderReviewResource($this->review) : null),
            'subtotal_centavos' => (int) $this->subtotal_centavos,
            'delivery_centavos' => (int) $this->delivery_centavos,
            'total_centavos' => (int) $this->total_centavos,
            'paid_centavos' => (int) $this->paid_centavos,
            'paid_at' => $this->paid_at?->toISOString(),
            'packed_at' => $this->packed_at?->toISOString(),
            'dispatched_at' => $this->dispatched_at?->toISOString(),
            'dispatch_mode' => $this->dispatch_mode ?? '',
            'dispatch_reference' => $this->dispatch_reference ?? '',
            'dispatch_contact' => $this->dispatch_contact ?? '',
            'dispatch_eta' => $this->dispatch_eta ?? '',
            'dispatch_photo' => $this->dispatch_photo ?? '',
            'completed_at' => $this->completed_at?->toISOString(),
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'refunded_at' => $this->refunded_at?->toISOString(),
            'refund_reason' => $this->refund_reason ?? '',
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
