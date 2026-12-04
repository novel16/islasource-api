IslaSource Admin Alert — {{ $order->reference }}

@if($alertType === 'review' && $review)
{{ $order->customer_name }} ({{ $review->masked_author }}) submitted a verified review (Pending approval).
Service: {{ $review->service_rating }} stars | Packing: {{ $review->packing_rating }} stars
Comment: {{ $review->comment }}
@elseif($alertType === 'payment_submitted' && $payment)
{{ $order->customer_name }} uploaded a {{ $walletLabel }} payment receipt for {{ $order->reference }}.
Expected Total: PHP {{ number_format($order->total_centavos / 100, 2) }}
@if($payment->reference_number)Reference #: {{ $payment->reference_number }}@endif
Verify the actual transfer inside your {{ $walletLabel }} app before approving.
@else
{{ $order->customer_name }} confirmed receiving order {{ $order->reference }} ({{ $order->delivery_location }}). Status is now Completed.
@endif

Open in Admin: {{ $adminUrl }}
