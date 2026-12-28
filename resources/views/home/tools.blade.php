@use('App\Support\Storefront')
{{-- 6. Free tools --}}
<section class="band lav">
    <div class="wrap">
        <div class="sech"><h2>{{ $d['heading'] ?? null ?: __('store.tools.title') }}</h2><p>{{ $d['text'] ?? null ?: __('store.tools.lead') }}</p>
            <a class="btn out" href="{{ route('tools.index') }}">{{ __('store.tools.all') }}</a></div>
        @include('tools.cards')
    </div>
</section>
