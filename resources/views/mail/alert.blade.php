{{-- The rich alert email. Inline styles and a table layout, because mail clients (Outlook above
     all) ignore most CSS. $body is HTML made from the template's Markdown, with raw HTML in the
     template escaped (see App\Actions\Alerts\Messages\MarkdownOutput). --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $subject }}</title>
<style>
  .mm-body h1, .mm-body h2, .mm-body h3 { font-size: 15px; margin: 18px 0 6px; color: #0f172a; }
  .mm-body p { margin: 0 0 10px; }
  .mm-body ul, .mm-body ol { margin: 0 0 10px; padding-left: 20px; }
  .mm-body li { margin: 2px 0; }
  .mm-body li ul, .mm-body li ol { margin: 0; }
  .mm-body a { color: #2563eb; }
  .mm-body code { font-family: Consolas, Menlo, monospace; font-size: 13px; background: #f1f5f9; padding: 1px 4px; border-radius: 3px; }
  .mm-body table { border-collapse: collapse; margin: 0 0 10px; }
  .mm-body th, .mm-body td { border: 1px solid #e2e8f0; padding: 4px 8px; text-align: left; }
</style>
</head>
<body style="margin:0; padding:0; background:#f1f5f9;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;">
  <tr>
    <td align="center" style="padding:24px 12px;">
      <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px; width:100%; background:#ffffff; border:1px solid #e2e8f0; border-radius:8px;">
        <tr>
          <td style="height:4px; background:{{ ($update ?? false) ? '#d97706' : ($recovery ? '#16a34a' : '#dc2626') }}; border-radius:8px 8px 0 0; font-size:0; line-height:0;">&nbsp;</td>
        </tr>
        <tr>
          <td style="padding:18px 24px 4px; font-family:-apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:17px; font-weight:600; color:#0f172a;">
            {{ $subject }}
          </td>
        </tr>
        <tr>
          <td class="mm-body" style="padding:8px 24px 20px; font-family:-apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:14px; line-height:1.5; color:#334155;">
            {!! $body !!}
          </td>
        </tr>
        <tr>
          <td style="padding:12px 24px; border-top:1px solid #e2e8f0; font-family:-apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:12px; color:#64748b;">
            Sent by My Mate · <a href="{{ $alertsUrl }}" style="color:#64748b;">Alerts</a>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>
