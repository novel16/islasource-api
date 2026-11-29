<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function blogAdminToken(?User $admin = null): string
{
    $admin ??= User::factory()->admin()->create();

    return $admin->createToken('admin-workspace', ['admin'], now()->addHours(8))->plainTextToken;
}

it('performs full admin CRUD on blog posts with gallery validation and auto-derived excerpts', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create(['name' => 'Novel Chavez']);
    $token = blogAdminToken($admin);

    $png = UploadedFile::fake()->createWithContent(
        'boat.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j7m0AAAAASUVORK5CYII='),
    );
    $uploadedPath = $this->withToken($token)
        ->post('/api/v1/admin/product-images', ['image' => $png], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.image');

    // Reject untrusted external image URL and >7 gallery images
    $this->withToken($token)
        ->postJson('/api/v1/admin/blog-posts', [
            'title' => 'Madaling-araw sa Bangka',
            'slug' => 'madaling-araw-sa-bangka',
            'category' => 'Fresh Catch',
            'status' => 'Published',
            'body' => 'Maagang bumalik ang mga bangka sa Santa Fe dala ang sariwang alimasag.',
            'cover_image' => 'https://evil.example/catch.jpg',
            'gallery_images' => array_fill(0, 8, ['image' => '/images/crab.jpg', 'image_alt' => 'Crab']),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cover_image', 'gallery_images']);

    // Create Draft without excerpt
    $created = $this->withToken($token)
        ->postJson('/api/v1/admin/blog-posts', [
            'title' => 'Madaling-araw sa Bangka ng Santa Fe',
            'slug' => 'madaling-araw-sa-bangka-ng-santa-fe',
            'category' => 'Boat Visit',
            'status' => 'Draft',
            'excerpt' => '',
            'body' => "Maagang bumalik ang mga mangingisda dala ang sariwang alimasag at takab.\n\nDiretso agad sa styro packing na may yelo.",
            'cover_image' => '/images/crab.jpg',
            'cover_image_alt' => 'Bagong huling alimasag',
            'gallery_images' => [
                ['image' => '/images/scallops.jpg', 'image_alt' => 'Takab sa bangka'],
                ['image' => $uploadedPath, 'image_alt' => 'Bangka sa baybayin'],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'Draft')
        ->assertJsonPath('data.published_at', null)
        ->assertJsonCount(2, 'data.gallery_images');

    $postId = $created->json('data.id');
    expect($created->json('data.excerpt'))->toContain('Maagang bumalik ang mga mangingisda');

    // Duplicate slug rejected
    $this->withToken($token)
        ->postJson('/api/v1/admin/blog-posts', [
            'title' => 'Duplicate Slug Post',
            'slug' => 'madaling-araw-sa-bangka-ng-santa-fe',
            'category' => 'Fresh Catch',
            'status' => 'Draft',
            'body' => 'Body',
            'cover_image' => '/images/squid.jpg',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slug']);

    // Publish via PATCH auto-fills published_at when omitted
    $published = $this->withToken($token)
        ->patchJson("/api/v1/admin/blog-posts/{$postId}", [
            'status' => 'Published',
            'title' => 'Madaling-araw sa Bangka ng Santa Fe (Updated)',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'Published')
        ->assertJsonPath('data.title', 'Madaling-araw sa Bangka ng Santa Fe (Updated)');

    $firstPublishedAt = $published->json('data.published_at');
    expect($firstPublishedAt)->not->toBeNull();

    // Subsequent edit without published_at preserves existing published_at
    $this->withToken($token)
        ->patchJson("/api/v1/admin/blog-posts/{$postId}", [
            'excerpt' => 'Sariwang huli mula mismo sa Santa Fe.',
        ])
        ->assertOk()
        ->assertJsonPath('data.published_at', $firstPublishedAt)
        ->assertJsonPath('data.excerpt', 'Sariwang huli mula mismo sa Santa Fe.');

    // List & filter in admin
    $this->withToken($token)
        ->getJson('/api/v1/admin/blog-posts?status=Published&search=Santa+Fe')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    // Delete returns 204
    $this->withToken($token)
        ->deleteJson("/api/v1/admin/blog-posts/{$postId}")
        ->assertNoContent();

    $this->withToken($token)
        ->getJson("/api/v1/admin/blog-posts/{$postId}")
        ->assertNotFound();
});

it('exposes only published non-future blog posts on public endpoints with single cover on list and full gallery on detail', function () {
    $admin = User::factory()->admin()->create(['name' => 'Novel']);
    $token = blogAdminToken($admin);

    // 1) Published live post
    $this->withToken($token)->postJson('/api/v1/admin/blog-posts', [
        'title' => 'Bagong Huli ng Danggit at Pusit sa Bantayan',
        'slug' => 'bagong-huli-ng-danggit-at-pusit',
        'category' => 'Fresh Catch',
        'status' => 'Published',
        'published_at' => now()->subHour()->toISOString(),
        'body' => "Nakasama namin ang mga bangka kaninang umaga.\n\nMaganda ang bilad ng araw ngayon.",
        'cover_image' => '/images/squid.jpg',
        'cover_image_alt' => 'Pusit sa bilaran',
        'gallery_images' => [
            ['image' => '/images/dried-fish.jpg', 'image_alt' => 'Danggit'],
        ],
    ])->assertCreated();

    // 2) Draft post (must stay hidden)
    $this->withToken($token)->postJson('/api/v1/admin/blog-posts', [
        'title' => 'Draft Story',
        'slug' => 'draft-story',
        'category' => 'Island Update',
        'status' => 'Draft',
        'body' => 'Hindi pa handa.',
        'cover_image' => '/images/crab.jpg',
    ])->assertCreated();

    // 3) Future scheduled post (must stay hidden until published_at)
    $this->withToken($token)->postJson('/api/v1/admin/blog-posts', [
        'title' => 'Future Scheduled Story',
        'slug' => 'future-scheduled-story',
        'category' => 'Island Update',
        'status' => 'Published',
        'published_at' => now()->addDays(2)->toISOString(),
        'body' => 'Bukas pa lalabas.',
        'cover_image' => '/images/crab.jpg',
    ])->assertCreated();

    // Public list shows only the 1 live published post and omits gallery_images & full body
    $list = $this->getJson('/api/v1/blog')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.category_counts.Fresh Catch', 1)
        ->assertJsonPath('data.0.slug', 'bagong-huli-ng-danggit-at-pusit')
        ->assertJsonPath('data.0.cover_image', '/images/squid.jpg');

    expect($list->json('data.0'))->not->toHaveKey('gallery_images');
    expect($list->json('data.0'))->not->toHaveKey('body');

    // Public detail returns full body + gallery_images + recent_posts
    $this->getJson('/api/v1/blog/bagong-huli-ng-danggit-at-pusit')
        ->assertOk()
        ->assertJsonPath('data.title', 'Bagong Huli ng Danggit at Pusit sa Bantayan')
        ->assertJsonCount(1, 'data.gallery_images');

    // Draft and future posts 404 publicly
    $this->getJson('/api/v1/blog/draft-story')->assertNotFound();
    $this->getJson('/api/v1/blog/future-scheduled-story')->assertNotFound();
});
