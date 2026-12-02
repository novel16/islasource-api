<?php

use App\Mail\OrderMessageNotificationMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\Order;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Rfq;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

function fulfillmentAdminToken(?User $admin = null): string
{
    $user = $admin ?? User::factory()->admin()->create();

    return $user->createToken('orders', ['admin'])->plainTextToken;
}

function tinyPngUpload(string $filename = 'proof.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $filename,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j7m0AAAAASUVORK5CYII='),
    );
}

it('saves Ceres/Trucking dispatch details and photo on Dispatched transition and exposes them on guest order and email', function () {
    Mail::fake();
    Storage::fake('public');
    $token = fulfillmentAdminToken();
    $guestToken = Str::random(64);

    $uploadedPhoto = $this->withToken($token)
        ->post('/api/v1/admin/product-images', ['image' => tinyPngUpload('waybill.png')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.image');

    $rfq = Rfq::factory()->create(['delivery_location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)']);
    $quotation = Quotation::factory()->for($rfq)->create(['status' => 'Accepted']);
    QuotationItem::factory()->for($quotation)->create(['is_available' => true]);
    $order = Order::factory()->for($quotation)->for($rfq)->create([
        'status' => 'Packed',
        'payment_status' => 'Paid',
        'paid_centavos' => 250_000,
        'paid_at' => now(),
        'packed_at' => now(),
        'customer_email' => 'buyer@example.test',
        'delivery_location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)',
        'access_token_hash' => hash('sha256', $guestToken),
        'access_token_encrypted' => $guestToken,
    ]);

    $this->withToken($token)
        ->patchJson("/api/v1/admin/orders/{$order->id}", [
            'status' => 'Dispatched',
            'dispatch_mode' => 'Ceres Bus Cargo',
            'dispatch_reference' => 'Ceres Bus #8452 · Stub 11904',
            'dispatch_contact' => '0917 555 8452',
            'dispatch_eta' => 'Today ~5:30 PM at Cebu North Bus Terminal',
            'dispatch_photo' => $uploadedPhoto,
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'Dispatched')
        ->assertJsonPath('data.dispatch_mode', 'Ceres Bus Cargo')
        ->assertJsonPath('data.dispatch_reference', 'Ceres Bus #8452 · Stub 11904')
        ->assertJsonPath('data.dispatch_photo', $uploadedPhoto);

    $this->getJson("/api/v1/orders/{$guestToken}")
        ->assertOk()
        ->assertJsonPath('data.dispatch_mode', 'Ceres Bus Cargo')
        ->assertJsonPath('data.dispatch_reference', 'Ceres Bus #8452 · Stub 11904')
        ->assertJsonPath('data.dispatch_contact', '0917 555 8452')
        ->assertJsonPath('data.dispatch_eta', 'Today ~5:30 PM at Cebu North Bus Terminal')
        ->assertJsonPath('data.dispatch_photo', $uploadedPhoto);

    Mail::assertQueued(OrderStatusUpdatedMail::class, function (OrderStatusUpdatedMail $mail): bool {
        $html = $mail->render();

        return $mail->hasTo('buyer@example.test')
            && str_contains($html, 'Ceres Bus #8452')
            && str_contains($html, 'Today ~5:30 PM at Cebu North Bus Terminal');
    });
});

it('marks a paid order as Refunded, notifies customer, and excludes it from net profit and gross sales in reports', function () {
    Mail::fake();
    $token = fulfillmentAdminToken();

    $rfq1 = Rfq::factory()->create();
    $quote1 = Quotation::factory()->for($rfq1)->create([
        'status' => 'Accepted',
        'seafood_cost_centavos' => 100_000,
        'handling_centavos' => 10_000,
        'markup_centavos' => 22_000,
        'subtotal_centavos' => 132_000,
        'delivery_centavos' => 18_000,
        'total_centavos' => 150_000,
    ]);
    QuotationItem::factory()->for($quote1)->create(['is_available' => true, 'line_selling_centavos' => 132_000]);
    $keptOrder = Order::factory()->for($quote1)->for($rfq1)->create([
        'status' => 'Completed',
        'payment_status' => 'Paid',
        'subtotal_centavos' => 132_000,
        'delivery_centavos' => 18_000,
        'total_centavos' => 150_000,
        'paid_centavos' => 150_000,
        'paid_at' => now(),
    ]);

    $rfq2 = Rfq::factory()->create();
    $quote2 = Quotation::factory()->for($rfq2)->create([
        'status' => 'Accepted',
        'seafood_cost_centavos' => 200_000,
        'handling_centavos' => 0,
        'markup_centavos' => 40_000,
        'subtotal_centavos' => 240_000,
        'delivery_centavos' => 0,
        'total_centavos' => 240_000,
    ]);
    QuotationItem::factory()->for($quote2)->create(['is_available' => true, 'line_selling_centavos' => 240_000]);
    $refundedOrder = Order::factory()->for($quote2)->for($rfq2)->create([
        'status' => 'Processing',
        'payment_status' => 'Paid',
        'subtotal_centavos' => 240_000,
        'delivery_centavos' => 0,
        'total_centavos' => 240_000,
        'paid_centavos' => 240_000,
        'paid_at' => now(),
        'customer_email' => 'refund@example.test',
    ]);

    // Refund requires a reason
    $this->withToken($token)
        ->patchJson("/api/v1/admin/orders/{$refundedOrder->id}", ['status' => 'Refunded', 'refund_reason' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('refund_reason');

    $this->withToken($token)
        ->patchJson("/api/v1/admin/orders/{$refundedOrder->id}", [
            'status' => 'Refunded',
            'refund_reason' => 'Typhoon Coast Guard suspension — full QR Ph refund sent (Ref #GC9912).',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'Refunded')
        ->assertJsonPath('data.payment_status', 'Refunded')
        ->assertJsonPath('data.refund_reason', 'Typhoon Coast Guard suspension — full QR Ph refund sent (Ref #GC9912).');

    Mail::assertQueued(OrderStatusUpdatedMail::class, fn (OrderStatusUpdatedMail $m): bool => $m->hasTo('refund@example.test') && str_contains($m->render(), 'GC9912'));

    $this->withToken($token)
        ->getJson('/api/v1/admin/reports/sales')
        ->assertOk()
        ->assertJsonPath('data.summary.paid_orders_count', 1)
        ->assertJsonPath('data.summary.gross_sales_centavos', $keptOrder->total_centavos)
        ->assertJsonPath('data.summary.net_profit_centavos', 22_000)
        ->assertJsonPath('data.summary.refunded_orders_count', 1)
        ->assertJsonPath('data.summary.refunded_centavos', 240_000);
});

it('accepts raster photo attachments on both admin and guest order messages and rejects invalid files', function () {
    Mail::fake();
    Storage::fake('public');
    $admin = User::factory()->admin()->create(['email' => 'admin@islasource.test']);
    $token = fulfillmentAdminToken($admin);
    $guestToken = Str::random(64);

    $rfq = Rfq::factory()->create();
    $quotation = Quotation::factory()->for($rfq)->create([
        'status' => 'Accepted',
        'created_by' => $admin->id,
    ]);
    QuotationItem::factory()->for($quotation)->create(['is_available' => true]);
    $order = Order::factory()->for($quotation)->for($rfq)->create([
        'status' => 'Dispatched',
        'payment_status' => 'Paid',
        'paid_centavos' => 150_000,
        'paid_at' => now(),
        'customer_email' => 'buyer@example.test',
        'access_token_hash' => hash('sha256', $guestToken),
        'access_token_encrypted' => $guestToken,
    ]);

    // Admin sends waybill photo without text body (or with body)
    $adminMsg = $this->withToken($token)
        ->post("/api/v1/admin/orders/{$order->id}/messages", [
            'body' => 'Packed styro & Ceres ticket attached.',
            'attachment' => tinyPngUpload('styro.png'),
        ], ['Accept' => 'application/json'])
        ->assertCreated();

    expect($adminMsg->json('data.attachment_path'))->toMatch('#^/storage/order-messages/[A-Za-z0-9]{40}\.png$#');

    // Guest sends 2-hour inspection photo with empty text body (allowed when attachment present!)
    $guestMsg = $this->post("/api/v1/orders/{$guestToken}/messages", [
        'body' => '',
        'attachment' => tinyPngUpload('inspection.png'),
    ], ['Accept' => 'application/json'])
        ->assertCreated();

    expect($guestMsg->json('data.attachment_path'))->toMatch('#^/storage/order-messages/[A-Za-z0-9]{40}\.png$#');

    // Spoofed PHP/SVG rejected on guest message upload
    $badFile = UploadedFile::fake()->createWithContent('evil.svg', '<svg><script>alert(1)</script></svg>');
    $this->post("/api/v1/orders/{$guestToken}/messages", [
        'body' => 'Check this',
        'attachment' => $badFile,
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachment');

    Mail::assertQueued(OrderMessageNotificationMail::class, 2);
});
