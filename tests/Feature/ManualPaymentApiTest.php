<?php

use App\Mail\OrderAdminAlertMail;
use App\Mail\OrderPaidAdminMail;
use App\Mail\OrderPaidCustomerMail;
use App\Mail\OrderPaymentRejectedMail;
use App\Models\Order;
use App\Models\OrderPayment;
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

function manualPayAdminToken(?User $admin = null): string
{
    $user = $admin ?? User::factory()->admin()->create();

    return $user->createToken('manual-payments', ['admin'])->plainTextToken;
}

function createAwaitingPaymentOrder(int $totalCentavos = 185_000): array
{
    $token = Str::random(64);
    $rfq = Rfq::factory()->create([
        'status' => 'Quoted',
        'customer_name' => 'Katrina Lim',
        'customer_email' => 'katrina@example.com',
        'delivery_location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)',
    ]);
    $quotation = Quotation::factory()->sent(Str::random(64))->for($rfq)->create([
        'status' => 'Accepted',
        'subtotal_centavos' => $totalCentavos,
        'delivery_centavos' => 0,
        'total_centavos' => $totalCentavos,
        'deposit_percent' => 100,
        'deposit_centavos' => $totalCentavos,
        'balance_centavos' => 0,
    ]);
    QuotationItem::factory()->for($quotation)->create([
        'product_name' => 'Alimasag Blue Crabs',
        'is_available' => true,
        'line_selling_centavos' => $totalCentavos,
    ]);

    $order = Order::query()->create([
        'quotation_id' => $quotation->id,
        'rfq_id' => $rfq->id,
        'reference' => 'ORD-2026-'.Str::upper(Str::random(8)),
        'status' => 'Awaiting Payment',
        'payment_status' => 'Unpaid',
        'customer_name' => $rfq->customer_name,
        'customer_email' => $rfq->customer_email,
        'customer_phone' => $rfq->customer_phone,
        'delivery_location' => $rfq->delivery_location,
        'subtotal_centavos' => $totalCentavos,
        'delivery_centavos' => 0,
        'total_centavos' => $totalCentavos,
        'paid_centavos' => 0,
        'access_token_hash' => hash('sha256', $token),
        'access_token_encrypted' => $token,
    ]);

    return [$order, $token];
}

function fakeValidPngUpload(string $filename = 'gcash-receipt.png'): UploadedFile
{
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2dIAAAAASUVORK5CYII=', true);

    return UploadedFile::fake()->createWithContent($filename, (string) $pngBytes);
}

function fakeValidPdfUpload(string $filename = 'maya-receipt.pdf'): UploadedFile
{
    $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";

    return UploadedFile::fake()->createWithContent($filename, $pdf);
}

function fakeValidHeicUpload(string $filename = 'IMG_2048.HEIC'): UploadedFile
{
    // Minimal ISO-BMFF header with ftypheic brand
    $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00heicmif1";

    return UploadedFile::fake()->createWithContent($filename, $heic);
}

it('lets admins configure and toggle GCash and Maya manual payment accounts in site settings', function () {
    $adminToken = manualPayAdminToken();

    $settings = $this->withToken($adminToken)
        ->getJson('/api/v1/admin/settings')
        ->assertOk()
        ->json('data');

    expect($settings['manual_payments']['gcash']['enabled'])->toBeTrue();
    expect($settings['manual_payments']['maya']['enabled'])->toBeTrue();

    $payload = $settings;
    $payload['manual_payments']['gcash'] = [
        'enabled' => true,
        'account_name' => 'Juan Dela Cruz',
        'account_number' => '0917 555 0199',
        'qr_image' => '/storage/products/gcash_qr_01.png',
        'instructions' => 'Send exact total to GCash and upload your receipt.',
    ];
    $payload['manual_payments']['maya'] = [
        'enabled' => false,
        'account_name' => 'Juan Dela Cruz',
        'account_number' => '0918 555 0188',
        'qr_image' => '',
        'instructions' => 'Maya currently paused.',
    ];

    $this->withToken($adminToken)
        ->putJson('/api/v1/admin/settings', $payload)
        ->assertOk()
        ->assertJsonPath('data.manual_payments.gcash.account_number', '0917 555 0199')
        ->assertJsonPath('data.manual_payments.gcash.qr_image', '/storage/products/gcash_qr_01.png')
        ->assertJsonPath('data.manual_payments.maya.enabled', false);

    $this->getJson('/api/v1/site-settings')
        ->assertOk()
        ->assertJsonPath('data.manual_payments.gcash.enabled', true)
        ->assertJsonPath('data.manual_payments.gcash.account_number', '0917 555 0199')
        ->assertJsonPath('data.manual_payments.maya.enabled', false);

    // Reject external/traversal QR image paths
    $badPayload = $payload;
    $badPayload['manual_payments']['gcash']['qr_image'] = 'https://evil.example/qr.png';
    $this->withToken($adminToken)
        ->putJson('/api/v1/admin/settings', $badPayload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['manual_payments.gcash.qr_image']);
});

it('submits GCash manual receipt without reference number, locks re-uploads, stores privately, and notifies admin', function () {
    Storage::fake('local');
    Storage::fake('public');
    Mail::fake();

    $admin = User::factory()->admin()->create(['email' => 'ops@islasource.ph']);
    [$order, $token] = createAwaitingPaymentOrder(245_000);

    $response = $this->post('/api/v1/orders/'.$token.'/manual-payment', [
        'payment_method' => 'gcash',
        'proof' => fakeValidPngUpload('GCash_Receipt_20261204'), // extensionless Android download!
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.payment_status', 'Under Review')
        ->assertJsonPath('data.status', 'Awaiting Payment')
        ->assertJsonPath('data.manual_payments.0.payment_method', 'gcash')
        ->assertJsonPath('data.manual_payments.0.status', 'Under Review')
        ->assertJsonPath('data.manual_payments.0.has_proof', true);

    $payment = OrderPayment::query()->where('order_id', $order->id)->firstOrFail();
    expect($payment->provider)->toBe('manual');
    expect($payment->reference_number)->toBeNull();
    expect($payment->proof_mime)->toBe('image/png');
    expect($payment->proof_path)->toStartWith('payment-proofs/');
    expect($response->getContent())->not->toContain($payment->proof_path);

    // Stored on PRIVATE local disk, NOT public disk
    Storage::disk('local')->assertExists($payment->proof_path);
    Storage::disk('public')->assertMissing($payment->proof_path);

    // Admin notified by email
    Mail::assertQueued(OrderAdminAlertMail::class, function (OrderAdminAlertMail $mail) use ($admin, $order): bool {
        return $mail->hasTo($admin->email)
            && $mail->order->is($order)
            && $mail->alertType === 'payment_submitted';
    });

    // Strict re-upload lock while Under Review
    $this->post('/api/v1/orders/'.$token.'/manual-payment', [
        'payment_method' => 'gcash',
        'proof' => fakeValidPngUpload('second.png'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(409);

    // Proof streaming authorization: unauthenticated blocked, guest owner & admin allowed
    $this->get('/api/v1/admin/orders/'.$order->id.'/payments/'.$payment->id.'/proof')
        ->assertUnauthorized();

    $this->get('/api/v1/orders/'.Str::random(64).'/payments/'.$payment->id.'/proof')
        ->assertNotFound();

    $guestStream = $this->get('/api/v1/orders/'.$token.'/payments/'.$payment->id.'/proof')
        ->assertOk();
    expect($guestStream->headers->get('Content-Type'))->toContain('image/png');
    expect($guestStream->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect($guestStream->headers->get('Cache-Control'))->toContain('no-store');

    $adminStream = $this->withToken(manualPayAdminToken($admin))
        ->get('/api/v1/admin/orders/'.$order->id.'/payments/'.$payment->id.'/proof')
        ->assertOk();
    expect($adminStream->headers->get('Content-Type'))->toContain('image/png');
});

it('accepts PDF and iPhone HEIC receipts while blocking forged PHP/HTML files and disabled wallets', function () {
    Storage::fake('local');
    Mail::fake();

    // PDF receipt
    [$orderPdf, $tokenPdf] = createAwaitingPaymentOrder(120_000);
    $this->post('/api/v1/orders/'.$tokenPdf.'/manual-payment', [
        'payment_method' => 'maya',
        'reference_number' => 'MAYA-99182736',
        'proof' => fakeValidPdfUpload(),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.manual_payments.0.proof_mime', 'application/pdf')
        ->assertJsonPath('data.manual_payments.0.reference_number', 'MAYA-99182736');

    // Duplicate reference number blocked on a second order
    [$orderDup, $tokenDup] = createAwaitingPaymentOrder(120_000);
    $this->post('/api/v1/orders/'.$tokenDup.'/manual-payment', [
        'payment_method' => 'maya',
        'reference_number' => 'maya-99182736',
        'proof' => fakeValidPngUpload(),
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference_number']);

    // iPhone HEIC receipt
    [$orderHeic, $tokenHeic] = createAwaitingPaymentOrder(150_000);
    $this->post('/api/v1/orders/'.$tokenHeic.'/manual-payment', [
        'payment_method' => 'gcash',
        'proof' => fakeValidHeicUpload(),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.manual_payments.0.proof_mime', 'image/heic');

    // Forged PHP disguised as .jpg must be rejected
    [$orderEvil, $tokenEvil] = createAwaitingPaymentOrder(100_000);
    $evil = UploadedFile::fake()->createWithContent('receipt.jpg', '<?php system($_GET["c"]); ?>');
    $this->post('/api/v1/orders/'.$tokenEvil.'/manual-payment', [
        'payment_method' => 'gcash',
        'proof' => $evil,
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['proof']);

    // Disable Maya in admin settings and verify guest cannot submit Maya proof
    $adminToken = manualPayAdminToken();
    $settings = $this->withToken($adminToken)->getJson('/api/v1/admin/settings')->json('data');
    $settings['manual_payments']['maya']['enabled'] = false;
    $this->withToken($adminToken)->putJson('/api/v1/admin/settings', $settings)->assertOk();

    $this->post('/api/v1/orders/'.$tokenEvil.'/manual-payment', [
        'payment_method' => 'maya',
        'proof' => fakeValidPngUpload(),
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payment_method']);
});

it('lets admin reject an unclear proof to unlock re-upload, and approve the resubmitted proof to mark paid', function () {
    Storage::fake('local');
    Mail::fake();

    $admin = User::factory()->admin()->create(['email' => 'verify@islasource.ph']);
    $adminToken = manualPayAdminToken($admin);
    [$order, $token] = createAwaitingPaymentOrder(310_000);

    // 1. First upload (GCash)
    $this->post('/api/v1/orders/'.$token.'/manual-payment', [
        'payment_method' => 'gcash',
        'proof' => fakeValidPngUpload('blurry.png'),
    ], ['Accept' => 'application/json'])->assertCreated();

    $firstPayment = OrderPayment::query()->where('order_id', $order->id)->firstOrFail();

    // 2. Admin rejects with reason
    $this->withToken($adminToken)
        ->postJson('/api/v1/admin/orders/'.$order->id.'/payments/'.$firstPayment->id.'/reject', [
            'reason' => 'Receipt photo is blurry. Please re-upload a clear screenshot.',
        ])
        ->assertOk()
        ->assertJsonPath('data.payment_status', 'Rejected')
        ->assertJsonPath('data.status', 'Awaiting Payment')
        ->assertJsonPath('data.payments.0.status', 'Rejected')
        ->assertJsonPath('data.payments.0.rejection_reason', 'Receipt photo is blurry. Please re-upload a clear screenshot.');

    Mail::assertQueued(OrderPaymentRejectedMail::class, function (OrderPaymentRejectedMail $mail) use ($order): bool {
        return $mail->hasTo($order->customer_email) && $mail->order->is($order);
    });

    // 3. Re-upload is now unlocked (customer switches to Maya with clear receipt)
    $this->post('/api/v1/orders/'.$token.'/manual-payment', [
        'payment_method' => 'maya',
        'reference_number' => '802918273645',
        'proof' => fakeValidPngUpload('clear-maya.png'),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.payment_status', 'Under Review');

    $secondPayment = OrderPayment::query()->where('order_id', $order->id)->orderByDesc('id')->firstOrFail();
    expect($secondPayment->id)->not->toBe($firstPayment->id);

    // 4. Admin approves second payment
    $this->withToken($adminToken)
        ->postJson('/api/v1/admin/orders/'.$order->id.'/payments/'.$secondPayment->id.'/approve')
        ->assertOk()
        ->assertJsonPath('data.payment_status', 'Paid')
        ->assertJsonPath('data.status', 'Processing')
        ->assertJsonPath('data.paid_centavos', 310_000)
        ->assertJsonPath('data.payments.0.status', 'Paid');

    Mail::assertQueued(OrderPaidCustomerMail::class, function (OrderPaidCustomerMail $m) use ($order): bool {
        $rendered = $m->render();

        return $m->order->is($order)
            && str_contains($rendered, 'Paid via Maya')
            && str_contains($rendered, 'Total Paid (Maya)')
            && ! str_contains($rendered, 'PayMongo')
            && ! str_contains($rendered, 'QR Ph');
    });
    Mail::assertQueued(OrderPaidAdminMail::class, function (OrderPaidAdminMail $m) use ($order): bool {
        $rendered = $m->render();

        return $m->order->is($order)
            && str_contains($m->envelope()->subject, 'Order Paid via Maya')
            && str_contains($rendered, 'via Maya')
            && ! str_contains($rendered, 'PayMongo')
            && ! str_contains($rendered, 'QR Ph');
    });

    // Re-approving or uploading after Paid is blocked
    $this->withToken($adminToken)
        ->postJson('/api/v1/admin/orders/'.$order->id.'/payments/'.$secondPayment->id.'/approve')
        ->assertUnprocessable();

    $this->post('/api/v1/orders/'.$token.'/manual-payment', [
        'payment_method' => 'gcash',
        'proof' => fakeValidPngUpload('extra.png'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(409);
});
