@use('App\Support\Storefront')
{{-- Real numbers from the shop --}}
<section class="band nums">
    <div class="wrap">
        <h2>{{ $d['heading'] ?? null ?: __('store.home.stats_title') }}</h2>
        <dl>
            @if ($stats['orders'] >= 100)<div><dd>{{ Storefront::num($stats['orders']) }}+</dd><dt>{{ __('store.home.stat_orders') }}</dt></div>@endif
            <div><dd>{{ Storefront::num($stats['products']) }}</dd><dt>{{ __('store.home.stat_products') }}</dt></div>
            <div><dd>{{ Storefront::num($stats['categories']) }}</dd><dt>{{ __('store.home.stat_categories') }}</dt></div>
            <div><dd>{{ bn_digits('24/7') }}</dd><dt>{{ __('store.home.stat_delivery') }}</dt></div>
        </dl>
    </div>
</section>
