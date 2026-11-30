<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderReviewItem extends Model
{
    protected $fillable = [
        'order_review_id',
        'quotation_item_id',
        'product_id',
        'product_name',
        'rating',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }

    /** @return BelongsTo<OrderReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(OrderReview::class, 'order_review_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
