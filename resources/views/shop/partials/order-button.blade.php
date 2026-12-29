{{-- The order button of the sales page, shaped like the logo: price on one half, the action on the other. Uses the product page's variables. --}}
<a class="capb {{ $class ?? '' }}" href="#order">
    <span class="capp">@if ($onSale)<s @if ($tier) data-tier-was @endif>{{ money($regular) }}</s>@endif<b data-tier-price>{{ $isFree ? __('store.free') : money($price) }}</b></span>
    <span class="capo">{{ $cta }}</span>
</a>
