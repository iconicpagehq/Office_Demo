<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subject ?? 'Email' }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background-color:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;">
                    <tr>
                        <td style="padding:28px 28px 20px 28px;font-size:15px;line-height:1.6;color:#1e293b;">
                            {!! $html !!}
                        </td>
                    </tr>
                    @if (!empty($unsubscribeUrl))
                    <tr>
                        <td style="padding:16px 28px 24px 28px;border-top:1px solid #f1f5f9;font-size:12px;line-height:1.5;color:#64748b;text-align:center;">
                            If you no longer wish to receive these emails, you can
                            <a href="{{ $unsubscribeUrl }}" style="color:#002e79;text-decoration:underline;">unsubscribe here</a>.
                        </td>
                    </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
