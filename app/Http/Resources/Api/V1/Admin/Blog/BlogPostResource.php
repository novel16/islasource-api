<?php

namespace App\Http\Resources\Api\V1\Admin\Blog;

use App\Models\BlogPost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BlogPost */
class BlogPostResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'category' => $this->category,
            'status' => $this->status,
            'excerpt' => $this->effectiveExcerpt(),
            'raw_excerpt' => (string) ($this->excerpt ?? ''),
            'body' => (string) $this->body,
            'cover_image' => $this->cover_image,
            'cover_image_alt' => (string) ($this->cover_image_alt ?? ''),
            'gallery_images' => array_values($this->gallery_images ?? []),
            'author_name' => $this->author?->name ?? 'IslaSource Seafoods',
            'published_at' => $this->published_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
