{{-- Midnight: deep indigo page with the white logo on it, white card, purple edge under the card. --}}
@php($font = \App\Services\Mail\BrandedMail::FONT)
@include('mail.layouts._head', ['bg' => '#00214F'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#00214F">
<tr><td align="center" style="padding:30px 12px 10px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px">
<tr><td align="{{ $align }}" style="padding:0 4px 20px">
<a href="{{ $brand['url'] }}" target="_blank" style="text-decoration:none"><img src="{{ $brand['logo_white'] }}" width="146" height="40" alt="{{ $brand['name'] }}" style="display:block;border:0;width:146px;height:auto;max-height:40px{{ $align === 'center' ? ';margin:0 auto' : '' }}"></a>
</td></tr>
@include('mail.layouts._menu', ['menuColor' => '#DCE7F5'])
<tr><td align="{{ $align }}" style="background:#FFFFFF;border-radius:4px;border-bottom:4px solid #B84300;padding:32px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#00214F;text-align:{{ $align }}">
{!! $body !!}
</td></tr>
<tr><td align="center" style="padding:22px 8px 6px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#B7C8E2">
@include('mail.layouts._footer', ['color' => '#B7C8E2', 'link' => '#FFD0B0', 'strong' => '#FFFFFF'])
</td></tr>
<tr><td align="center" style="padding:4px 8px 26px;font-family:{{ $font }};font-size:11px;line-height:17px;color:#9DB5D8">{{ __('mail.footer.why') }}</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
