{{-- Receipt: narrow centred slip, logo centred inside, dashed edges, compact footer. --}}
@php($font = \App\Services\Mail\BrandedMail::FONT)
@include('mail.layouts._head', ['bg' => '#FFEEE3'])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#FFEEE3">
<tr><td align="center" style="padding:32px 12px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:520px;background:#FFFFFF;border-radius:4px">
<tr><td align="center" style="padding:26px 28px 20px;border-bottom:2px dashed #D3DEEC">
<a href="{{ $brand['url'] }}" target="_blank" style="text-decoration:none"><img src="{{ $brand['logo'] }}" width="136" height="38" alt="{{ $brand['name'] }}" style="display:block;border:0;width:136px;height:auto;max-height:38px;margin:0 auto"></a>
@if ($menu)<p style="margin:12px 0 0;font-family:{{ $font }};font-size:13px;font-weight:600">@foreach ($brand['menu'] as $label => $url)@if (! $loop->first)<span style="color:#6B7A94">&nbsp;·&nbsp;</span>@endif<a href="{{ $url }}" style="color:#00214F;text-decoration:none">{{ $label }}</a>@endforeach</p>@endif
</td></tr>
<tr><td align="{{ $align }}" style="padding:26px 28px;font-family:{{ $font }};font-size:15px;line-height:24px;color:#00214F;text-align:{{ $align }}">
{!! $body !!}
</td></tr>
<tr><td align="center" style="padding:18px 28px 22px;border-top:2px dashed #D3DEEC;font-family:{{ $font }};font-size:12px;line-height:19px;color:#4A5A75">
@include('mail.layouts._footer', ['color' => '#4A5A75', 'link' => '#B84300'])
</td></tr>
</table>
<p style="margin:14px 0 0;font-family:{{ $font }};font-size:11px;line-height:17px;color:#5B6A84">{{ __('mail.footer.why') }}</p>
</td></tr>
</table>
</body>
</html>
