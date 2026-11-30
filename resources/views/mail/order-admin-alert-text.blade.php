IslaSource Admin Alert — {{ $order->reference }}

@if($alertType === 'review' && $review)
{{ $order->customer_name }} ({{ $review->masked_author }}) submitted a verified review (Pending approval).
Service: {{ $review->service_rating }} stars | Packing: {{ $review->packing_rating }} stars
Comment: {{ $review->comment }}
@else
{{ $order->customer_name }} confirmed receiving order {{ $order->reference }} ({{ $order->delivery_location }}). Status is now Completed.
@endif

Open in Admin: {{ $adminUrl }}
