<?php

namespace App\Http\Controllers\Api\V1\Admin\Blog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\Blog\SaveBlogPostRequest;
use App\Http\Resources\Api\V1\Admin\Blog\BlogPostResource;
use App\Models\BlogPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class BlogPostController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewAny', BlogPost::class) ?? false, 403);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', Rule::in(BlogPost::CATEGORIES)],
            'status' => ['nullable', 'string', Rule::in(BlogPost::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = BlogPost::query()->with('author');

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search): void {
                $inner->whereLike('title', '%'.$search.'%')
                    ->orWhereLike('slug', '%'.$search.'%')
                    ->orWhereLike('category', '%'.$search.'%');
            });
        }

        $paginator = $query
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->appends(array_filter($filters, fn (mixed $v): bool => $v !== null));

        return BlogPostResource::collection($paginator);
    }

    public function store(SaveBlogPostRequest $request): JsonResponse
    {
        $data = $this->normalizePayload($request->validated(), null);
        $data['author_id'] = $request->user()?->id;

        $post = BlogPost::query()->create($data)->load('author');

        return (new BlogPostResource($post))->response()->setStatusCode(201);
    }

    public function show(Request $request, BlogPost $blogPost): BlogPostResource
    {
        abort_unless($request->user()?->can('view', $blogPost) ?? false, 403);

        return new BlogPostResource($blogPost->load('author'));
    }

    public function update(SaveBlogPostRequest $request, BlogPost $blogPost): BlogPostResource
    {
        $blogPost->fill($this->normalizePayload($request->validated(), $blogPost))->save();

        return new BlogPostResource($blogPost->refresh()->load('author'));
    }

    public function destroy(Request $request, BlogPost $blogPost): Response
    {
        abort_unless($request->user()?->can('delete', $blogPost) ?? false, 403);

        $blogPost->delete();

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizePayload(array $validated, ?BlogPost $existing): array
    {
        if (array_key_exists('title', $validated)) {
            $validated['title'] = trim((string) $validated['title']);
        }

        if (array_key_exists('excerpt', $validated)) {
            $excerpt = trim((string) ($validated['excerpt'] ?? ''));
            $validated['excerpt'] = $excerpt === '' ? null : $excerpt;
        }

        if (array_key_exists('body', $validated)) {
            $validated['body'] = trim((string) $validated['body']);
        }

        if (array_key_exists('cover_image_alt', $validated)) {
            $alt = trim((string) ($validated['cover_image_alt'] ?? ''));
            $validated['cover_image_alt'] = $alt === '' ? null : $alt;
        }

        if (array_key_exists('gallery_images', $validated) && is_array($validated['gallery_images'])) {
            $validated['gallery_images'] = array_values(array_map(
                static fn (array $item): array => [
                    'image' => trim((string) $item['image']),
                    'image_alt' => trim((string) ($item['image_alt'] ?? '')),
                ],
                $validated['gallery_images'],
            ));
        }

        $targetStatus = (string) ($validated['status'] ?? $existing?->status ?? 'Draft');

        if (array_key_exists('published_at', $validated)) {
            $rawDate = $validated['published_at'];
            $validated['published_at'] = is_string($rawDate) && trim($rawDate) !== ''
                ? Carbon::parse($rawDate)
                : ($targetStatus === 'Published' ? ($existing?->published_at ?? now()) : null);
        } elseif ($targetStatus === 'Published' && ($existing?->published_at === null)) {
            $validated['published_at'] = now();
        }

        return $validated;
    }
}
