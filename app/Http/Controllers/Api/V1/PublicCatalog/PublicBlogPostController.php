<?php

namespace App\Http\Controllers\Api\V1\PublicCatalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PublicCatalog\PublicBlogPostResource;
use App\Models\BlogPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class PublicBlogPostController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', Rule::in(BlogPost::CATEGORIES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = BlogPost::query()->publishedLive()->with('author');

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search): void {
                $inner->whereLike('title', '%'.$search.'%')
                    ->orWhereLike('excerpt', '%'.$search.'%')
                    ->orWhereLike('body', '%'.$search.'%');
            });
        }

        $paginator = $query
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 9))
            ->appends(array_filter($filters, fn (mixed $v): bool => $v !== null));

        $counts = BlogPost::query()
            ->publishedLive()
            ->selectRaw('category, COUNT(*) as aggregate')
            ->groupBy('category')
            ->pluck('aggregate', 'category')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        return PublicBlogPostResource::collection($paginator)->additional([
            'meta' => [
                'category_counts' => $counts,
            ],
        ]);
    }

    public function show(string $slug): PublicBlogPostResource
    {
        $post = BlogPost::query()
            ->publishedLive()
            ->with('author')
            ->where('slug', $slug)
            ->firstOrFail();

        $recent = BlogPost::query()
            ->publishedLive()
            ->with('author')
            ->where('id', '!=', $post->id)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->all();

        return new PublicBlogPostResource($post, detail: true, recentPosts: $recent);
    }
}
