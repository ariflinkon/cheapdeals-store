{{-- Classic: logo above a white card with a purple top edge, footer centred below. $body, $preheader, $title, $brand. --}}
@php($font = \App\Services\Mail\BrandedMail::FONT)
@include('mail.layouts._head', ['bg' => '#F2F6FB'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F2F6FB">
<tr><td align="center" style="padding:28px 12px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px">
<tr><td style="padding:0 4px 16px" align="{{ $align }}">
<a href="{{ $brand['url'] }}" target="_blank" style="text-decoration:none"><img src="{{ $brand['logo'] }}" width="150" height="42" alt="{{ $brand['name'] }}" style="display:block;border:0;width:150px;height:auto;max-height:42px{{ $align === 'center' ? ';margin:0 auto' : '' }}"></a>
</td></tr>
@include('mail.layouts._menu', ['menuColor' => '#00214F'])
<tr><td align="{{ $align }}" style="background:#FFFFFF;border:1px solid #D3DEEC;border-top:3px solid #B84300;border-radius:4px;padding:30px 32px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#00214F;text-align:{{ $align }}">
{!! $body !!}
</td></tr>
<tr><td style="padding:20px 8px 6px;font-family:{{ $font }};font-size:12px;line-height:19px;color:#4A5A75" align="center">
@include('mail.layouts._footer', ['color' => '#4A5A75', 'link' => '#B84300'])
</td></tr>
<tr><td style="padding:4px 8px 24px;font-family:{{ $font }};font-size:11px;line-height:17px;color:#6B7A94" align="center">{{ __('mail.footer.why') }}</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
