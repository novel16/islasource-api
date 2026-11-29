IslaSource Seafoods — Order Update

Hi {{ $order->customer_name }},

Your order {{ $order->reference }} is now {{ $order->status }}.
Delivery location: {{ $order->delivery_location }}
@if($order->status === 'Dispatched')
@if($order->dispatch_mode)
Channel: {{ $order->dispatch_mode }}
@endif
@if($order->dispatch_reference)
Bus Body / Ticket / Waybill #: {{ $order->dispatch_reference }}
@endif
@if($order->dispatch_contact)
Contact #: {{ $order->dispatch_contact }}
@endif
@if($order->dispatch_eta)
Arrival / Pickup Note: {{ $order->dispatch_eta }}
@endif
@endif
@if($order->status === 'Refunded' && $order->refund_reason)
Refund details: {{ $order->refund_reason }}
@endif

View live progress:
{{ $orderUrl }}
