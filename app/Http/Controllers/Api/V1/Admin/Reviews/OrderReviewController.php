<?php

namespace App\Http\Controllers\Api\V1\Admin\Reviews;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Orders\OrderReviewResource;
use App\Models\OrderReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class OrderReviewController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewAny', OrderReview::class) ?? false, 403);

        $filters = $request->validate([
            'status' => ['nullable', 'string', Rule::in(OrderReview::STATUSES)],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = OrderReview::query()->with(['order', 'items']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search): void {
                $inner->whereLike('masked_author', '%'.$search.'%')
                    ->orWhereLike('comment', '%'.$search.'%')
                    ->orWhereHas('order', fn (Builder $o): Builder => $o
                        ->whereLike('reference', '%'.$search.'%')
                        ->orWhereLike('customer_name', '%'.$search.'%'));
            });
        }

        $paginator = $query
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->appends(array_filter($filters, fn (mixed $v): bool => $v !== null));

        return OrderReviewResource::collection($paginator)->additional([
            'meta' => [
                'pending_count' => OrderReview::query()->where('status', 'Pending')->count(),
            ],
        ]);
    }

    public function update(Request $request, OrderReview $orderReview): OrderReviewResource
    {
        abort_unless($request->user()?->can('update', $orderReview) ?? false, 403);

        $validated = $request->validate([
            'status' => ['sometimes', 'required', 'string', Rule::in(OrderReview::STATUSES)],
            'admin_reply' => ['nullable', 'string', 'max:1000'],
        ]);

        $updates = [];

        if (array_key_exists('status', $validated)) {
            $updates['status'] = $validated['status'];
            if ($validated['status'] === 'Published' && $orderReview->published_at === null) {
                $updates['published_at'] = now();
            }
        }

        if (array_key_exists('admin_reply', $validated)) {
            $reply = trim((string) ($validated['admin_reply'] ?? ''));
            $updates['admin_reply'] = $reply === '' ? null : $reply;
            $updates['replied_at'] = $reply === '' ? null : now();
        }

        if ($updates !== []) {
            $orderReview->fill($updates)->save();
        }

        return new OrderReviewResource($orderReview->refresh()->load(['order', 'items']));
    }
}
