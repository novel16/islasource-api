<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Admin Order Alert — {{ $order->reference }}</title>
</head>
<body style="margin:0;padding:24px;background:#f7f5f0;font-family:Arial,Helvetica,sans-serif;color:#1d2b24;line-height:1.5;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e4e8de;border-radius:12px;overflow:hidden;">
        <tr>
            <td style="padding:22px 26px;background:#1e4d40;color:#ffffff;">
                <div style="font-size:11px;letter-spacing:1.4px;text-transform:uppercase;opacity:0.85;">IslaSource Workspace Alert</div>
                <h1 style="margin:8px 0 0;font-size:20px;font-weight:700;">
                    @if($alertType === 'review')
                        New Buyer Review Submitted ({{ $order->reference }})
                    @elseif($alertType === 'payment_submitted')
                        Payment Receipt Awaiting Verification ({{ $order->reference }})
                    @else
                        Customer Confirmed Order Received ({{ $order->reference }})
                    @endif
                </h1>
            </td>
        </tr>
        <tr>
            <td style="padding:24px 26px;">
                @if($alertType === 'review' && $review)
                    <p style="margin:0 0 12px;"><strong>{{ $order->customer_name }}</strong> ({{ $review->masked_author }}) submitted a verified review awaiting your approval:</p>
                    <div style="margin:0 0 18px;padding:14px 16px;background:#f3f6f0;border-radius:8px;font-size:13px;">
                        <div><strong>Service:</strong> {{ $review->service_rating }} ★ · <strong>Packing:</strong> {{ $review->packing_rating }} ★</div>
                        <p style="margin:8px 0 0;">"{{ $review->comment }}"</p>
                    </div>
                @elseif($alertType === 'payment_submitted' && $payment)
                    <p style="margin:0 0 12px;"><strong>{{ $order->customer_name }}</strong> uploaded a <strong>{{ $walletLabel }}</strong> payment receipt for order <strong>{{ $order->reference }}</strong>.</p>
                    <div style="margin:0 0 18px;padding:14px 16px;background:#f3f6f0;border-radius:8px;font-size:13px;">
                        <div><strong>Expected Total:</strong> PHP {{ number_format($order->total_centavos / 100, 2) }}</div>
                        <div><strong>Wallet:</strong> {{ $walletLabel }}</div>
                        @if($payment->reference_number)
                            <div><strong>Reference #:</strong> {{ $payment->reference_number }}</div>
                        @endif
                    </div>
                    <p style="margin:0 0 18px;font-size:13px;color:#4f5e56;">Please verify the actual transfer inside your {{ $walletLabel }} app before approving.</p>
                @else
                    <p style="margin:0 0 16px;"><strong>{{ $order->customer_name }}</strong> confirmed receiving and inspecting order <strong>{{ $order->reference }}</strong> ({{ $order->delivery_location }}). The order is now marked <strong>Completed</strong>.</p>
                @endif
                <p style="margin:0;text-align:center;">
                    <a href="{{ $adminUrl }}" style="display:inline-block;padding:12px 22px;background:#1e4d40;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700;font-size:14px;">
                        Open in Admin Workspace
                    </a>
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
