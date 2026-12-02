<?php

namespace App\Http\Controllers\Api\V1\Admin\Reports;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalesReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()?->can('viewAny', Order::class) ?? false, 403);

        $rules = [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
        if (is_string($request->query('from')) && $request->query('from') !== '') {
            $rules['to'][] = 'after_or_equal:from';
        }
        $validated = validator($request->only(['from', 'to']), $rules)->validate();

        $startUtc = ! empty($validated['from'])
            ? Carbon::createFromFormat('Y-m-d', $validated['from'], 'Asia/Manila')->startOfDay()->utc()
            : null;
        $endUtc = ! empty($validated['to'])
            ? Carbon::createFromFormat('Y-m-d', $validated['to'], 'Asia/Manila')->endOfDay()->utc()
            : null;

        $baseQuery = Order::query()
            ->where('orders.payment_status', 'Paid')
            ->where('orders.status', '!=', 'Cancelled');

        if ($startUtc !== null) {
            $baseQuery->where(function (Builder $q) use ($startUtc): void {
                $q->where('orders.paid_at', '>=', $startUtc)
                    ->orWhere(fn (Builder $sub): Builder => $sub->whereNull('orders.paid_at')->where('orders.created_at', '>=', $startUtc));
            });
        }

        if ($endUtc !== null) {
            $baseQuery->where(function (Builder $q) use ($endUtc): void {
                $q->where('orders.paid_at', '<=', $endUtc)
                    ->orWhere(fn (Builder $sub): Builder => $sub->whereNull('orders.paid_at')->where('orders.created_at', '<=', $endUtc));
            });
        }

        $summaryRow = (clone $baseQuery)
            ->join('quotations', 'quotations.id', '=', 'orders.quotation_id')
            ->selectRaw("
                COUNT(*) as paid_orders_count,
                SUM(CASE WHEN orders.status = 'Completed' THEN 1 ELSE 0 END) as completed_orders_count,
                COALESCE(SUM(orders.total_centavos), 0) as gross_sales_centavos,
                COALESCE(SUM(quotations.seafood_cost_centavos), 0) as seafood_cost_centavos,
                COALESCE(SUM(quotations.handling_centavos), 0) as handling_centavos,
                COALESCE(SUM(orders.delivery_centavos), 0) as delivery_centavos,
                COALESCE(SUM(quotations.markup_centavos), 0) as net_profit_centavos
            ")
            ->first();

        $topProducts = (clone $baseQuery)
            ->join('quotations', 'quotations.id', '=', 'orders.quotation_id')
            ->join('quotation_items', 'quotation_items.quotation_id', '=', 'quotations.id')
            ->where('quotation_items.is_available', true)
            ->selectRaw('
                MIN(quotation_items.product_name) as product_name,
                quotation_items.unit as unit,
                COUNT(*) as orders_count,
                COALESCE(SUM(quotation_items.quantity), 0) as total_quantity,
                COALESCE(SUM(quotation_items.line_selling_centavos), 0) as sales_centavos
            ')
            ->groupByRaw('LOWER(quotation_items.product_name), quotation_items.unit')
            ->orderByDesc('sales_centavos')
            ->limit(10)
            ->get()
            ->map(static function (object $row): array {
                $qty = rtrim(rtrim(number_format((float) $row->total_quantity, 3, '.', ''), '0'), '.');

                return [
                    'product_name' => (string) $row->product_name,
                    'unit' => (string) $row->unit,
                    'orders_count' => (int) $row->orders_count,
                    'quantity' => $qty === '' ? '0' : $qty,
                    'sales_centavos' => (int) $row->sales_centavos,
                ];
            })
            ->values()
            ->all();

        $orderRows = (clone $baseQuery)
            ->with('quotation')
            ->orderByDesc('orders.paid_at')
            ->orderByDesc('orders.id')
            ->limit(100)
            ->get()
            ->filter(static fn (Order $order): bool => $order->quotation !== null)
            ->map(static function (Order $order): array {
                $quotation = $order->quotation;

                return [
                    'id' => (int) $order->id,
                    'reference' => $order->reference,
                    'quotation_reference' => $quotation->reference,
                    'customer_name' => $order->customer_name,
                    'location' => $order->delivery_location,
                    'status' => $order->status,
                    'paid_at' => ($order->paid_at ?? $order->created_at)?->toISOString(),
                    'seafood_cost_centavos' => (int) $quotation->seafood_cost_centavos,
                    'handling_centavos' => (int) $quotation->handling_centavos,
                    'delivery_centavos' => (int) $order->delivery_centavos,
                    'markup_percent' => (string) $quotation->markup_percent,
                    'net_profit_centavos' => (int) $quotation->markup_centavos,
                    'gross_sales_centavos' => (int) $order->total_centavos,
                ];
            })
            ->values()
            ->all();

        $refundQuery = Order::query()->where('payment_status', 'Refunded');
        if ($startUtc !== null) {
            $refundQuery->where('refunded_at', '>=', $startUtc);
        }
        if ($endUtc !== null) {
            $refundQuery->where('refunded_at', '<=', $endUtc);
        }
        $refundSummary = $refundQuery
            ->selectRaw('COUNT(*) as refunded_orders_count, COALESCE(SUM(paid_centavos), 0) as refunded_centavos')
            ->first();

        return response()->json([
            'data' => [
                'summary' => [
                    'paid_orders_count' => (int) ($summaryRow?->paid_orders_count ?? 0),
                    'completed_orders_count' => (int) ($summaryRow?->completed_orders_count ?? 0),
                    'gross_sales_centavos' => (int) ($summaryRow?->gross_sales_centavos ?? 0),
                    'seafood_cost_centavos' => (int) ($summaryRow?->seafood_cost_centavos ?? 0),
                    'handling_centavos' => (int) ($summaryRow?->handling_centavos ?? 0),
                    'delivery_centavos' => (int) ($summaryRow?->delivery_centavos ?? 0),
                    'net_profit_centavos' => (int) ($summaryRow?->net_profit_centavos ?? 0),
                    'refunded_orders_count' => (int) ($refundSummary?->refunded_orders_count ?? 0),
                    'refunded_centavos' => (int) ($refundSummary?->refunded_centavos ?? 0),
                ],
                'top_products' => $topProducts,
                'orders' => $orderRows,
            ],
        ]);
    }
}
