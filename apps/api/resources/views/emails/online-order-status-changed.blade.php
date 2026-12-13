<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mise à jour de votre commande</title>
</head>
<body style="margin:0;background:#f4f7f2;color:#233329;font-family:Arial,sans-serif">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:28px 12px">
    <tr><td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#fff;border:1px solid #e4ebe1;border-radius:16px;overflow:hidden">
            <tr><td style="padding:24px 28px;background:#20583a;color:#fff">
                <strong style="font-size:20px">marchéconnect</strong>
                <p style="margin:8px 0 0;color:#e5f1e2;font-size:13px">Le suivi de votre commande évolue</p>
            </td></tr>
            <tr><td style="padding:28px">
                <p style="margin:0 0 8px;color:#667568;font-size:13px">Bonjour {{ $customerName }},</p>
                <h1 style="margin:0 0 12px;font-size:22px">{{ $eventTitle }}</h1>
                <p style="margin:0 0 18px;line-height:1.6">{{ $eventDescription }}</p>
                <div style="padding:16px;border:1px solid #e4ebe1;border-radius:12px;background:#f8faf6">
                    <p style="margin:0 0 8px;font-size:12px;color:#667568">COMMANDE #{{ strtoupper(substr($orderReference, -8)) }}</p>
                    <strong style="font-size:16px">{{ $statusLabel }}</strong>
                    <p style="margin:8px 0 0;font-size:13px">{{ number_format($total, 2, ',', ' ') }} {{ strtoupper($currency) }}</p>
                </div>
                <p style="margin:24px 0">
                    <a href="{{ $trackingUrl }}" style="display:inline-block;padding:13px 18px;border-radius:9px;background:#20583a;color:#fff;text-decoration:none;font-weight:bold">Suivre ma commande</a>
                </p>
                <p style="margin:0;color:#778477;font-size:11px;line-height:1.6">Ce lien de suivi est personnel et temporaire. Ne le partagez pas.</p>
            </td></tr>
        </table>
        <p style="max-width:560px;color:#879286;font-size:11px;line-height:1.5">Marché Connect · Le commerce local en mouvement</p>
    </td></tr>
</table>
</body>
</html>
