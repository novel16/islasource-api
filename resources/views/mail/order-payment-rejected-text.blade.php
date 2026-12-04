IslaSource Seafoods — Action Needed on Order {{ $order->reference }}

Hi {{ $order->customer_name }},

We reviewed your {{ $walletLabel }} payment receipt for order {{ $order->reference }}, but could not verify it yet:

Admin note: {{ $payment->rejection_reason }}

Your upload form is now unlocked. Open your private order page to upload a clear payment receipt:
{{ $orderUrl }}
