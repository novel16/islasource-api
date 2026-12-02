<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\OrderService;
use App\Services\PayMongoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PayMongoWebhookController extends Controller
{
    public function __construct(
        private readonly PayMongoService $payMongo,
        private readonly OrderService $orders,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $signature = $request->header('Paymongo-Signature');

        if (! $this->payMongo->verifyWebhookSignature($rawBody, is_string($signature) ? $signature : null)) {
            return response()->json(['message' => 'Invalid webhook signature.'], 400);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid JSON payload.'], 400);
        }

        $eventId = data_get($payload, 'data.id');
        $dedupKey = is_string($eventId) && $eventId !== ''
            ? 'paymongo_webhook:event:'.hash('sha256', $eventId)
            : null;

        if ($dedupKey !== null && ! Cache::add($dedupKey, true, now()->addDays(2))) {
            return response()->json(['received' => true]);
        }

        try {
            $this->orders->handlePayMongoWebhook($payload);
        } catch (Throwable $exception) {
            if ($dedupKey !== null) {
                Cache::forget($dedupKey);
            }

            throw $exception;
        }

        return response()->json(['received' => true]);
    }
}
