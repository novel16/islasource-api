<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Action Needed: Payment Receipt — {{ $order->reference }}</title>
</head>
<body style="margin:0;padding:24px;background:#f7f5f0;font-family:Arial,Helvetica,sans-serif;color:#1d2b24;line-height:1.5;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e4e8de;border-radius:12px;overflow:hidden;">
        <tr>
            <td style="padding:22px 26px;background:#1e4d40;color:#ffffff;">
                <div style="font-size:11px;letter-spacing:1.4px;text-transform:uppercase;opacity:0.85;">IslaSource Seafoods</div>
                <h1 style="margin:8px 0 0;font-size:20px;font-weight:700;">Payment Receipt Needs Re-upload</h1>
            </td>
        </tr>
        <tr>
            <td style="padding:24px 26px;">
                <p style="margin:0 0 12px;">Hi <strong>{{ $order->customer_name }}</strong>,</p>
                <p style="margin:0 0 14px;">We reviewed your {{ $walletLabel }} payment receipt for order <strong>{{ $order->reference }}</strong>, but we could not verify it yet for the following reason:</p>
                <div style="margin:0 0 18px;padding:14px 16px;background:#fdf4ef;border:1px solid #ecc6b3;border-radius:8px;font-size:14px;color:#7a3318;">
                    <strong>Admin note:</strong> {{ $payment->rejection_reason }}
                </div>
                <p style="margin:0 0 18px;">Your upload form is now unlocked. Please open your order link below to upload a clear screenshot or downloaded receipt so we can start sourcing your seafood right away.</p>
                <p style="margin:0;text-align:center;">
                    <a href="{{ $orderUrl }}" style="display:inline-block;padding:12px 22px;background:#1e4d40;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700;font-size:14px;">
                        Re-upload Payment Receipt
                    </a>
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
