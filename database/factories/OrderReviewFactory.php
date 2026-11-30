<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderReview>
 */
class OrderReviewFactory extends Factory
{
    protected $model = OrderReview::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'status' => 'Published',
            'service_rating' => 5,
            'packing_rating' => 5,
            'comment' => fake()->sentence(16),
            'photo_path' => null,
            'masked_author' => 'Maria S. · Mainland Cebu',
            'admin_reply' => null,
            'replied_at' => null,
            'published_at' => now()->subDays(2),
        ];
    }
}
