{{-- Lavender: soft lavender card on a white page, no borders, logo inside the card. --}}
@php($font = \App\Services\Mail\BrandedMail::FONT)
@include('mail.layouts._head', ['bg' => '#FFFFFF'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#FFFFFF">
<tr><td align="center" style="padding:28px 12px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#F2F6FB;border-radius:4px">
<tr><td align="{{ $align }}" style="padding:28px 32px 6px">
<a href="{{ $brand['url'] }}" target="_blank" style="text-decoration:none"><img src="{{ $brand['logo'] }}" width="140" height="38" alt="{{ $brand['name'] }}" style="display:block;border:0;width:140px;height:auto;max-height:38px{{ $align === 'center' ? ';margin:0 auto' : '' }}"></a>
</td></tr>
@include('mail.layouts._menu', ['menuColor' => '#00214F', 'menuPad' => '14px 32px 0'])
<tr><td style="padding:18px 20px 0">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
<td align="{{ $align }}" style="background:#FFFFFF;border-radius:4px;padding:28px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#00214F;text-align:{{ $align }}">
{!! $body !!}
</td></tr></table>
</td></tr>
<tr><td align="{{ $align }}" style="padding:20px 32px 26px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#4A5A75;text-align:{{ $align }}">
@include('mail.layouts._footer', ['color' => '#4A5A75', 'link' => '#B84300'])
<br><span style="color:#6B7A94;font-size:11px">{{ __('mail.footer.why') }}</span>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
