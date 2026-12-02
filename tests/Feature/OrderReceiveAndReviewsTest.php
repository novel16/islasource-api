<?php

use App\Mail\OrderAdminAlertMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Rfq;
use App\Models\RfqItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function reviewAdminToken(User $admin): string
{
    return $admin->createToken('admin-workspace', ['admin'], now()->addHours(8))->plainTextToken;
}

function tinyReviewPng(string $name = 'dish.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $name,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j7m0AAAAASUVORK5CYII='),
    );
}

it('lets a guest confirm order received only when Dispatched with confirmed=true and emails admin', function () {
    Mail::fake();
    $admin = User::factory()->admin()->create(['email' => 'owner@islasource.test']);
    $guestToken = Str::random(64);

    $rfq = Rfq::factory()->create();
    $quotation = Quotation::factory()->for($rfq)->create([
        'status' => 'Accepted',
        'created_by' => $admin->id,
    ]);
    QuotationItem::factory()->for($quotation)->create(['is_available' => true]);

    $order = Order::factory()->for($quotation)->for($rfq)->create([
        'status' => 'Packed',
        'payment_status' => 'Paid',
        'paid_centavos' => 180_000,
        'paid_at' => now()->subHours(3),
        'packed_at' => now()->subHour(),
        'access_token_hash' => hash('sha256', $guestToken),
        'access_token_encrypted' => $guestToken,
    ]);

    // Cannot confirm receive while still Packed
    $this->postJson("/api/v1/orders/{$guestToken}/receive", ['confirmed' => true])
        ->assertStatus(409);

    $order->update(['status' => 'Dispatched', 'dispatched_at' => now()->subMinutes(30)]);

    // Guard requires confirmed = true
    $this->postJson("/api/v1/orders/{$guestToken}/receive", ['confirmed' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['confirmed']);

    // Valid guest receive confirmation
    $this->postJson("/api/v1/orders/{$guestToken}/receive", ['confirmed' => true])
        ->assertOk()
        ->assertJsonPath('data.status', 'Completed');

    expect($order->fresh()->completed_at)->not->toBeNull();

    Mail::assertQueued(
        OrderAdminAlertMail::class,
        fn (OrderAdminAlertMail $mail): bool => $mail->hasTo('owner@islasource.test')
            && str_contains($mail->envelope()->subject, $order->reference),
    );
});

it('collects verified per-item and service reviews with optional photo, moderates in admin, and wires published stars into catalog', function () {
    Mail::fake();
    Storage::fake('public');

    $admin = User::factory()->admin()->create(['email' => 'owner@islasource.test']);
    $adminToken = reviewAdminToken($admin);
    $guestToken = Str::random(64);

    $gahot = Product::factory()->create([
        'name' => 'Gahot Dried Fish',
        'slug' => 'gahot-dried-fish',
        'status' => 'Published',
    ]);
    $unreviewedProduct = Product::factory()->create([
        'name' => 'Bunsod Shell',
        'slug' => 'bunsod-shell',
        'status' => 'Published',
    ]);

    $rfq = Rfq::factory()->create([
        'customer_name' => 'Maria Santos',
        'delivery_location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)',
    ]);
    $rfqItem = RfqItem::factory()->for($rfq)->create([
        'product_id' => $gahot->id,
        'product_name' => $gahot->name,
        'product_slug' => $gahot->slug,
    ]);

    $quotation = Quotation::factory()->for($rfq)->create([
        'status' => 'Accepted',
        'created_by' => $admin->id,
    ]);
    $gahotQuoteItem = QuotationItem::factory()->for($quotation)->create([
        'rfq_item_id' => $rfqItem->id,
        'product_name' => $gahot->name,
        'is_available' => true,
    ]);
    $customQuoteItem = QuotationItem::factory()->for($quotation)->create([
        'rfq_item_id' => null,
        'product_name' => 'Custom Giant Squid',
        'is_available' => true,
    ]);

    $order = Order::factory()->for($quotation)->for($rfq)->create([
        'status' => 'Dispatched',
        'payment_status' => 'Paid',
        'customer_name' => 'Maria Santos',
        'delivery_location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)',
        'paid_centavos' => 250_000,
        'paid_at' => now()->subDay(),
        'dispatched_at' => now()->subHours(2),
        'access_token_hash' => hash('sha256', $guestToken),
        'access_token_encrypted' => $guestToken,
    ]);

    // Cannot review before Completed
    $this->postJson("/api/v1/orders/{$guestToken}/review", [
        'service_rating' => 5,
        'packing_rating' => 5,
        'comment' => 'Great catch!',
        'items' => [
            ['quotation_item_id' => $gahotQuoteItem->id, 'rating' => 5],
            ['quotation_item_id' => $customQuoteItem->id, 'rating' => 4],
        ],
    ])->assertStatus(409);

    $order->update(['status' => 'Completed', 'completed_at' => now()]);

    // Reject spoofed SVG photo
    $badSvg = UploadedFile::fake()->createWithContent('bad.svg', '<svg></svg>');
    $this->post("/api/v1/orders/{$guestToken}/review", [
        'service_rating' => 5,
        'packing_rating' => 4,
        'comment' => 'Sobrang sarap at malutong!',
        'items_json' => json_encode([
            ['quotation_item_id' => $gahotQuoteItem->id, 'rating' => 5],
            ['quotation_item_id' => $customQuoteItem->id, 'rating' => 4],
        ]),
        'photo' => $badSvg,
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['photo']);

    // Submit valid review with multipart photo + items_json
    $submitted = $this->post("/api/v1/orders/{$guestToken}/review", [
        'service_rating' => 5,
        'packing_rating' => 4,
        'comment' => 'Sobrang sarap at malutong ng Gahot!',
        'items_json' => json_encode([
            ['quotation_item_id' => $gahotQuoteItem->id, 'rating' => 5],
            ['quotation_item_id' => $customQuoteItem->id, 'rating' => 4],
        ]),
        'photo' => tinyReviewPng('fried-gahot.png'),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'Pending')
        ->assertJsonPath('data.masked_author', 'Maria S. · Mainland Cebu');

    $reviewId = $submitted->json('data.id');
    expect($submitted->json('data.photo_path'))->toMatch('#^/storage/order-reviews/[A-Za-z0-9]{40}\.png$#');

    // Duplicate review rejected
    $this->postJson("/api/v1/orders/{$guestToken}/review", [
        'service_rating' => 5,
        'packing_rating' => 5,
        'comment' => 'Second try',
        'items' => [
            ['quotation_item_id' => $gahotQuoteItem->id, 'rating' => 5],
            ['quotation_item_id' => $customQuoteItem->id, 'rating' => 5],
        ],
    ])->assertStatus(409);

    // While Pending, public catalog must NOT expose stars or reviews
    $this->getJson('/api/v1/seafood/gahot-dried-fish')
        ->assertOk()
        ->assertJsonPath('data.reviews_count', 0)
        ->assertJsonCount(0, 'data.reviews');

    // Admin sees pending_count = 1 and publishes with admin_reply
    $this->withToken($adminToken)
        ->getJson('/api/v1/admin/reviews?status=Pending')
        ->assertOk()
        ->assertJsonPath('meta.pending_count', 1)
        ->assertJsonPath('data.0.id', $reviewId);

    $this->withToken($adminToken)
        ->patchJson("/api/v1/admin/reviews/{$reviewId}", [
            'status' => 'Published',
            'admin_reply' => 'Maraming salamat po Maam Maria!',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'Published')
        ->assertJsonPath('data.admin_reply', 'Maraming salamat po Maam Maria!');

    // Now /seafood list shows rating_avg = 5 & reviews_count = 1 for Gahot, and 0 for Bunsod
    $catalog = $this->getJson('/api/v1/seafood')->assertOk();
    $rows = collect($catalog->json('data'))->keyBy('slug');
    expect($rows['gahot-dried-fish']['reviews_count'])->toBe(1);
    expect((float) $rows['gahot-dried-fish']['rating_avg'])->toBe(5.0);
    expect($rows['bunsod-shell']['reviews_count'])->toBe(0);
    expect($rows['bunsod-shell']['rating_avg'])->toBeNull();

    // And /seafood/gahot-dried-fish includes full published review + breakdown
    $this->getJson('/api/v1/seafood/gahot-dried-fish')
        ->assertOk()
        ->assertJsonPath('data.reviews_count', 1)
        ->assertJsonPath('data.reviews.0.masked_author', 'Maria S. · Mainland Cebu')
        ->assertJsonPath('data.reviews.0.admin_reply', 'Maraming salamat po Maam Maria!')
        ->assertJsonPath('data.reviews.0.item_rating', 5);

    // Hiding the review immediately removes it from public stats
    $this->withToken($adminToken)
        ->patchJson("/api/v1/admin/reviews/{$reviewId}", ['status' => 'Hidden'])
        ->assertOk();

    $this->getJson('/api/v1/seafood/gahot-dried-fish')
        ->assertOk()
        ->assertJsonPath('data.reviews_count', 0)
        ->assertJsonCount(0, 'data.reviews');
});
