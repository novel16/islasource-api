<?php

namespace App\Http\Controllers\Api\V1\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\Orders\IndexOrderRequest;
use App\Http\Requests\Api\V1\Admin\Orders\UpdateOrderRequest;
use App\Http\Resources\Api\V1\Admin\Orders\OrderCollection;
use App\Http\Resources\Api\V1\Admin\Orders\OrderResource;
use App\Http\Resources\Api\V1\Orders\OrderMessageResource;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    public function index(IndexOrderRequest $request): OrderCollection
    {
        return new OrderCollection($this->orders->paginate($request->validated()));
    }

    public function show(Request $request, Order $order): OrderResource
    {
        abort_unless($request->user()?->can('view', $order) ?? false, 403);

        return new OrderResource($this->orders->findForAdmin($order));
    }

    public function update(UpdateOrderRequest $request, Order $order): OrderResource
    {
        $validated = $request->validated();

        return new OrderResource($this->orders->updateStatus(
            $order,
            $validated['status'],
            $validated['cancel_reason'] ?? null,
            $validated,
        ));
    }

    public function storeMessage(Request $request, Order $order): JsonResponse
    {
        abort_unless($request->user()?->can('update', $order) ?? false, 403);
        $validated = validator(
            [
                'body' => is_string($request->input('body')) ? trim($request->input('body')) : $request->input('body'),
                'attachment' => $request->file('attachment'),
            ],
            [
                'body' => ['required_without:attachment', 'nullable', 'string', 'max:2000'],
                'attachment' => OrderService::messageAttachmentRules(),
            ],
        )->validate();

        return (new OrderMessageResource($this->orders->addAdminMessage(
            $order,
            $request->user(),
            (string) ($validated['body'] ?? ''),
            $request->file('attachment'),
        )))->response()->setStatusCode(201);
    }

    public function approvePayment(Request $request, Order $order, OrderPayment $payment): OrderResource
    {
        abort_unless($request->user()?->can('update', $order) ?? false, 403);

        return new OrderResource($this->orders->approveManualPayment($order, $payment, $request->user()));
    }

    public function rejectPayment(Request $request, Order $order, OrderPayment $payment): OrderResource
    {
        abort_unless($request->user()?->can('update', $order) ?? false, 403);

        $validated = validator(
            ['reason' => is_string($request->input('reason')) ? trim($request->input('reason')) : $request->input('reason')],
            ['reason' => ['required', 'string', 'min:3', 'max:500']],
        )->validate();

        return new OrderResource($this->orders->rejectManualPayment(
            $order,
            $payment,
            $request->user(),
            (string) $validated['reason'],
        ));
    }

    public function showPaymentProof(Request $request, Order $order, OrderPayment $payment): StreamedResponse
    {
        abort_unless($request->user()?->can('view', $order) ?? false, 403);

        $resolved = $this->orders->resolveProofForAdmin($order, $payment);
        $mime = $resolved->proof_mime ?: 'application/octet-stream';
        $filename = $resolved->proof_original_name ?: 'payment-receipt';

        return Storage::disk('local')->response($resolved->proof_path, $filename, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
