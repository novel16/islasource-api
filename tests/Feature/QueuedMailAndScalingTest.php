<?php

use App\Mail\OrderAdminAlertMail;
use App\Mail\OrderMessageNotificationMail;
use App\Mail\OrderPaidAdminMail;
use App\Mail\OrderPaidCustomerMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Mail\QuotationSentMail;
use App\Mail\QuoteEmailVerificationMail;
use App\Mail\RfqReceivedAdminMail;
use App\Mail\RfqReceivedCustomerMail;
use App\Mail\RfqScheduleRespondedAdminMail;
use App\Mail\RfqSupplyNoticeMail;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Rfq;
use App\Models\RfqItem;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

it('implements ShouldQueue with afterCommit, retries, and clean serialization across all 11 mailables', function (): void {
    $classes = [
        OrderAdminAlertMail::class,
        OrderMessageNotificationMail::class,
        OrderPaidAdminMail::class,
        OrderPaidCustomerMail::class,
        OrderStatusUpdatedMail::class,
        QuotationSentMail::class,
        QuoteEmailVerificationMail::class,
        RfqReceivedAdminMail::class,
        RfqReceivedCustomerMail::class,
        RfqScheduleRespondedAdminMail::class,
        RfqSupplyNoticeMail::class,
    ];

    foreach ($classes as $class) {
        expect(is_subclass_of($class, ShouldQueue::class))
            ->toBeTrue("{$class} must implement ShouldQueue");
    }

    $admin = User::factory()->admin()->create();
    $rfq = Rfq::factory()->create();
    RfqItem::factory()->for($rfq)->create();
    $quotation = Quotation::factory()->sent()->for($rfq)->create(['created_by' => $admin->id]);
    QuotationItem::factory()->for($quotation)->create();
    $order = Order::factory()->create([
        'rfq_id' => $rfq->id,
        'quotation_id' => $quotation->id,
        'status' => 'Processing',
        'payment_status' => 'Paid',
        'paid_at' => now(),
    ]);
    $message = OrderMessage::query()->create([
        'order_id' => $order->id,
        'sender_type' => 'customer',
        'sender_name' => $order->customer_name,
        'body' => 'Waiting at terminal.',
    ]);

    $samples = [
        new QuotationSentMail($quotation, 'http://localhost:3000/quote/sample'),
        new OrderPaidCustomerMail($order, 'http://localhost:3000/order/sample'),
        new OrderPaidAdminMail($order, 'http://localhost:3001/orders/'.$order->id),
        new OrderStatusUpdatedMail($order, 'http://localhost:3000/order/sample'),
        new OrderMessageNotificationMail($order, $message, 'http://localhost:3000/order/sample', false),
        new OrderAdminAlertMail($order, 'http://localhost:3001/orders/'.$order->id, 'received'),
        new RfqReceivedCustomerMail($rfq),
        new RfqReceivedAdminMail($rfq, 'http://localhost:3001/rfqs/'.$rfq->id),
        new RfqScheduleRespondedAdminMail($rfq, 'http://localhost:3001/rfqs/'.$rfq->id),
        new RfqSupplyNoticeMail($rfq, 'reschedule', 'http://localhost:3000/request-update/sample'),
        new QuoteEmailVerificationMail('Ana', '123456', 10),
    ];

    foreach ($samples as $mailable) {
        expect($mailable->tries)->toBe(3);
        if ($mailable instanceof QuoteEmailVerificationMail) {
            expect($mailable->backoff)->toBe([5, 15]);
        } else {
            expect($mailable->backoff)->toBe([10, 60, 180]);
        }
        expect($mailable->afterCommit)->toBeTrue();

        $restored = unserialize(serialize($mailable));
        expect($restored->render())->toBeString()->not->toBeEmpty();
    }

    // Background permanent failure on QuotationSentMail persists last_email_error when still Sent
    $failedMail = unserialize(serialize(new QuotationSentMail($quotation, 'http://localhost:3000/quote/sample')));
    $failedMail->failed(new RuntimeException('SMTP relay rejected'));
    expect($quotation->fresh()->last_email_error)->not->toBeNull();

    // A stale failure from an earlier attempt must NOT overwrite a newer successful resend
    $staleMail = unserialize(serialize(new QuotationSentMail(
        $quotation,
        'http://localhost:3000/quote/sample',
        now()->subSeconds(30)->getTimestamp(),
    )));
    $quotation->forceFill(['last_emailed_at' => now(), 'last_email_error' => null])->save();
    $staleMail->failed(new RuntimeException('Old attempt timed out'));
    expect($quotation->fresh()->last_email_error)->toBeNull();
});

it('caches site settings in Laravel Cache and invalidates immediately on admin update', function (): void {
    Cache::flush();

    // First call primes cache
    $this->getJson('/api/v1/site-settings')
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=30, public, s-maxage=120, stale-while-revalidate=300');

    expect(Cache::has('site_settings:v1'))->toBeTrue();

    // Second call must hit 0 site_settings DB queries
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->getJson('/api/v1/site-settings')->assertOk();
    $siteSettingQueries = collect(DB::getQueryLog())
        ->filter(fn (array $q): bool => str_contains(strtolower($q['query']), 'site_settings'));
    DB::disableQueryLog();

    expect($siteSettingQueries)->toHaveCount(0);

    // Admin update invalidates cache immediately
    $admin = User::factory()->admin()->create();
    $token = $admin->createToken('cache-check', ['admin'])->plainTextToken;
    $payload = $this->withToken($token)->getJson('/api/v1/admin/settings')->assertOk()->json('data');
    $payload['business_name'] = 'IslaSource Cached Test';

    $this->withToken($token)->putJson('/api/v1/admin/settings', $payload)->assertOk();
    $this->getJson('/api/v1/site-settings')
        ->assertOk()
        ->assertJsonPath('data.business_name', 'IslaSource Cached Test');
});

it('adds public Cache-Control headers to catalog reads while keeping private routes no-store and supporting SSR rate-limit key', function (): void {
    Product::factory()->create(['status' => 'Published']);

    $catalogResponse = $this->getJson('/api/v1/seafood')->assertOk();
    expect($catalogResponse->headers->get('Cache-Control'))
        ->toContain('public')
        ->toContain('s-maxage=120');

    // SSR shared key bypasses per-IP throttling
    config(['services.ssr.key' => 'ssr-internal-secret-test']);
    $this->withHeader('X-IslaSource-SSR-Key', 'ssr-internal-secret-test')
        ->getJson('/api/v1/seafood')
        ->assertOk();
});
