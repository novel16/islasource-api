<?php

use App\Console\Commands\OptimizeProductSeoCommand;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('every SEO optimization entry respects column limits and avoids duplicate brand suffixes', function () {
    expect(OptimizeProductSeoCommand::OPTIMIZATIONS)->toHaveCount(10);

    foreach (OptimizeProductSeoCommand::OPTIMIZATIONS as $slug => $seo) {
        expect(mb_strlen($seo['meta_title']))->toBeLessThanOrEqual(60)
            ->and(mb_strlen($seo['meta_title']))->toBeGreaterThanOrEqual(30)
            ->and(mb_strlen($seo['meta_description']))->toBeLessThanOrEqual(160)
            ->and(mb_strlen($seo['meta_description']))->toBeGreaterThanOrEqual(110)
            ->and(mb_strlen($seo['og_title']))->toBeLessThanOrEqual(100)
            ->and(mb_strlen($seo['og_description']))->toBeLessThanOrEqual(200)
            ->and($seo['meta_title'])->not->toContain('| IslaSource')
            ->and($seo['meta_description'])->not->toContain('₱');
    }
});

test('seo:optimize-products supports dry-run without changing database records', function () {
    $product = Product::factory()->create([
        'name' => 'Danggit Buwad (Dried)',
        'slug' => 'danggit-buwad',
        'meta_title' => 'Danggit Buwad (Dried) from Bantayan | IslaSource Seafoods',
        'meta_description' => 'Old short description.',
        'og_title' => null,
        'og_description' => null,
    ]);

    $this->artisan('seo:optimize-products', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run complete: 1 would update')
        ->assertSuccessful();

    $product->refresh();
    expect($product->slug)->toBe('danggit-buwad')
        ->and($product->meta_title)->toBe('Danggit Buwad (Dried) from Bantayan | IslaSource Seafoods')
        ->and($product->meta_description)->toBe('Old short description.');
});

test('seo:optimize-products updates matching products idempotently and preserves slugs', function () {
    $danggit = Product::factory()->create([
        'name' => 'Danggit Buwad (Dried)',
        'slug' => 'danggit-buwad',
        'status' => 'Published',
        'meta_title' => 'Danggit Buwad (Dried) from Bantayan | IslaSource Seafoods',
        'meta_description' => 'Old description.',
    ]);
    $alimasag = Product::factory()->create([
        'name' => 'Alimasag (Blue Crabs)',
        'slug' => 'alimasag-blue-crabs',
        'status' => 'Published',
        'meta_title' => 'Alimasag (Blue Crabs) | IslaSource Seafoods',
        'meta_description' => 'Old crab description.',
    ]);
    $untouched = Product::factory()->create([
        'name' => 'Custom Seasonal Fish',
        'slug' => 'custom-seasonal-fish',
        'meta_title' => 'Custom Seasonal Fish Title',
        'meta_description' => 'Custom seasonal description.',
    ]);

    $this->artisan('seo:optimize-products')
        ->expectsOutputToContain('SEO optimization complete: 2 updated, 0 already optimized, 8 missing.')
        ->assertSuccessful();

    $danggit->refresh();
    $alimasag->refresh();
    $untouched->refresh();

    expect($danggit->slug)->toBe('danggit-buwad')
        ->and($danggit->meta_title)->toBe(OptimizeProductSeoCommand::OPTIMIZATIONS['danggit-buwad']['meta_title'])
        ->and($danggit->meta_description)->toBe(OptimizeProductSeoCommand::OPTIMIZATIONS['danggit-buwad']['meta_description'])
        ->and($danggit->og_title)->toBe(OptimizeProductSeoCommand::OPTIMIZATIONS['danggit-buwad']['og_title'])
        ->and($alimasag->slug)->toBe('alimasag-blue-crabs')
        ->and($alimasag->meta_title)->toBe(OptimizeProductSeoCommand::OPTIMIZATIONS['alimasag-blue-crabs']['meta_title'])
        ->and($untouched->meta_title)->toBe('Custom Seasonal Fish Title');

    // Second run is a clean no-op
    $this->artisan('seo:optimize-products')
        ->expectsOutputToContain('SEO optimization complete: 0 updated, 2 already optimized, 8 missing.')
        ->assertSuccessful();
});
