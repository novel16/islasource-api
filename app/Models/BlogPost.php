<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class BlogPost extends Model
{
    use HasFactory;

    public const CATEGORIES = [
        'Fresh Catch',
        'Boat Visit',
        'Fisherfolk Story',
        'Island Update',
    ];

    public const STATUSES = [
        'Draft',
        'Published',
    ];

    public const MAX_GALLERY_IMAGES = 7;

    protected $fillable = [
        'author_id',
        'title',
        'slug',
        'category',
        'status',
        'excerpt',
        'body',
        'cover_image',
        'cover_image_alt',
        'gallery_images',
        'published_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'gallery_images' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @param Builder<self> $query */
    public function scopePublishedLive(Builder $query): Builder
    {
        return $query
            ->where('status', 'Published')
            ->where(function (Builder $inner): void {
                $inner->whereNull('published_at')
                    ->orWhere('published_at', '<=', now());
            });
    }

    public function effectiveExcerpt(): string
    {
        $custom = trim((string) ($this->excerpt ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        $collapsed = (string) preg_replace('/\s+/u', ' ', trim((string) $this->body));

        return Str::limit($collapsed, 175);
    }
}
