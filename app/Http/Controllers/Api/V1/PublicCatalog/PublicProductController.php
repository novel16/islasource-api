<?php

namespace App\Http\Controllers\Api\V1\PublicCatalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PublicCatalog\IndexPublicProductRequest;
use App\Http\Resources\Api\V1\PublicCatalog\PublicProductCollection;
use App\Http\Resources\Api\V1\PublicCatalog\PublicProductResource;
use App\Models\OrderReviewItem;
use App\Services\PublicCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicProductController extends Controller
{
    public function __construct(private readonly PublicCatalogService $catalog) {}

    public function index(IndexPublicProductRequest $request): PublicProductCollection
    {
        return (new PublicProductCollection(
            $this->catalog->paginatePublished($request->validated()),
        ))->additional([
            'meta' => [
                'category_counts' => $this->catalog->publishedCategoryCounts(),
            ],
        ]);
    }

    public function show(string $slug): PublicProductResource
    {
        $product = $this->catalog->findPublishedBySlug($slug);

        return (new PublicProductResource($product))->withReviews(
            $this->catalog->paginatePublishedReviews($product, 1, PublicCatalogService::REVIEWS_PER_PAGE),
            $this->catalog->publishedReviewAverages($product),
        );
    }

    public function reviews(Request $request, string $slug): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $product = $this->catalog->findPublishedBySlug($slug);
        $paginator = $this->catalog->paginatePublishedReviews(
            $product,
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? PublicCatalogService::REVIEWS_PER_PAGE),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(static fn (OrderReviewItem $item): array => PublicProductResource::formatReviewItem($item))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
