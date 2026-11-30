<?php

namespace App\Http\Resources\Api\V1\Orders;

use App\Models\OrderReview;
use App\Models\OrderReviewItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrderReview */
class OrderReviewResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'order_id' => (int) $this->order_id,
            'order_reference' => $this->order?->reference ?? '',
            'customer_name' => $this->order?->customer_name ?? '',
            'delivery_location' => $this->order?->delivery_location ?? '',
            'masked_author' => $this->masked_author,
            'status' => $this->status,
            'service_rating' => (int) $this->service_rating,
            'packing_rating' => (int) $this->packing_rating,
            'comment' => $this->comment,
            'photo_path' => $this->photo_path ?? '',
            'admin_reply' => $this->admin_reply ?? '',
            'items' => $this->items->map(static fn (OrderReviewItem $item): array => [
                'id' => (int) $item->id,
                'quotation_item_id' => $item->quotation_item_id !== null ? (int) $item->quotation_item_id : null,
                'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                'product_name' => $item->product_name,
                'rating' => (int) $item->rating,
            ])->values()->all(),
            'replied_at' => $this->replied_at?->toISOString(),
            'published_at' => $this->published_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
