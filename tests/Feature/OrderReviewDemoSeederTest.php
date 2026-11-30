<?php

use App\Models\Product;
use App\Models\User;
use Database\Seeders\OrderReviewDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('seeds 10 published verified reviews per seafood product idempotently', function () {
    User::factory()->admin()->create();

    $pusit = Product::factory()->create([
        'name' => 'Dried pusit',
        'slug' => 'dried-pusit',
        'category' => 'Dried seafood',
        'status' => 'Published',
    ]);
    $alimasag = Product::factory()->create([
        'name' => 'Alimasag (Blue Crabs)',
        'slug' => 'alimasag-blue-crabs',
        'category' => 'Fresh seafood',
        'status' => 'Published',
    ]);

    $this->seed(OrderReviewDemoSeeder::class);
    // Running twice must remain idempotent (still 10 per product)
    $this->seed(OrderReviewDemoSeeder::class);

    $catalog = $this->getJson('/api/v1/seafood')->assertOk();
    $bySlug = collect($catalog->json('data'))->keyBy('slug');

    expect($bySlug['dried-pusit']['reviews_count'])->toBe(10);
    expect((float) $bySlug['dried-pusit']['rating_avg'])->toBeGreaterThanOrEqual(4.5);
    expect($bySlug['alimasag-blue-crabs']['reviews_count'])->toBe(10);
    expect((float) $bySlug['alimasag-blue-crabs']['rating_avg'])->toBeGreaterThanOrEqual(4.5);

    $detail = $this->getJson("/api/v1/seafood/{$pusit->slug}")
        ->assertOk()
        ->assertJsonPath('data.reviews_count', 10)
        ->assertJsonPath('data.reviews_meta.current_page', 1)
        ->assertJsonPath('data.reviews_meta.per_page', 5)
        ->assertJsonPath('data.reviews_meta.last_page', 2)
        ->assertJsonPath('data.reviews_meta.total', 10)
        ->assertJsonCount(5, 'data.reviews');

    $page1Ids = collect($detail->json('data.reviews'))->pluck('id')->all();
    $page1Dates = collect($detail->json('data.reviews'))->pluck('published_at')->all();
    $sortedDates = $page1Dates;
    rsort($sortedDates);
    expect($page1Dates)->toBe($sortedDates);

    $page2 = $this->getJson("/api/v1/seafood/{$pusit->slug}/reviews?page=2")
        ->assertOk()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.per_page', 5)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 10)
        ->assertJsonCount(5, 'data');

    $page2Ids = collect($page2->json('data'))->pluck('id')->all();
    expect(array_intersect($page1Ids, $page2Ids))->toBeEmpty();

    $page1Photos = collect($detail->json('data.reviews'))->pluck('photo_path')->filter()->all();
    expect(count($page1Photos))->toBe(5);
});
