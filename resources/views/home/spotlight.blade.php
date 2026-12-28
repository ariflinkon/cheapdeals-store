@use('App\Support\Storefront')
{{-- Bestsellers: one large, the rest beside it --}}
@if ($spotlight->count() > 1)
    <section class="band spot">
        <div class="wrap">
            <div class="sech"><h2>{{ $d['heading'] ?? null ?: __('store.home.spot_title') }}</h2><p>{{ $d['text'] ?? null ?: __('store.home.spot_text') }}</p></div>
            <div class="top3">
                @foreach ($spotlight as $i => $p)
                    <a @class(['t3', 'is-big' => ! $i]) href="{{ $p->url() }}">
                        @include('partials.store.thumb', ['src' => Storefront::image($p, $i ? 480 : 720), 'type' => $p->type, 'w' => $i ? 240 : 560, 'alt' => ''])
                        <span class="t3b">
                            <b>{{ t($p->name) }}</b>
                            @unless ($i)<span class="t3x">{{ Storefront::excerpt($p->short_description, 150) }}</span>@endunless
                            @include('partials.store.price', ['now' => $p->price(), 'was' => $p->isOnSale() ? $p->regular_price : null, 'class' => $i ? '' : 'xl'])
                        </span>
                    </a>
                @endforeach
            </div>
        </div>
    </section>
@endif
