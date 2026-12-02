<?php

namespace App\Http\Requests\Api\V1\Admin\Blog;

use App\Models\BlogPost;
use App\Rules\ProductImagePath;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SaveBlogPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        $post = $this->route('blogPost');

        return $post instanceof BlogPost
            ? ($this->user()?->can('update', $post) ?? false)
            : ($this->user()?->can('create', BlogPost::class) ?? false);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $post = $this->route('blogPost');
        $required = $post instanceof BlogPost ? ['sometimes', 'required'] : ['required'];
        $uniqueSlug = Rule::unique('blog_posts', 'slug');

        if ($post instanceof BlogPost) {
            $uniqueSlug->ignore($post->id);
        }

        return [
            'title' => [...$required, 'string', 'max:180'],
            'slug' => [...$required, 'bail', 'string', 'max:190', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $uniqueSlug],
            'category' => [...$required, 'string', Rule::in(BlogPost::CATEGORIES)],
            'status' => [...$required, 'string', Rule::in(BlogPost::STATUSES)],
            'excerpt' => ['nullable', 'string', 'max:320'],
            'body' => [...$required, 'string', 'max:50000'],
            'cover_image' => [...$required, 'string', 'max:255', new ProductImagePath],
            'cover_image_alt' => ['nullable', 'string', 'max:255'],
            'gallery_images' => ['sometimes', 'array', 'max:'.BlogPost::MAX_GALLERY_IMAGES],
            'gallery_images.*' => ['required', 'array:image,image_alt'],
            'gallery_images.*.image' => ['required', 'string', 'max:255', new ProductImagePath],
            'gallery_images.*.image_alt' => ['nullable', 'string', 'max:255'],
            'published_at' => ['nullable', 'date'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('slug'))) {
            $this->merge(['slug' => Str::lower(trim($this->input('slug')))]);
        }
    }
}
