{{-- What a buyer gets, and how to pay --}}
<section class="band why">
    <div class="wrap whyg">
        <div class="sech"><h2>{{ $d['heading'] ?? null ?: __('store.home.why_title') }}</h2><p>{{ $d['text'] ?? null ?: __('store.home.why_text') }}</p>
            <a class="btn" href="{{ route('shop') }}">{{ __('store.home.all_products') }}</a></div>
        <dl class="whyl">
            @foreach (__('store.home.why') as $item)
                <div><dt><x-ico n="{{ $item['icon'] }}"/>{{ $item['title'] }}</dt><dd>{{ $item['text'] }}</dd></div>
            @endforeach
        </dl>
    </div>
</section>
