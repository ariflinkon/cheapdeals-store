@use('App\Support\Storefront')
{{-- 1. Hero: the logo's two halves. Navy: what the shop is, with search. Orange: a real product and its price. --}}
<section class="hero" data-hero>
    <div class="wrap hgrid">
        <div class="hsay">
            <h1>{{ $d['heading'] ?? null ?: (t(setting('store.hero_title')) ?: __('store.home.hero_title')) }}</h1>
            <p class="sub">{{ $d['text'] ?? null ?: (t(setting('store.hero_text')) ?: __('store.home.hero_text')) }}</p>
            <form class="hfind" action="{{ route('search') }}" method="get" role="search">
                <input type="search" name="q" placeholder="{{ __('store.search_placeholder') }}" aria-label="{{ __('store.search') }}">
                <button class="btn" type="submit">{{ __('store.search') }}</button>
            </form>
            <ul class="hfacts">
                <li><x-ico n="mail"/>{{ __('store.home.hero_point_email') }}</li>
                <li><x-ico n="inf"/>{{ __('store.home.hero_point_access') }}</li>
                <li><x-ico n="head"/>{{ __('store.home.hero_point_support') }}</li>
            </ul>
        </div>
        @if ($steps)
            <div class="hshow">
                @foreach ($steps as $i => $step)
                    @php($p = $step['product'])
                    <a class="hprod" href="{{ route('product.show', $p['slug']) }}" data-win="{{ $i }}" @if ($i) hidden @endif>
                        @include('partials.store.thumb', ['src' => \App\Support\Thumbnails::url($p['path'], 720), 'type' => $p['type'], 'w' => 480, 'eager' => ! $i, 'alt' => t($p['name'])])
                        <span class="hcap"><b>{{ t($p['name']) }}</b>@include('partials.store.price', ['now' => $p['price'], 'was' => $p['regular'], 'class' => 'on-org'])</span>
                    </a>
                @endforeach
                @if (count($steps) > 1)
                    <div class="hpick" role="tablist">
                        @foreach ($steps as $i => $step)
                            <button type="button" role="tab" data-step="{{ $i }}" aria-selected="{{ $i ? 'false' : 'true' }}" aria-label="{{ t($step['product']['name']) }}" @class(['on' => ! $i])>
                                @include('partials.store.thumb', ['src' => \App\Support\Thumbnails::url($step['product']['path'], 96), 'type' => $step['product']['type'], 'w' => 56])
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
    </div>
</section>

{{-- 2. Categories, straight under the hero --}}
@php($homeCats = Storefront::nav()['categories'])
@if ($homeCats)
    <nav class="hcatbar" aria-label="{{ __('store.categories') }}">
        <div class="wrap">
            @foreach (array_slice($homeCats, 0, 8) as $cat)
                <a href="{{ route('category.show', $cat['slug']) }}"><x-ico n="{{ $cat['icon'] }}"/><span><b>{{ t($cat['name']) }}</b><small>{{ __('store.products_count', ['count' => bn_digits($cat['count'])]) }}</small></span></a>
            @endforeach
        </div>
    </nav>
@endif
