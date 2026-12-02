<?php

namespace App\Services;

use App\Models\OrderReviewItem;
use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;

class PublicCatalogService
{
    public const int REVIEWS_PER_PAGE = 5;

    public const string CATEGORY_COUNTS_CACHE_KEY = 'catalog:category_counts:v1';

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, Product>
     */
    public function paginatePublished(array $filters): LengthAwarePaginator
    {
        $query = Product::query()
            ->where('status', 'Published')
            ->withCount(['publishedReviewItems as reviews_count'])
            ->withAvg(['publishedReviewItems as rating_avg'], 'rating');
        $search = $filters['search'] ?? null;

        if ($search !== null && $search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->whereLike('name', '%'.$search.'%')
                    ->orWhereLike('slug', '%'.$search.'%')
                    ->orWhereLike('category', '%'.$search.'%')
                    ->orWhereLike('specs', '%'.$search.'%');
            });
        }

        if ($filters['category'] ?? null) {
            $query->where('category', $filters['category']);
        }

        return $query->orderByDesc('id')->paginate($filters['per_page'] ?? 12)
            ->appends(array_filter($filters, fn (mixed $value): bool => $value !== null));
    }

    /** @return array<string, int> */
    public function publishedCategoryCounts(): array
    {
        /** @var array<string, int> */
        return Cache::remember(
            self::CATEGORY_COUNTS_CACHE_KEY,
            now()->addMinutes(5),
            static fn (): array => Product::query()
                ->where('status', 'Published')
                ->selectRaw('category, count(*) as aggregate')
                ->groupBy('category')
                ->orderBy('category')
                ->pluck('aggregate', 'category')
                ->map(fn (mixed $count): int => (int) $count)
                ->all(),
        );
    }

    public static function clearCategoryCountsCache(): void
    {
        Cache::forget(self::CATEGORY_COUNTS_CACHE_KEY);
    }

    public function findPublishedBySlug(string $slug): Product
    {
        $product = Product::query()
            ->where('status', 'Published')
            ->where(function (Builder $query) use ($slug): void {
                $query->where('slug', $slug)
                    ->orWhereHas('slugs', fn (Builder $slugs): Builder => $slugs->where('slug', $slug));
            })
            ->withCount(['publishedReviewItems as reviews_count'])
            ->withAvg(['publishedReviewItems as rating_avg'], 'rating')
            ->with(['slugs', 'galleryImages'])
            ->first();

        if ($product === null) {
            throw (new ModelNotFoundException)->setModel(Product::class);
        }

        return $product;
    }

    /** @return LengthAwarePaginator<int, OrderReviewItem> */
    public function paginatePublishedReviews(Product $product, int $page = 1, int $perPage = self::REVIEWS_PER_PAGE): LengthAwarePaginator
    {
        return OrderReviewItem::query()
            ->select('order_review_items.*')
            ->join('order_reviews', 'order_reviews.id', '=', 'order_review_items.order_review_id')
            ->where('order_review_items.product_id', $product->id)
            ->where('order_reviews.status', 'Published')
            ->with('review')
            ->orderByDesc('order_reviews.published_at')
            ->orderByDesc('order_review_items.id')
            ->paginate($perPage, ['order_review_items.*'], 'page', $page);
    }

    /** @return array{service_avg: ?float, packing_avg: ?float} */
    public function publishedReviewAverages(Product $product): array
    {
        $row = OrderReviewItem::query()
            ->join('order_reviews', 'order_reviews.id', '=', 'order_review_items.order_review_id')
            ->where('order_review_items.product_id', $product->id)
            ->where('order_reviews.status', 'Published')
            ->selectRaw('COUNT(*) as aggregate_count, AVG(order_reviews.service_rating) as service_avg, AVG(order_reviews.packing_rating) as packing_avg')
            ->first();

        $count = (int) ($row?->aggregate_count ?? 0);
        if ($count === 0) {
            return ['service_avg' => null, 'packing_avg' => null];
        }

        return [
            'service_avg' => $row?->service_avg !== null ? round((float) $row->service_avg, 1) : null,
            'packing_avg' => $row?->packing_avg !== null ? round((float) $row->packing_avg, 1) : null,
        ];
    }
}
