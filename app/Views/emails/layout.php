<!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title><?= e($subject) ?></title></head>
<body style="margin:0;background:#f4f5f9;font-family:Arial,Helvetica,sans-serif;color:#1e293b">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f9;padding:24px 12px">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e6e8ef">
<tr><td style="padding:18px 24px;border-bottom:1px solid #eef0f5;font-weight:bold;font-size:16px"><?= e($brand) ?></td></tr>
<tr><td style="padding:24px;font-size:14px;line-height:1.6"><?= $body /* trusted HTML assembled by the app with escaped values */ ?></td></tr>
<tr><td style="padding:14px 24px;background:#f9fafb;color:#94a3b8;font-size:12px">Sent by <?= e($brand) ?></td></tr>
</table>
</td></tr></table>
</body></html>
