<?php

namespace App\Http\Resources\Api\V1\PublicCatalog;

use App\Models\OrderReviewItem;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class PublicProductResource extends JsonResource
{
    /** @var LengthAwarePaginator<int, OrderReviewItem>|null */
    private ?LengthAwarePaginator $reviewsPaginator = null;

    /** @var array{service_avg: ?float, packing_avg: ?float}|null */
    private ?array $servicePackingAvgs = null;

    /**
     * @param  LengthAwarePaginator<int, OrderReviewItem>  $reviewsPaginator
     * @param  array{service_avg: ?float, packing_avg: ?float}  $servicePackingAvgs
     */
    public function withReviews(LengthAwarePaginator $reviewsPaginator, array $servicePackingAvgs): self
    {
        $this->reviewsPaginator = $reviewsPaginator;
        $this->servicePackingAvgs = $servicePackingAvgs;

        return $this;
    }

    /** @return array<string, mixed> */
    public static function formatReviewItem(OrderReviewItem $item): array
    {
        return [
            'id' => (int) $item->review->id,
            'masked_author' => $item->review->masked_author,
            'item_rating' => (int) $item->rating,
            'service_rating' => (int) $item->review->service_rating,
            'packing_rating' => (int) $item->review->packing_rating,
            'comment' => $item->review->comment,
            'photo_path' => $item->review->photo_path ?? '',
            'admin_reply' => $item->review->admin_reply ?? '',
            'published_at' => ($item->review->published_at ?? $item->review->created_at)?->toISOString(),
        ];
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reviewsCount = (int) ($this->reviews_count ?? 0);
        $ratingAvg = $reviewsCount > 0 && $this->rating_avg !== null
            ? round((float) $this->rating_avg, 1)
            : null;

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'category' => $this->category,
            'unit' => $this->unit,
            'description' => $this->description,
            'specs' => $this->specs ?? '',
            'slug' => $this->slug,
            'meta_title' => $this->meta_title,
            'meta_description' => $this->meta_description,
            'og_title' => $this->og_title ?? '',
            'og_description' => $this->og_description ?? '',
            'image' => $this->image,
            'image_alt' => $this->image_alt,
            'gallery_images' => $this->whenLoaded('galleryImages', fn (): array => $this->galleryImages
                ->map(fn (ProductImage $img): array => [
                    'image' => $img->image,
                    'image_alt' => $img->image_alt ?? $this->name,
                ])->values()->all()),
            'reviews_count' => $reviewsCount,
            'rating_avg' => $ratingAvg,
            'service_rating_avg' => $this->when($this->servicePackingAvgs !== null, fn (): ?float => $this->servicePackingAvgs['service_avg'] ?? null),
            'packing_rating_avg' => $this->when($this->servicePackingAvgs !== null, fn (): ?float => $this->servicePackingAvgs['packing_avg'] ?? null),
            'reviews' => $this->when($this->reviewsPaginator !== null, fn (): array => collect($this->reviewsPaginator->items())
                ->map(fn (OrderReviewItem $item): array => self::formatReviewItem($item))
                ->values()
                ->all()),
            'reviews_meta' => $this->when($this->reviewsPaginator !== null, fn (): array => [
                'current_page' => $this->reviewsPaginator->currentPage(),
                'last_page' => $this->reviewsPaginator->lastPage(),
                'per_page' => $this->reviewsPaginator->perPage(),
                'total' => $this->reviewsPaginator->total(),
            ]),
            'og_image' => $this->og_image ?? '',
            'canonical_url' => $this->canonical_url ?? '',
            'indexable' => $this->indexable,
            'min_order_quantity' => $this->min_order_quantity,
            'availability_note' => $this->availability_note ?? '',
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
