{{-- The price tag, shaped like the logo: old price on the navy half, today's price on the orange half.
     Expects $now (BDT), optional $was (old price, shown only when higher), $class, $live (true when a price tier picker updates it). --}}
@php
    $was ??= null;
    $live ??= false;
    $hasWas = $was !== null && (float) $was > (float) $now;
@endphp
<span class="lkp {{ $class ?? '' }}"><s @if ($live) data-tier-was @endif @if (! $hasWas) hidden @endif>{{ $hasWas ? money($was) : '' }}</s><i>{{ $now > 0 ? __('store.only') : '' }}</i><b @if ($live) data-tier-price @endif>{{ $now > 0 ? money($now) : __('store.free') }}</b></span>
