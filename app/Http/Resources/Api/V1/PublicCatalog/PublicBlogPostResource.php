<?php

namespace App\Http\Resources\Api\V1\PublicCatalog;

use App\Models\BlogPost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BlogPost */
class PublicBlogPostResource extends JsonResource
{
    /** @param array<int, BlogPost> $recentPosts */
    public function __construct($resource, private readonly bool $detail = false, private readonly array $recentPosts = [])
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $base = [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'category' => $this->category,
            'excerpt' => $this->effectiveExcerpt(),
            'cover_image' => $this->cover_image,
            'cover_image_alt' => trim((string) ($this->cover_image_alt ?? '')) !== ''
                ? trim((string) $this->cover_image_alt)
                : $this->title,
            'author_name' => $this->author?->name ?? 'IslaSource Seafoods',
            'published_at' => ($this->published_at ?? $this->created_at)?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];

        if (! $this->detail) {
            return $base;
        }

        return [
            ...$base,
            'body' => (string) $this->body,
            'gallery_images' => array_values($this->gallery_images ?? []),
            'recent_posts' => array_map(
                fn (BlogPost $post): array => (new self($post))->toArray($request),
                $this->recentPosts,
            ),
        ];
    }
}
