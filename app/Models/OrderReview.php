<?php

namespace App\Models;

use Database\Factories\OrderReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderReview extends Model
{
    /** @use HasFactory<OrderReviewFactory> */
    use HasFactory;

    public const STATUSES = ['Pending', 'Published', 'Hidden'];

    protected $fillable = [
        'order_id',
        'status',
        'service_rating',
        'packing_rating',
        'comment',
        'photo_path',
        'masked_author',
        'admin_reply',
        'replied_at',
        'published_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'service_rating' => 'integer',
            'packing_rating' => 'integer',
            'replied_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<OrderReviewItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderReviewItem::class)->orderBy('id');
    }

    public static function maskBuyerIdentity(string $customerName, string $deliveryLocation): string
    {
        $parts = preg_split('/\s+/u', trim($customerName)) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));

        if ($parts === []) {
            $name = 'Verified Buyer';
        } elseif (count($parts) === 1) {
            $name = $parts[0];
        } else {
            $last = end($parts);
            $initial = mb_strtoupper(mb_substr((string) $last, 0, 1)).'.';
            $name = "{$parts[0]} {$initial}";
        }

        $locLower = mb_strtolower(trim($deliveryLocation));
        $zone = str_starts_with($locLower, 'bantayan island')
            ? 'Bantayan Island'
            : (str_starts_with($locLower, 'mainland cebu') ? 'Mainland Cebu' : 'Cebu');

        return "{$name} · {$zone}";
    }
}
