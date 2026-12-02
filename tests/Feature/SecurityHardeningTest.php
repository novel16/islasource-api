<?php

use App\Mail\OrderPaidCustomerMail;
use App\Models\BlogPost;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderReview;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Rfq;
use App\Models\User;
use App\Services\PayMongoService;
use App\Services\QuoteOtpService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

function tinyHardeningPng(string $name = 'proof.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $name,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j7m0AAAAASUVORK5CYII='),
    );
}

function signedWebhookHeader(string $rawBody, string $secret, ?int $timestamp = null, bool $live = false): string
{
    $ts = (string) ($timestamp ?? now()->getTimestamp());
    $sig = hash_hmac('sha256', "{$ts}.{$rawBody}", $secret);

    return $live ? "t={$ts},te=,li={$sig}" : "t={$ts},te={$sig},li=";
}

function makeOrderWithToken(array $orderOverrides = []): array
{
    $admin = User::factory()->admin()->create();
    $token = Str::random(64);
    $rfq = Rfq::factory()->create(['status' => 'Quoted']);
    $quotation = Quotation::factory()->for($rfq)->create([
        'status' => 'Accepted',
        'subtotal_centavos' => 200_000,
        'delivery_centavos' => 25_000,
        'total_centavos' => 225_000,
        'created_by' => $admin->id,
    ]);
    $qItem = QuotationItem::factory()->for($quotation)->create([
        'product_name' => 'Alimasag (Blue Crabs)',
        'is_available' => true,
        'line_selling_centavos' => 200_000,
    ]);
    $order = Order::factory()->for($quotation)->for($rfq)->create(array_replace([
        'status' => 'Awaiting Payment',
        'payment_status' => 'Unpaid',
        'subtotal_centavos' => 200_000,
        'delivery_centavos' => 25_000,
        'total_centavos' => 225_000,
        'paid_centavos' => 0,
        'access_token_hash' => hash('sha256', $token),
        'access_token_encrypted' => $token,
    ], $orderOverrides));

    return [$order, $token, $admin, $qItem];
}

// --- F-01: Guest Upload Orphan DoS + Aggregate Per-IP Rate Limit ---

it('does not leave orphaned uploaded files on disk when message or review requests fail validation or target nonexistent tokens', function (): void {
    Storage::fake('public');
    Mail::fake();

    $fakeToken = Str::random(64);

    // Nonexistent order token on guest message & guest review
    $this->post("/api/v1/orders/{$fakeToken}/messages", [
        'body' => 'Probe upload',
        'attachment' => tinyHardeningPng('ghost-msg.png'),
    ], ['Accept' => 'application/json'])->assertNotFound();

    $this->post("/api/v1/orders/{$fakeToken}/review", [
        'service_rating' => 5,
        'packing_rating' => 5,
        'comment' => 'Probe review upload',
        'photo' => tinyHardeningPng('ghost-review.png'),
    ], ['Accept' => 'application/json'])->assertNotFound();

    // Closed order rejecting guest & admin messages, plus non-completed order rejecting review
    [$completedOrder, $completedToken, $admin] = makeOrderWithToken([
        'status' => 'Completed',
        'payment_status' => 'Paid',
        'paid_centavos' => 225_000,
        'completed_at' => now(),
    ]);

    $this->post("/api/v1/orders/{$completedToken}/messages", [
        'body' => 'Too late',
        'attachment' => tinyHardeningPng('closed-guest.png'),
    ], ['Accept' => 'application/json'])->assertStatus(409);

    $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
    $this->withToken($adminToken)->post("/api/v1/admin/orders/{$completedOrder->id}/messages", [
        'body' => 'Admin too late',
        'attachment' => tinyHardeningPng('closed-admin.png'),
    ], ['Accept' => 'application/json'])->assertUnprocessable();

    [$processingOrder, $processingToken] = makeOrderWithToken([
        'status' => 'Processing',
        'payment_status' => 'Paid',
        'paid_centavos' => 225_000,
    ]);

    $this->post("/api/v1/orders/{$processingToken}/review", [
        'service_rating' => 5,
        'packing_rating' => 5,
        'comment' => 'Too early to review',
        'photo' => tinyHardeningPng('early-review.png'),
    ], ['Accept' => 'application/json'])->assertStatus(409);

    expect(Storage::disk('public')->allFiles('order-messages'))->toBe([]);
    expect(Storage::disk('public')->allFiles('order-reviews'))->toBe([]);
});

it('enforces an aggregate per-IP limit across rotating guest tokens on guest-action and guest-read', function (): void {
    for ($i = 0; $i < 20; $i++) {
        $randomToken = Str::random(64);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->postJson("/api/v1/orders/{$randomToken}/messages", ['body' => 'ping'])
            ->assertNotFound();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
        ->postJson('/api/v1/orders/'.Str::random(64).'/messages', ['body' => 'ping'])
        ->assertTooManyRequests();

    for ($i = 0; $i < 60; $i++) {
        $randomToken = Str::random(64);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.78'])
            ->getJson("/api/v1/orders/{$randomToken}")
            ->assertNotFound();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.78'])
        ->getJson('/api/v1/orders/'.Str::random(64))
        ->assertTooManyRequests();
});

// --- F-03 & F-04: PayMongo Payment State Integrity, Currency/Livemode, Replay Window, Event Dedup ---

it('rejects stale, future, and non-numeric timestamps in PayMongo webhook signatures', function (): void {
    $rawBody = '{"data":{"id":"evt_ts_check","attributes":{"type":"checkout_session.payment.paid"}}}';
    $secret = 'whsk_test_replay_secret';
    config()->set('services.paymongo', [
        'secret_key' => 'sk_test_123456',
        'webhook_secret' => $secret,
    ]);

    $service = app(PayMongoService::class);

    // Fresh timestamp passes
    expect($service->verifyWebhookSignature($rawBody, signedWebhookHeader($rawBody, $secret, now()->getTimestamp())))->toBeTrue();

    // 10 minutes old fails
    expect($service->verifyWebhookSignature($rawBody, signedWebhookHeader($rawBody, $secret, now()->subMinutes(10)->getTimestamp())))->toBeFalse();

    // 10 minutes in the future fails
    expect($service->verifyWebhookSignature($rawBody, signedWebhookHeader($rawBody, $secret, now()->addMinutes(10)->getTimestamp())))->toBeFalse();

    // Non-numeric timestamp fails
    $badTs = 'notanumber';
    $badSig = hash_hmac('sha256', "{$badTs}.{$rawBody}", $secret);
    expect($service->verifyWebhookSignature($rawBody, "t={$badTs},te={$badSig},li="))->toBeFalse();
});

it('refuses to flip Cancelled or Refunded orders back to Paid and enforces PHP currency, livemode, and reference matching', function (): void {
    Mail::fake();
    config()->set('services.paymongo', [
        'secret_key' => 'sk_test_123456',
        'webhook_secret' => 'whsk_test_state_secret',
        'base_url' => 'https://api.paymongo.com/v1',
    ]);

    [$cancelledOrder] = makeOrderWithToken([
        'status' => 'Cancelled',
        'payment_status' => 'Unpaid',
        'cancelled_at' => now()->subHour(),
    ]);
    OrderPayment::factory()->for($cancelledOrder)->create([
        'status' => 'Pending',
        'amount_centavos' => 225_000,
        'paymongo_checkout_session_id' => 'cs_cancelled_1',
    ]);

    [$refundedOrder, $refundedToken] = makeOrderWithToken([
        'status' => 'Refunded',
        'payment_status' => 'Refunded',
        'paid_centavos' => 225_000,
        'paid_at' => now()->subDay(),
        'refunded_at' => now()->subHour(),
    ]);
    OrderPayment::factory()->for($refundedOrder)->create([
        'status' => 'Paid',
        'amount_centavos' => 225_000,
        'paymongo_checkout_session_id' => 'cs_refunded_1',
    ]);

    foreach ([
        ['evt' => 'evt_cancelled_late', 'cs' => 'cs_cancelled_1', 'order' => $cancelledOrder],
        ['evt' => 'evt_refunded_replay', 'cs' => 'cs_refunded_1', 'order' => $refundedOrder],
    ] as $case) {
        $body = json_encode([
            'data' => [
                'id' => $case['evt'],
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                    'livemode' => false,
                    'data' => [
                        'id' => $case['cs'],
                        'attributes' => [
                            'livemode' => false,
                            'metadata' => [
                                'order_id' => (string) $case['order']->id,
                                'order_reference' => $case['order']->reference,
                            ],
                            'payments' => [[
                                'id' => 'pay_'.$case['evt'],
                                'attributes' => [
                                    'status' => 'paid',
                                    'amount' => 225_000,
                                    'currency' => 'PHP',
                                ],
                            ]],
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/v1/webhooks/paymongo', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PAYMONGO_SIGNATURE' => signedWebhookHeader($body, 'whsk_test_state_secret'),
        ], $body)->assertOk();
    }

    expect($cancelledOrder->fresh()->status)->toBe('Cancelled')
        ->and($cancelledOrder->fresh()->payment_status)->toBe('Unpaid');
    expect($refundedOrder->fresh()->status)->toBe('Refunded')
        ->and($refundedOrder->fresh()->payment_status)->toBe('Refunded');
    Mail::assertNotQueued(OrderPaidCustomerMail::class);

    // verify-payment must skip Refunded orders without calling PayMongo, and reject non-PHP currency
    [$usdOrder, $usdToken] = makeOrderWithToken();
    OrderPayment::factory()->for($usdOrder)->create([
        'status' => 'Pending',
        'amount_centavos' => 225_000,
        'paymongo_checkout_session_id' => 'cs_usd_1',
    ]);
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_usd_1' => Http::response([
            'data' => [
                'id' => 'cs_usd_1',
                'attributes' => [
                    'livemode' => false,
                    'payments' => [[
                        'id' => 'pay_usd_1',
                        'attributes' => ['status' => 'paid', 'amount' => 225_000, 'currency' => 'USD'],
                    ]],
                ],
            ],
        ], 200),
    ]);
    $this->postJson("/api/v1/orders/{$refundedToken}/verify-payment")
        ->assertOk()
        ->assertJsonPath('data.status', 'Refunded')
        ->assertJsonPath('data.payment_status', 'Refunded');
    Http::assertNothingSent();

    $this->postJson("/api/v1/orders/{$usdToken}/verify-payment")
        ->assertOk()
        ->assertJsonPath('data.payment_status', 'Unpaid');

    // Mismatched metadata.order_reference fallback must be ignored
    [$refOrder] = makeOrderWithToken();
    $badRefBody = json_encode([
        'data' => [
            'id' => 'evt_bad_ref_1',
            'attributes' => [
                'type' => 'checkout_session.payment.paid',
                'data' => [
                    'id' => 'cs_unknown_session',
                    'attributes' => [
                        'livemode' => false,
                        'metadata' => [
                            'order_id' => (string) $refOrder->id,
                            'order_reference' => 'ORD-WRONG-REF',
                        ],
                        'payments' => [[
                            'id' => 'pay_bad_ref',
                            'attributes' => ['status' => 'paid', 'amount' => 225_000, 'currency' => 'PHP'],
                        ]],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/v1/webhooks/paymongo', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PAYMONGO_SIGNATURE' => signedWebhookHeader($badRefBody, 'whsk_test_state_secret'),
    ], $badRefBody)->assertOk();
    expect($refOrder->fresh()->payment_status)->toBe('Unpaid');
});

it('deduplicates replayed PayMongo webhook events by event id', function (): void {
    config()->set('services.paymongo', [
        'secret_key' => 'sk_test_123456',
        'webhook_secret' => 'whsk_test_dedup_secret',
    ]);

    [$order] = makeOrderWithToken();
    $payment = OrderPayment::factory()->for($order)->create([
        'status' => 'Pending',
        'paymongo_payment_intent_id' => 'pi_dedup_1',
    ]);

    $body = json_encode([
        'data' => [
            'id' => 'evt_unique_dedup_1',
            'attributes' => [
                'type' => 'payment.failed',
                'data' => [
                    'attributes' => [
                        'payment_intent_id' => 'pi_dedup_1',
                        'last_payment_error' => ['failed_message' => 'Expired QR'],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $header = signedWebhookHeader($body, 'whsk_test_dedup_secret');

    $this->call('POST', '/api/v1/webhooks/paymongo', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PAYMONGO_SIGNATURE' => $header,
    ], $body)->assertOk();

    expect($payment->fresh()->status)->toBe('Failed');

    // Reset row to Pending in DB to prove the duplicate event ID is skipped at controller level
    OrderPayment::query()->whereKey($payment->id)->update(['status' => 'Pending']);

    $this->call('POST', '/api/v1/webhooks/paymongo', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PAYMONGO_SIGNATURE' => $header,
    ], $body)->assertOk();

    expect($payment->fresh()->status)->toBe('Pending');
});

// --- F-09: OrderService::startCheckout() Pending Session Reuse ---

it('reuses a recent pending PayMongo checkout session instead of flooding new sessions', function (): void {
    config()->set('services.paymongo', [
        'secret_key' => 'sk_test_123456',
        'base_url' => 'https://api.paymongo.com/v1',
    ]);

    [$order, $token] = makeOrderWithToken();

    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions' => Http::response([
            'data' => [
                'id' => 'cs_reuse_1',
                'attributes' => [
                    'checkout_url' => 'https://checkout.paymongo.com/cs_reuse_1',
                    'payment_intent' => ['id' => 'pi_reuse_1'],
                ],
            ],
        ], 200),
    ]);

    $first = $this->postJson("/api/v1/orders/{$token}/checkout")
        ->assertOk()
        ->json('data.checkout_url');

    $second = $this->postJson("/api/v1/orders/{$token}/checkout")
        ->assertOk()
        ->json('data.checkout_url');

    expect($first)->toBe('https://checkout.paymongo.com/cs_reuse_1')
        ->and($second)->toBe($first);
    expect($order->payments()->count())->toBe(1);
    Http::assertSentCount(1);
});

// --- F-05 & F-10: AI Assistant Global Circuit Breaker, Server-Minted Session, Strict Zone Redaction ---

it('mints server-owned AI session tokens, enforces a global Gemini circuit breaker, and redacts unparenthesized street addresses', function (): void {
    config([
        'services.gemini.api_key' => 'test-gemini-key',
        'services.gemini.model' => 'gemini-3.5-flash-lite',
        'services.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        'services.gemini.timeout' => 15,
        'services.gemini.global_per_minute_limit' => 2,
    ]);

    $rfq = Rfq::factory()->create([
        'reference' => 'RFQ-2026-RAWADDR',
        'customer_email' => 'raw@example.com',
        'delivery_location' => 'Bantayan Island - Sitio Maligaya, House #42, Brgy. Baod',
        'status' => 'Reviewing',
    ]);

    $capturedToolPayload = null;
    $callCount = 0;

    Http::fake(function (Request $request) use (&$capturedToolPayload, &$callCount) {
        $callCount++;
        $data = $request->data();

        if ($callCount === 1) {
            return Http::response([
                'id' => 'v1_raw_1',
                'steps' => [[
                    'type' => 'function_call',
                    'id' => 'c_raw',
                    'name' => 'check_quote_request_status',
                    'arguments' => ['reference' => 'RFQ-2026-RAWADDR', 'email' => 'raw@example.com'],
                ]],
            ], 200);
        }

        if ($callCount === 2) {
            $capturedToolPayload = $data['input'][0]['result'][0]['text'] ?? '';

            return Http::response([
                'id' => 'v1_raw_2',
                'outputs' => [['type' => 'text', 'text' => 'Checked your quote safely.']],
            ], 200);
        }

        return Http::response([
            'id' => 'v1_turn_'.$callCount,
            'outputs' => [['type' => 'text', 'text' => 'Normal reply.']],
        ], 200);
    });

    // Client-invented session token must be replaced by a server-minted token
    $clientInvented = str_repeat('z', 64);
    $res1 = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
        ->postJson('/api/v1/assistant/chat', [
            'message' => 'Check RFQ-2026-RAWADDR for raw@example.com',
            'session_token' => $clientInvented,
        ])
        ->assertOk()
        ->assertJsonPath('data.fallback', false)
        ->json('data');

    expect($res1['session_token'])->not->toBe($clientInvented);
    expect(Cache::has('assistant_session:'.hash('sha256', $clientInvented)))->toBeFalse();
    expect($capturedToolPayload)->toContain('Bantayan Island')
        ->not->toContain('Sitio Maligaya')
        ->not->toContain('House #42')
        ->not->toContain('Baod');

    // Second request uses the 2nd global slot
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.12'])
        ->postJson('/api/v1/assistant/chat', ['message' => 'Hello'])
        ->assertOk()
        ->assertJsonPath('data.fallback', false);

    $callsBeforeCap = $callCount;

    // Third request from a different IP hits global circuit breaker and degrades gracefully without calling Gemini
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.13'])
        ->postJson('/api/v1/assistant/chat', ['message' => 'Are you open?'])
        ->assertOk()
        ->assertJsonPath('data.fallback', true);

    expect($callCount)->toBe($callsBeforeCap);
});

// --- F-07: OTP Atomic Lock ---

it('blocks concurrent guest RFQ submission while the per-email OTP lock is held', function (): void {
    Mail::fake();
    $email = 'locked@example.test';
    $code = app(QuoteOtpService::class)->issueCode($email);

    $lock = Cache::lock('quote_otp:lock:'.hash('sha256', $email), 10);
    expect($lock->get())->toBeTrue();

    try {
        $this->postJson('/api/v1/quote-requests', [
            'customer_name' => 'Maria Santos',
            'email' => $email,
            'phone' => '+63 917 555 0199',
            'location' => 'Bantayan Island (Bantayan) — Poblacion',
            'terms_accepted' => true,
            'verification_code' => $code,
            'items' => [[
                'product_id' => null,
                'name' => 'Dried danggit',
                'quantity' => 3,
                'unit' => 'kg',
                'notes' => '',
            ]],
        ])->assertTooManyRequests();
    } finally {
        $lock->release();
    }
});

// --- F-06: API Security Headers ---

it('attaches baseline HTTP security headers to API responses', function (): void {
    $response = $this->getJson('/api/v1/seafood')->assertOk();

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and((string) $response->headers->get('Permissions-Policy'))->toContain('camera=()');
});

// --- F-12: Policy & Gate Consistency ---

it('enforces explicit policies for BlogPost and OrderReview and manage-settings gate', function (): void {
    $activeAdmin = User::factory()->admin()->create();
    $inactiveAdmin = User::factory()->admin()->create(['is_active' => false]);
    $regularUser = User::factory()->create(['is_admin' => false]);

    expect(Gate::forUser($activeAdmin)->allows('viewAny', BlogPost::class))->toBeTrue()
        ->and(Gate::forUser($inactiveAdmin)->allows('viewAny', BlogPost::class))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('viewAny', BlogPost::class))->toBeFalse();

    expect(Gate::forUser($activeAdmin)->allows('viewAny', OrderReview::class))->toBeTrue()
        ->and(Gate::forUser($inactiveAdmin)->allows('viewAny', OrderReview::class))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('viewAny', OrderReview::class))->toBeFalse();

    expect(Gate::forUser($activeAdmin)->allows('manage-settings'))->toBeTrue()
        ->and(Gate::forUser($inactiveAdmin)->allows('manage-settings'))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('manage-settings'))->toBeFalse();
});
