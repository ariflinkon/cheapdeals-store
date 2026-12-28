{{-- Colored: royal purple page, white card with the logo on top, light footer on the colour. --}}
@php($font = \App\Services\Mail\BrandedMail::FONT)
@include('mail.layouts._head', ['bg' => '#B84300'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#B84300">
<tr><td align="center" style="padding:32px 12px 10px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#FFFFFF;border-radius:4px">
<tr><td align="{{ $align }}" style="padding:24px 32px 20px;border-bottom:1px solid #FFEEE3">
<a href="{{ $brand['url'] }}" target="_blank" style="text-decoration:none"><img src="{{ $brand['logo'] }}" width="146" height="40" alt="{{ $brand['name'] }}" style="display:block;border:0;width:146px;height:auto;max-height:40px{{ $align === 'center' ? ';margin:0 auto' : '' }}"></a>
</td></tr>
@include('mail.layouts._menu', ['menuColor' => '#00214F', 'menuPad' => '12px 32px;border-bottom:1px solid #FFEEE3'])
<tr><td align="{{ $align }}" style="padding:30px 32px 32px;border-bottom:4px solid #00214F;border-radius:0 0 4px 4px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#00214F;text-align:{{ $align }}">
{!! $body !!}
</td></tr>
</table>
</td></tr>
<tr><td align="center" style="padding:22px 20px 6px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#FFEEE3">
@include('mail.layouts._footer', ['color' => '#FFEEE3', 'link' => '#FFFFFF', 'strong' => '#FFFFFF'])
</td></tr>
<tr><td align="center" style="padding:4px 20px 28px;font-family:{{ $font }};font-size:11px;line-height:17px;color:#FFD0B0">{{ __('mail.footer.why') }}</td></tr>
</table>
</body>
</html>
