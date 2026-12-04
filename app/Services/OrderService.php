<?php

namespace App\Services;

use App\Mail\OrderAdminAlertMail;
use App\Mail\OrderMessageNotificationMail;
use App\Mail\OrderPaidAdminMail;
use App\Mail\OrderPaidCustomerMail;
use App\Mail\OrderPaymentRejectedMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\OrderPayment;
use App\Models\OrderReview;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Support\DeferredMail;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class OrderService
{
    public function __construct(
        private readonly PayMongoService $payMongo,
        private readonly SiteSettingService $siteSettings,
    ) {}

    public function trackingUrl(Order $order): ?string
    {
        $token = $order->access_token_encrypted;

        if (! is_string($token) || $token === '') {
            return null;
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

        return "{$frontendUrl}/order/{$token}";
    }

    public function createFromAcceptedQuotation(Quotation $quotation): Order
    {
        $existing = Order::query()->where('quotation_id', $quotation->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $quotation->loadMissing('rfq');
        $plainToken = Str::random(64);

        return Order::query()->create([
            'quotation_id' => $quotation->id,
            'rfq_id' => $quotation->rfq_id,
            'reference' => 'ORD-'.now()->format('Y').'-'.Str::upper(Str::random(8)),
            'status' => 'Awaiting Payment',
            'payment_status' => 'Unpaid',
            'customer_name' => $quotation->rfq->customer_name,
            'customer_email' => $quotation->rfq->customer_email,
            'customer_phone' => $quotation->rfq->customer_phone,
            'delivery_location' => $quotation->rfq->delivery_location,
            'requested_delivery_date' => $quotation->rfq->requested_delivery_date,
            'confirmed_delivery_date' => $quotation->confirmed_delivery_date ?? $quotation->rfq->proposed_delivery_date ?? $quotation->rfq->requested_delivery_date,
            'subtotal_centavos' => $quotation->subtotal_centavos,
            'delivery_centavos' => $quotation->delivery_centavos,
            'total_centavos' => $quotation->total_centavos,
            'paid_centavos' => 0,
            'access_token_hash' => hash('sha256', $plainToken),
            'access_token_encrypted' => $plainToken,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Order>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = Order::query()->with(['quotation.items', 'payments.reviewer']);

        if ($filters['status'] ?? null) {
            $query->where('status', $filters['status']);
        }

        if ($filters['payment_status'] ?? null) {
            $query->where('payment_status', $filters['payment_status']);
        }

        $search = $filters['search'] ?? null;

        if ($search !== null && $search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->whereLike('reference', '%'.$search.'%')
                    ->orWhereLike('customer_name', '%'.$search.'%')
                    ->orWhereLike('customer_email', '%'.$search.'%')
                    ->orWhereHas('quotation', fn (Builder $q): Builder => $q->whereLike('reference', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('id')->paginate($filters['per_page'] ?? 15)
            ->appends(array_filter($filters, fn (mixed $value): bool => $value !== null));
    }

    public function findForAdmin(Order $order): Order
    {
        return $order->load(['quotation.items', 'rfq', 'payments.reviewer', 'messages']);
    }

    public function findForGuest(string $token): Order
    {
        $order = Order::query()
            ->with(['quotation.items', 'payments', 'messages', 'review.items', 'review.order'])
            ->where('access_token_hash', hash('sha256', $token))
            ->first();

        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(Order::class);
        }

        return $order;
    }

    /** @return array{order: Order, checkout_url: string} */
    public function startCheckout(string $token): array
    {
        $order = $this->findForGuest($token);

        return Cache::lock("order:checkout:{$order->id}", 15)->block(5, function () use ($order, $token): array {
            $fresh = $order->fresh(['quotation.items', 'payments']);

            if ($fresh === null) {
                throw (new ModelNotFoundException)->setModel(Order::class);
            }

            if ($fresh->payment_status === 'Paid') {
                throw ValidationException::withMessages([
                    'status' => 'This order has already been paid.',
                ]);
            }

            if ($fresh->status !== 'Awaiting Payment') {
                throw ValidationException::withMessages([
                    'status' => 'This order is no longer open for payment.',
                ]);
            }

            $recentPending = $fresh->payments
                ->first(fn (OrderPayment $payment): bool => $payment->status === 'Pending'
                    && is_string($payment->checkout_url)
                    && $payment->checkout_url !== ''
                    && $payment->created_at !== null
                    && $payment->created_at->greaterThanOrEqualTo(now()->subMinutes(10)));

            if ($recentPending !== null) {
                return [
                    'order' => $fresh,
                    'checkout_url' => (string) $recentPending->checkout_url,
                ];
            }

            $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
            $successUrl = "{$frontendUrl}/order/{$token}?payment=success";
            $cancelUrl = "{$frontendUrl}/order/{$token}?payment=cancelled";

            $session = $this->payMongo->createQrPhCheckoutSession($fresh, $successUrl, $cancelUrl);

            $updatedOrder = DB::transaction(function () use ($fresh, $session): Order {
                $locked = Order::query()->lockForUpdate()->findOrFail($fresh->id);

                if ($locked->payment_status === 'Paid') {
                    throw ValidationException::withMessages([
                        'status' => 'This order has already been paid.',
                    ]);
                }

                if ($locked->status !== 'Awaiting Payment') {
                    throw ValidationException::withMessages([
                        'status' => 'This order is no longer open for payment.',
                    ]);
                }

                $locked->payments()->create([
                    'provider' => 'paymongo',
                    'payment_method' => 'qrph',
                    'status' => 'Pending',
                    'amount_centavos' => $locked->total_centavos,
                    'paymongo_checkout_session_id' => $session['id'],
                    'paymongo_payment_intent_id' => $session['payment_intent_id'],
                    'checkout_url' => $session['checkout_url'],
                ]);

                return $locked->refresh()->load(['quotation.items', 'payments']);
            });

            return [
                'order' => $updatedOrder,
                'checkout_url' => $session['checkout_url'],
            ];
        });
    }

    public function verifyCheckoutPayment(string $token): Order
    {
        $order = $this->findForGuest($token);

        if (
            in_array($order->payment_status, ['Paid', 'Refunded'], true)
            || in_array($order->status, ['Cancelled', 'Refunded'], true)
        ) {
            return $order;
        }

        $latestPayment = $order->payments
            ->first(fn (OrderPayment $payment): bool => is_string($payment->paymongo_checkout_session_id) && $payment->paymongo_checkout_session_id !== '');

        if ($latestPayment === null) {
            return $order;
        }

        $sessionData = $this->payMongo->retrieveCheckoutSession((string) $latestPayment->paymongo_checkout_session_id);
        $paidPayment = $this->extractPaidPayment($sessionData, $order->total_centavos);

        if ($paidPayment !== null) {
            return $this->recordPaidPayment(
                orderId: $order->id,
                checkoutSessionId: (string) $latestPayment->paymongo_checkout_session_id,
                paymongoPaymentId: $paidPayment['id'],
                amountCentavos: $paidPayment['amount'],
            );
        }

        return $order->refresh()->load(['quotation.items', 'payments', 'messages']);
    }

    /** @return array<int, mixed> */
    public static function messageAttachmentRules(): array
    {
        return [
            'nullable',
            'file',
            'max:5120',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof UploadedFile || ! $value->isValid()) {
                    $fail('Upload a valid JPG, PNG, or WebP photo up to 5 MB.');

                    return;
                }

                $info = @getimagesize($value->getRealPath());
                if ($info === false || ! in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    $fail('Upload a valid JPG, PNG, or WebP photo up to 5 MB.');
                }
            },
        ];
    }

    public function addAdminMessage(Order $order, User $admin, string $body, ?UploadedFile $attachment = null): OrderMessage
    {
        $storedPath = null;

        try {
            $message = DB::transaction(function () use ($order, $admin, $body, $attachment, &$storedPath): OrderMessage {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

                if (in_array($locked->status, ['Completed', 'Cancelled', 'Refunded'], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Messaging is closed for completed, cancelled, or refunded orders.',
                    ]);
                }

                $storedPath = $attachment !== null ? $this->storeMessageAttachment($attachment) : null;

                return $locked->messages()->create([
                    'sender_type' => 'admin',
                    'sender_user_id' => $admin->id,
                    'sender_name' => trim($admin->name) !== '' ? trim($admin->name) : 'IslaSource Seafoods',
                    'body' => trim($body),
                    'attachment_path' => $storedPath,
                ]);
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                $this->deleteStoredAttachment($storedPath);
            }

            throw $exception;
        }

        $orderUrl = ($this->trackingUrl($order) ?? rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/')).'#messages';

        DeferredMail::send(
            $order->customer_email,
            new OrderMessageNotificationMail($order, $message, $orderUrl, false),
            'Failed to send order message notification to customer.',
            ['order_id' => $order->id, 'reference' => $order->reference],
        );

        return $message;
    }

    public function addGuestMessage(string $token, string $body, ?UploadedFile $attachment = null): OrderMessage
    {
        $storedPath = null;

        try {
            $result = DB::transaction(function () use ($token, $body, $attachment, &$storedPath): array {
                $locked = Order::query()
                    ->where('access_token_hash', hash('sha256', $token))
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    throw (new ModelNotFoundException)->setModel(Order::class);
                }

                if (in_array($locked->status, ['Completed', 'Cancelled', 'Refunded'], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Messaging is closed for completed, cancelled, or refunded orders.',
                    ]);
                }

                $storedPath = $attachment !== null ? $this->storeMessageAttachment($attachment) : null;

                $message = $locked->messages()->create([
                    'sender_type' => 'customer',
                    'sender_user_id' => null,
                    'sender_name' => $locked->customer_name,
                    'body' => trim($body),
                    'attachment_path' => $storedPath,
                ]);

                return ['order' => $locked, 'message' => $message];
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                $this->deleteStoredAttachment($storedPath);
            }

            throw $exception;
        }

        /** @var Order $order */
        $order = $result['order'];
        /** @var OrderMessage $message */
        $message = $result['message'];

        $adminUrl = rtrim((string) config('app.admin_url', 'http://localhost:3001'), '/').'/orders/'.$order->id.'#messages';

        foreach (User::activeAdminEmails() as $adminEmail) {
            DeferredMail::send(
                $adminEmail,
                new OrderMessageNotificationMail($order, $message, $adminUrl, true),
                'Failed to send order message notification to admin.',
                ['order_id' => $order->id, 'reference' => $order->reference, 'admin_email' => $adminEmail],
            );
        }

        return $message;
    }

    public function confirmGuestOrderReceived(string $token): Order
    {
        $order = DB::transaction(function () use ($token): Order {
            $locked = Order::query()
                ->where('access_token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(Order::class);
            }

            if ($locked->payment_status !== 'Paid' || $locked->status !== 'Dispatched') {
                throw ValidationException::withMessages([
                    'status' => 'Only dispatched orders can be confirmed received.',
                ]);
            }

            $locked->fill([
                'status' => 'Completed',
                'completed_at' => now(),
            ])->save();

            return $locked->refresh()->load(['quotation.items', 'payments', 'messages', 'review.items']);
        });

        $adminUrl = rtrim((string) config('app.admin_url', 'http://localhost:3001'), '/').'/orders/'.$order->id;

        foreach (User::activeAdminEmails() as $adminEmail) {
            DeferredMail::send(
                $adminEmail,
                new OrderAdminAlertMail($order, $adminUrl, 'received'),
                'Failed to send order received alert to admin.',
                ['order_id' => $order->id, 'reference' => $order->reference, 'admin_email' => $adminEmail],
            );
        }

        return $order;
    }

    /** @param array<string, mixed> $validated */
    public function submitGuestReview(string $token, array $validated, ?UploadedFile $photo = null): OrderReview
    {
        $storedPhoto = null;

        try {
            $result = DB::transaction(function () use ($token, $validated, $photo, &$storedPhoto): array {
                $locked = Order::query()
                    ->with(['quotation.items.rfqItem'])
                    ->where('access_token_hash', hash('sha256', $token))
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    throw (new ModelNotFoundException)->setModel(Order::class);
                }

                if ($locked->status !== 'Completed') {
                    throw ValidationException::withMessages([
                        'status' => 'Reviews can only be submitted once your order is completed.',
                    ]);
                }

                if ($locked->review()->exists()) {
                    throw ValidationException::withMessages([
                        'order' => 'A review has already been submitted for this order.',
                    ]);
                }

                $storedPhoto = $photo !== null ? $this->storeRasterAttachment($photo, 'order-reviews') : null;

                $submittedByItem = collect($validated['items'] ?? [])
                    ->mapWithKeys(static fn (array $row): array => [(int) $row['quotation_item_id'] => (int) $row['rating']]);

                $review = $locked->review()->create([
                    'status' => 'Pending',
                    'service_rating' => (int) $validated['service_rating'],
                    'packing_rating' => (int) $validated['packing_rating'],
                    'comment' => trim((string) $validated['comment']),
                    'photo_path' => $storedPhoto,
                    'masked_author' => OrderReview::maskBuyerIdentity($locked->customer_name, $locked->delivery_location),
                ]);

                $availableItems = $locked->quotation->items->where('is_available', true)->values();
                foreach ($availableItems as $qItem) {
                    /** @var QuotationItem $qItem */
                    $rating = (int) ($submittedByItem->get($qItem->id) ?? 5);
                    $rating = max(1, min(5, $rating));

                    $productId = $qItem->rfqItem?->product_id;
                    if ($productId === null) {
                        $matchedId = Product::withTrashed()->where('name', $qItem->product_name)->value('id');
                        $productId = $matchedId !== null ? (int) $matchedId : null;
                    }

                    $review->items()->create([
                        'quotation_item_id' => $qItem->id,
                        'product_id' => $productId,
                        'product_name' => $qItem->product_name,
                        'rating' => $rating,
                    ]);
                }

                return ['order' => $locked, 'review' => $review->load(['items', 'order'])];
            });
        } catch (Throwable $exception) {
            if ($storedPhoto !== null) {
                $this->deleteStoredAttachment($storedPhoto);
            }

            throw $exception;
        }

        /** @var Order $order */
        $order = $result['order'];
        /** @var OrderReview $review */
        $review = $result['review'];

        $adminUrl = rtrim((string) config('app.admin_url', 'http://localhost:3001'), '/').'/reviews';

        foreach (User::activeAdminEmails() as $adminEmail) {
            DeferredMail::send(
                $adminEmail,
                new OrderAdminAlertMail($order, $adminUrl, 'review', $review),
                'Failed to send new review alert to admin.',
                ['order_id' => $order->id, 'review_id' => $review->id, 'admin_email' => $adminEmail],
            );
        }

        return $review;
    }

    /** @param array<string, mixed> $payload */
    public function handlePayMongoWebhook(array $payload): void
    {
        $eventType = data_get($payload, 'data.attributes.type');
        $eventData = data_get($payload, 'data.attributes.data');

        if (! is_string($eventType) || ! is_array($eventData)) {
            return;
        }

        if ($eventType === 'checkout_session.payment.paid') {
            $eventLiveMode = data_get($payload, 'data.attributes.livemode');
            $expectedLiveMode = str_starts_with((string) config('services.paymongo.secret_key', ''), 'sk_live_');

            if (is_bool($eventLiveMode) && $eventLiveMode !== $expectedLiveMode) {
                Log::warning('PayMongo webhook livemode mismatch ignored.', [
                    'event_livemode' => $eventLiveMode,
                    'expected_livemode' => $expectedLiveMode,
                ]);

                return;
            }

            $sessionId = data_get($eventData, 'id');
            $payment = is_string($sessionId) && $sessionId !== ''
                ? OrderPayment::query()->where('paymongo_checkout_session_id', $sessionId)->first()
                : null;

            $order = $payment?->order;

            if ($order === null) {
                $metadataOrderId = data_get($eventData, 'attributes.metadata.order_id');
                $metadataOrderRef = data_get($eventData, 'attributes.metadata.order_reference');

                if (is_numeric($metadataOrderId) && is_string($metadataOrderRef) && trim($metadataOrderRef) !== '') {
                    $candidate = Order::query()->find((int) $metadataOrderId);
                    if ($candidate !== null && $candidate->reference === trim($metadataOrderRef)) {
                        $order = $candidate;
                    }
                }
            }

            if ($order === null) {
                return;
            }

            $paidPayment = $this->extractPaidPayment($eventData, $order->total_centavos);

            if ($paidPayment === null) {
                Log::warning('PayMongo checkout_session.payment.paid did not include a full paid payment.', [
                    'order_id' => $order->id,
                    'checkout_session_id' => $sessionId,
                ]);

                return;
            }

            $this->recordPaidPayment(
                orderId: $order->id,
                checkoutSessionId: is_string($sessionId) ? $sessionId : null,
                paymongoPaymentId: $paidPayment['id'],
                amountCentavos: $paidPayment['amount'],
            );

            return;
        }

        if (in_array($eventType, ['payment.failed', 'qrph.expired'], true)) {
            $intentId = data_get($eventData, 'attributes.payment_intent_id');

            if (is_string($intentId) && $intentId !== '') {
                OrderPayment::query()
                    ->where('paymongo_payment_intent_id', $intentId)
                    ->where('status', 'Pending')
                    ->update([
                        'status' => $eventType === 'qrph.expired' ? 'Expired' : 'Failed',
                        'failure_reason' => $eventType === 'qrph.expired'
                            ? 'QR Ph code expired before payment was completed.'
                            : (string) (data_get($eventData, 'attributes.last_payment_error.failed_message') ?? 'Payment failed.'),
                    ]);
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    public function updateStatus(Order $order, string $nextStatus, ?string $cancelReason = null, array $attributes = []): Order
    {
        $transitioned = DB::transaction(function () use ($order, $nextStatus, $cancelReason, $attributes): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($nextStatus === 'Cancelled') {
                if (in_array($locked->payment_status, ['Paid', 'Refunded'], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Paid orders cannot be cancelled directly.',
                    ]);
                }

                if ($locked->status === 'Cancelled') {
                    throw ValidationException::withMessages([
                        'status' => 'This order is already cancelled.',
                    ]);
                }

                $locked->fill([
                    'status' => 'Cancelled',
                    'cancelled_at' => now(),
                    'cancel_reason' => ($cancelReason ?? '') === '' ? null : trim($cancelReason),
                ])->save();

                return $locked->refresh()->load(['quotation.items', 'rfq', 'payments.reviewer', 'messages']);
            }

            if ($nextStatus === 'Refunded') {
                if ($locked->payment_status !== 'Paid' || in_array($locked->status, ['Completed', 'Refunded'], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Only active paid orders can be marked as refunded.',
                    ]);
                }

                $reason = trim((string) ($attributes['refund_reason'] ?? ''));
                if ($reason === '') {
                    throw ValidationException::withMessages([
                        'refund_reason' => 'Enter a refund reason or reference.',
                    ]);
                }

                $locked->fill([
                    'status' => 'Refunded',
                    'payment_status' => 'Refunded',
                    'refunded_at' => now(),
                    'refund_reason' => $reason,
                ])->save();

                return $locked->refresh()->load(['quotation.items', 'rfq', 'payments.reviewer', 'messages']);
            }

            $allowedNext = [
                'Processing' => 'Packed',
                'Packed' => 'Dispatched',
                'Dispatched' => 'Completed',
            ];

            if ($locked->payment_status !== 'Paid') {
                throw ValidationException::withMessages([
                    'status' => 'Full payment must be verified before processing this order.',
                ]);
            }

            if (($allowedNext[$locked->status] ?? null) !== $nextStatus) {
                throw ValidationException::withMessages([
                    'status' => "Cannot move order from {$locked->status} to {$nextStatus}.",
                ]);
            }

            $timestampField = match ($nextStatus) {
                'Packed' => 'packed_at',
                'Dispatched' => 'dispatched_at',
                'Completed' => 'completed_at',
            };

            $updates = [
                'status' => $nextStatus,
                $timestampField => now(),
            ];

            if ($nextStatus === 'Dispatched') {
                foreach (['dispatch_mode', 'dispatch_reference', 'dispatch_contact', 'dispatch_eta', 'dispatch_photo'] as $field) {
                    if (array_key_exists($field, $attributes)) {
                        $val = is_string($attributes[$field]) ? trim($attributes[$field]) : null;
                        $updates[$field] = $val === '' ? null : $val;
                    }
                }
            }

            $locked->fill($updates)->save();

            return $locked->refresh()->load(['quotation.items', 'rfq', 'payments.reviewer', 'messages']);
        });

        if (in_array($transitioned->status, ['Packed', 'Dispatched', 'Completed', 'Refunded'], true)) {
            $this->notifyStatusUpdated($transitioned);
        }

        return $transitioned;
    }

    private function recordPaidPayment(
        int $orderId,
        ?string $checkoutSessionId,
        ?string $paymongoPaymentId,
        int $amountCentavos,
    ): Order {
        $result = DB::transaction(function () use ($orderId, $checkoutSessionId, $paymongoPaymentId, $amountCentavos): array {
            $locked = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($locked->payment_status === 'Paid') {
                return [
                    'order' => $locked->load(['quotation.items', 'payments', 'messages']),
                    'newly_paid' => false,
                ];
            }

            if ($locked->payment_status !== 'Unpaid' || $locked->status !== 'Awaiting Payment') {
                Log::critical('Received PayMongo paid event for a non-payable order; manual reconciliation required.', [
                    'order_id' => $locked->id,
                    'reference' => $locked->reference,
                    'status' => $locked->status,
                    'payment_status' => $locked->payment_status,
                    'checkout_session_id' => $checkoutSessionId,
                    'paymongo_payment_id' => $paymongoPaymentId,
                    'amount_centavos' => $amountCentavos,
                ]);

                return [
                    'order' => $locked->load(['quotation.items', 'payments', 'messages']),
                    'newly_paid' => false,
                ];
            }

            $now = now();
            $payment = $checkoutSessionId !== null
                ? $locked->payments()->where('paymongo_checkout_session_id', $checkoutSessionId)->first()
                : null;

            if ($payment !== null) {
                $payment->fill([
                    'status' => 'Paid',
                    'paymongo_payment_id' => $paymongoPaymentId ?? $payment->paymongo_payment_id,
                    'amount_centavos' => $amountCentavos,
                    'paid_at' => $now,
                    'failure_reason' => null,
                ])->save();
            } else {
                $locked->payments()->create([
                    'provider' => 'paymongo',
                    'payment_method' => 'qrph',
                    'status' => 'Paid',
                    'amount_centavos' => $amountCentavos,
                    'paymongo_checkout_session_id' => $checkoutSessionId,
                    'paymongo_payment_id' => $paymongoPaymentId,
                    'paid_at' => $now,
                ]);
            }

            $locked->fill([
                'payment_status' => 'Paid',
                'paid_centavos' => $amountCentavos,
                'paid_at' => $now,
                'status' => $locked->status === 'Awaiting Payment' ? 'Processing' : $locked->status,
            ])->save();

            return [
                'order' => $locked->refresh()->load(['quotation.items', 'payments', 'messages']),
                'newly_paid' => true,
            ];
        });

        if ($result['newly_paid']) {
            $this->notifyPaid($result['order']);
        }

        return $result['order'];
    }

    /**
     * @param  array<string, mixed>  $sessionData
     * @return array{id: ?string, amount: int}|null
     */
    private function extractPaidPayment(array $sessionData, int $expectedCentavos): ?array
    {
        $sessionLiveMode = data_get($sessionData, 'attributes.livemode');
        $expectedLiveMode = str_starts_with((string) config('services.paymongo.secret_key', ''), 'sk_live_');

        if (is_bool($sessionLiveMode) && $sessionLiveMode !== $expectedLiveMode) {
            return null;
        }

        $payments = data_get($sessionData, 'attributes.payments', []);

        if (is_array($payments)) {
            foreach ($payments as $payment) {
                if (! is_array($payment)) {
                    continue;
                }

                $status = data_get($payment, 'attributes.status');
                $amount = (int) data_get($payment, 'attributes.amount', 0);
                $currency = strtoupper((string) data_get($payment, 'attributes.currency', ''));

                if ($status === 'paid' && $currency === 'PHP' && $amount >= $expectedCentavos) {
                    $id = data_get($payment, 'id');

                    return [
                        'id' => is_string($id) && $id !== '' ? $id : null,
                        'amount' => $amount,
                    ];
                }
            }
        }

        return null;
    }

    /** @return array<int, mixed> */
    public static function paymentProofRules(): array
    {
        return [
            'required',
            'file',
            'max:8192',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof UploadedFile || ! $value->isValid()) {
                    $fail('Upload a valid GCash/Maya receipt image (JPG, PNG, WebP, HEIC) or PDF up to 8 MB.');

                    return;
                }

                if (self::detectPaymentProofFormat($value) === null) {
                    $fail('Unsupported receipt file format. Upload a JPG, PNG, WebP, HEIC image, or PDF receipt up to 8 MB.');
                }
            },
        ];
    }

    /** @return ?array{mime: string, ext: string} */
    public static function detectPaymentProofFormat(UploadedFile $file): ?array
    {
        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_readable($realPath)) {
            return null;
        }

        $header = (string) file_get_contents($realPath, false, null, 0, 32);
        if ($header === '') {
            return null;
        }

        // Reject script/HTML payloads disguised as images or PDFs
        $trimmedHead = ltrim($header);
        if (str_starts_with($trimmedHead, '<?php') || str_starts_with(strtolower($trimmedHead), '<html') || str_starts_with(strtolower($trimmedHead), '<svg')) {
            return null;
        }

        // Standard raster formats verified by getimagesize
        $info = @getimagesize($realPath);
        if ($info !== false) {
            return match ($info['mime'] ?? '') {
                'image/jpeg' => ['mime' => 'image/jpeg', 'ext' => 'jpg'],
                'image/png' => ['mime' => 'image/png', 'ext' => 'png'],
                'image/webp' => ['mime' => 'image/webp', 'ext' => 'webp'],
                default => null,
            };
        }

        // PDF e-receipts verified by %PDF- magic header
        if (str_starts_with($header, '%PDF-')) {
            return ['mime' => 'application/pdf', 'ext' => 'pdf'];
        }

        // iPhone / mobile HEIC & HEIF ISO-BMFF container brands
        if (strlen($header) >= 12 && substr($header, 4, 4) === 'ftyp') {
            $brand = strtolower(substr($header, 8, 4));
            if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx'], true)) {
                return ['mime' => 'image/heic', 'ext' => 'heic'];
            }
            if (in_array($brand, ['mif1', 'msf1', 'heif'], true)) {
                return ['mime' => 'image/heif', 'ext' => 'heif'];
            }
        }

        // Fallback via PHP finfo magic bytes
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = strtolower((string) $finfo->file($realPath));

            return match ($detected) {
                'image/jpeg' => ['mime' => 'image/jpeg', 'ext' => 'jpg'],
                'image/png' => ['mime' => 'image/png', 'ext' => 'png'],
                'image/webp' => ['mime' => 'image/webp', 'ext' => 'webp'],
                'image/heic' => ['mime' => 'image/heic', 'ext' => 'heic'],
                'image/heif' => ['mime' => 'image/heif', 'ext' => 'heif'],
                'application/pdf' => ['mime' => 'application/pdf', 'ext' => 'pdf'],
                default => null,
            };
        }

        return null;
    }

    public function submitManualPayment(
        string $token,
        string $paymentMethod,
        ?string $referenceNumber,
        UploadedFile $proof,
    ): Order {
        $method = strtolower(trim($paymentMethod));
        $manualSettings = $this->siteSettings->all()['manual_payments'] ?? [];
        if (! in_array($method, OrderPayment::MANUAL_METHODS, true) || ! ($manualSettings[$method]['enabled'] ?? false)) {
            throw ValidationException::withMessages([
                'payment_method' => ucfirst($method).' payment is currently unavailable. Please choose an active payment method.',
            ]);
        }

        $cleanRef = is_string($referenceNumber) ? trim($referenceNumber) : '';
        $normalizedRef = $cleanRef !== '' ? strtoupper((string) preg_replace('/\s+/', '', $cleanRef)) : null;

        $order = $this->findForGuest($token);

        return Cache::lock("order:manual-payment:{$order->id}", 15)->block(5, function () use ($order, $method, $normalizedRef, $proof): Order {
            $storedPath = null;

            try {
                $result = DB::transaction(function () use ($order, $method, $normalizedRef, $proof, &$storedPath): array {
                    $locked = Order::query()
                        ->with(['quotation.items', 'payments'])
                        ->lockForUpdate()
                        ->findOrFail($order->id);

                    if ($locked->payment_status === 'Paid') {
                        throw ValidationException::withMessages([
                            'status' => 'This order has already been paid.',
                        ]);
                    }

                    if ($locked->status !== 'Awaiting Payment') {
                        throw ValidationException::withMessages([
                            'status' => 'This order is no longer open for payment.',
                        ]);
                    }

                    $hasPendingReview = $locked->payment_status === 'Under Review'
                        || $locked->payments()->where('status', 'Under Review')->exists();

                    if ($hasPendingReview) {
                        throw ValidationException::withMessages([
                            'status' => 'Your payment receipt is already under review. You can only upload again if an admin rejects it.',
                        ]);
                    }

                    if ($normalizedRef !== null) {
                        $duplicateExists = OrderPayment::query()
                            ->where('order_id', '!=', $locked->id)
                            ->whereIn('status', ['Under Review', 'Paid'])
                            ->whereRaw('UPPER(reference_number) = ?', [$normalizedRef])
                            ->exists();

                        if ($duplicateExists) {
                            throw ValidationException::withMessages([
                                'reference_number' => 'This reference number has already been submitted on another order.',
                            ]);
                        }
                    }

                    $stored = $this->storePrivatePaymentProof($proof);
                    $storedPath = $stored['path'];

                    $payment = OrderPayment::query()->create([
                        'order_id' => $locked->id,
                        'provider' => 'manual',
                        'payment_method' => $method,
                        'status' => 'Under Review',
                        'amount_centavos' => $locked->total_centavos,
                        'reference_number' => $normalizedRef,
                        'proof_path' => $stored['path'],
                        'proof_mime' => $stored['mime'],
                        'proof_original_name' => $stored['original_name'],
                        'submitted_at' => now(),
                    ]);

                    $locked->fill([
                        'payment_status' => 'Under Review',
                    ])->save();

                    return [
                        'order' => $locked->refresh()->load(['quotation.items', 'payments', 'messages', 'review.items', 'review.order']),
                        'payment' => $payment,
                    ];
                });
            } catch (Throwable $exception) {
                if ($storedPath !== null) {
                    Storage::disk('local')->delete($storedPath);
                }

                throw $exception;
            }

            /** @var Order $updatedOrder */
            $updatedOrder = $result['order'];
            /** @var OrderPayment $submittedPayment */
            $submittedPayment = $result['payment'];

            $adminUrl = rtrim((string) config('app.admin_url', 'http://localhost:3001'), '/').'/orders/'.$updatedOrder->id;

            foreach (User::activeAdminEmails() as $adminEmail) {
                DeferredMail::send(
                    $adminEmail,
                    new OrderAdminAlertMail($updatedOrder, $adminUrl, 'payment_submitted', null, $submittedPayment),
                    'Failed to send manual payment submission alert to admin.',
                    ['order_id' => $updatedOrder->id, 'payment_id' => $submittedPayment->id, 'admin_email' => $adminEmail],
                );
            }

            return $updatedOrder;
        });
    }

    public function approveManualPayment(Order $order, OrderPayment $payment, User $admin): Order
    {
        $approvedOrder = DB::transaction(function () use ($order, $payment, $admin): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedPayment = OrderPayment::query()
                ->where('id', $payment->id)
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPayment === null) {
                throw (new ModelNotFoundException)->setModel(OrderPayment::class);
            }

            if ($lockedPayment->provider !== 'manual' || $lockedPayment->status !== 'Under Review') {
                throw ValidationException::withMessages([
                    'payment' => 'Only manual payment receipts currently under review can be approved.',
                ]);
            }

            if ($lockedOrder->payment_status === 'Paid' || $lockedOrder->status !== 'Awaiting Payment') {
                throw ValidationException::withMessages([
                    'status' => 'This order is no longer awaiting payment approval.',
                ]);
            }

            $now = now();
            $lockedPayment->fill([
                'status' => 'Paid',
                'paid_at' => $now,
                'reviewed_by' => $admin->id,
                'reviewed_at' => $now,
                'rejection_reason' => null,
                'failure_reason' => null,
            ])->save();

            $lockedOrder->fill([
                'payment_status' => 'Paid',
                'status' => 'Processing',
                'paid_centavos' => $lockedOrder->total_centavos,
                'paid_at' => $now,
            ])->save();

            return $lockedOrder->refresh()->load(['quotation.items', 'rfq', 'payments.reviewer', 'messages']);
        });

        $this->notifyPaid($approvedOrder);

        return $approvedOrder;
    }

    public function rejectManualPayment(Order $order, OrderPayment $payment, User $admin, string $reason): Order
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 3) {
            throw ValidationException::withMessages([
                'reason' => 'Please enter a short reason explaining why the receipt was rejected.',
            ]);
        }

        $result = DB::transaction(function () use ($order, $payment, $admin, $cleanReason): array {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedPayment = OrderPayment::query()
                ->where('id', $payment->id)
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPayment === null) {
                throw (new ModelNotFoundException)->setModel(OrderPayment::class);
            }

            if ($lockedPayment->provider !== 'manual' || $lockedPayment->status !== 'Under Review') {
                throw ValidationException::withMessages([
                    'payment' => 'Only manual payment receipts currently under review can be rejected.',
                ]);
            }

            if ($lockedOrder->payment_status === 'Paid') {
                throw ValidationException::withMessages([
                    'status' => 'Paid orders cannot have their payment proof rejected.',
                ]);
            }

            $lockedPayment->fill([
                'status' => 'Rejected',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => $cleanReason,
                'failure_reason' => $cleanReason,
            ])->save();

            $lockedOrder->fill([
                'payment_status' => 'Rejected',
            ])->save();

            return [
                'order' => $lockedOrder->refresh()->load(['quotation.items', 'rfq', 'payments.reviewer', 'messages']),
                'payment' => $lockedPayment->refresh(),
            ];
        });

        /** @var Order $updatedOrder */
        $updatedOrder = $result['order'];
        /** @var OrderPayment $rejectedPayment */
        $rejectedPayment = $result['payment'];

        $orderUrl = $this->trackingUrl($updatedOrder) ?? rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

        DeferredMail::send(
            $updatedOrder->customer_email,
            new OrderPaymentRejectedMail($updatedOrder, $rejectedPayment, $orderUrl),
            'Failed to send payment rejection email to customer.',
            ['order_id' => $updatedOrder->id, 'payment_id' => $rejectedPayment->id],
        );

        return $updatedOrder;
    }

    public function resolveProofForAdmin(Order $order, OrderPayment $payment): OrderPayment
    {
        if ((int) $payment->order_id !== (int) $order->id || ! is_string($payment->proof_path) || $payment->proof_path === '') {
            throw (new ModelNotFoundException)->setModel(OrderPayment::class);
        }

        if (! Storage::disk('local')->exists($payment->proof_path)) {
            throw (new ModelNotFoundException)->setModel(OrderPayment::class);
        }

        return $payment;
    }

    public function resolveProofForGuest(string $token, int $paymentId): OrderPayment
    {
        $order = Order::query()
            ->where('access_token_hash', hash('sha256', $token))
            ->first();

        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(Order::class);
        }

        $payment = OrderPayment::query()
            ->where('id', $paymentId)
            ->where('order_id', $order->id)
            ->first();

        if ($payment === null || ! is_string($payment->proof_path) || $payment->proof_path === '' || ! Storage::disk('local')->exists($payment->proof_path)) {
            throw (new ModelNotFoundException)->setModel(OrderPayment::class);
        }

        return $payment;
    }

    /** @return array{path: string, mime: string, original_name: string} */
    private function storePrivatePaymentProof(UploadedFile $file): array
    {
        $detected = self::detectPaymentProofFormat($file);
        if ($detected === null) {
            throw new RuntimeException('Unsupported payment proof MIME type.');
        }

        $filename = Str::random(40).'.'.$detected['ext'];
        $stored = Storage::disk('local')->putFileAs('payment-proofs', $file, $filename);

        if ($stored === false) {
            throw new RuntimeException('Could not store uploaded payment proof.');
        }

        $rawOriginal = trim((string) basename($file->getClientOriginalName()));
        $safeOriginal = preg_replace('/[^A-Za-z0-9._ -]/', '', $rawOriginal) ?: "receipt.{$detected['ext']}";

        return [
            'path' => $stored,
            'mime' => $detected['mime'],
            'original_name' => Str::limit($safeOriginal, 160, ''),
        ];
    }

    private function storeMessageAttachment(UploadedFile $file): string
    {
        return $this->storeRasterAttachment($file, 'order-messages');
    }

    private function deleteStoredAttachment(string $publicPath): void
    {
        if (str_starts_with($publicPath, '/storage/')) {
            Storage::disk('public')->delete(substr($publicPath, strlen('/storage/')));
        }
    }

    private function storeRasterAttachment(UploadedFile $file, string $directory): string
    {
        $info = @getimagesize($file->getRealPath());
        $ext = match ($info['mime'] ?? '') {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('Unsupported attachment MIME type.'),
        };

        $filename = Str::random(40).'.'.$ext;
        $stored = Storage::disk('public')->putFileAs($directory, $file, $filename);

        if ($stored === false) {
            throw new RuntimeException('Could not store uploaded attachment.');
        }

        return '/storage/'.$stored;
    }

    private function notifyPaid(Order $order): void
    {
        $orderUrl = $this->trackingUrl($order) ?? rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

        DeferredMail::send(
            $order->customer_email,
            new OrderPaidCustomerMail($order, $orderUrl),
            'Failed to send order payment receipt email to customer.',
            ['order_id' => $order->id, 'reference' => $order->reference],
        );

        $adminUrl = rtrim((string) config('app.admin_url', 'http://localhost:3001'), '/').'/orders/'.$order->id;

        foreach (User::activeAdminEmails() as $adminEmail) {
            DeferredMail::send(
                $adminEmail,
                new OrderPaidAdminMail($order, $adminUrl),
                'Failed to send order paid notification to admin.',
                ['order_id' => $order->id, 'reference' => $order->reference, 'admin_email' => $adminEmail],
            );
        }
    }

    private function notifyStatusUpdated(Order $order): void
    {
        $orderUrl = $this->trackingUrl($order) ?? rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');

        DeferredMail::send(
            $order->customer_email,
            new OrderStatusUpdatedMail($order, $orderUrl),
            'Failed to send order status email to customer.',
            ['order_id' => $order->id, 'reference' => $order->reference, 'status' => $order->status],
        );
    }
}
