<?php

namespace Database\Factories;

use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BlogPost>
 */
class BlogPostFactory extends Factory
{
    protected $model = BlogPost::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $title = fake()->unique()->sentence(5);

        return [
            'author_id' => User::factory()->admin(),
            'title' => rtrim($title, '.'),
            'slug' => Str::slug($title),
            'category' => fake()->randomElement(BlogPost::CATEGORIES),
            'status' => 'Published',
            'excerpt' => fake()->sentence(12),
            'body' => implode("\n\n", fake()->paragraphs(3)),
            'cover_image' => '/images/crab.jpg',
            'cover_image_alt' => 'Bantayan Island catch',
            'gallery_images' => [],
            'published_at' => now()->subHour(),
        ];
    }
}
