@php
    $nav = \App\Support\Storefront::nav();
    $cats = $nav['categories'];
    $cartCount = app(\App\Services\Checkout\Cart::class)->count();
    $currencies = app(\App\Support\CurrencyManager::class);
    $codes = feature('multi_currency') ? $currencies->activeCodes() : [];
    $customer = auth('web')->user();
    $bestCourse = collect($cats)->flatMap(fn ($c) => $c['products'])->firstWhere('type', 'course');
    $hasBlog = feature('blog') && Route::has('blog.index');
    // Admin "Header main menu": each item is a link, a dropdown, a mega menu of columns or an automatic panel.
    $main = collect(menu('main')['items'])->filter(fn ($item) => match ($item['display']) {
        'categories' => (bool) $cats, 'software' => (bool) $nav['software'], 'deals' => (bool) $nav['sale_count'],
        default => true,
    })->values();
    $hasCols = fn (array $item) => collect($item['children'])->contains(fn ($c) => ! empty($c['children']));
    $support = setting('general.support_email');
    $whatsapp = setting('general.whatsapp');
    ['title' => $headerTitle, 'items' => $headerMenu] = menu('header');
    $mobileMenu = menu('mobile')['items'] ?: $headerMenu;
    // Phone menu: plain links, and menu items with sub-links.
    $menuLinks = $main->reject(fn ($item) => $item['display'] === 'categories')->concat($mobileMenu)->reject(fn ($item) => ! empty($item['children']));
    $menuGroups = $main->where('display', 'links')->concat($mobileMenu)->filter(fn ($item) => ! empty($item['children']))->values();
    $menuUrl = fn (array $item) => $item['url'] ?: match ($item['display'] ?? null) {
        'deals' => route('shop', ['deal' => 1]),
        'software' => route('shop', ['type' => 'software']),
        'help' => feature('knowledge_base') && Route::has('help.index') ? route('help.index') : route('support.create'),
        default => null,
    };
    $otherLocale = collect(config('shebafile.locales'))->except(app()->getLocale());
@endphp
<header @class(['hdr', 'bare' => $bare ?? false, 'sell' => ($bare ?? '') === 'sell']) id="hdr">
    <div class="hin">
        <button type="button" class="mbo m-only" data-mob aria-controls="mob" aria-expanded="false"><x-ico n="grid"/>{{ __('store.menu') }}</button>
        <a class="logo" href="{{ route('home') }}" aria-label="{{ t(setting('general.site_name')) }}">
            <img class="lg-l" src="/brand/cheapdeals-logo.webp" width="770" height="123" alt="Cheap Deals">
            <img class="lg-d" src="/brand/cheapdeals-logo-white.webp" width="736" height="116" alt="Cheap Deals">
        </a>
        <form class="hsr" action="{{ route('search') }}" method="get" role="search">
            <input type="search" name="q" value="{{ request()->routeIs('search') ? request('q') : '' }}" placeholder="{{ __('store.search_placeholder') }}"
                   aria-label="{{ __('store.search') }}" autocomplete="off" data-suggest="{{ route('search.suggest') }}">
            <button type="submit" aria-label="{{ __('store.search') }}"><x-ico n="search"/></button>
            <div class="sug" hidden data-none="{{ __('store.search_none') }}" data-all="{{ __('store.search_all_short') }}"></div>
        </form>

        @if (($bare ?? '') === 'sell')<a class="btn hsell" href="#order">{{ __('store.product.order') }}</a>@endif
        <button type="button" class="ib thm" data-theme-toggle aria-label="{{ __('store.theme.toggle') }}" title="{{ __('store.theme.toggle') }}"><x-ico n="moon" class="t-moon"/><x-ico n="sun" class="t-sun"/></button>
        <a class="ib" href="{{ route('cart') }}" aria-label="{{ __('store.cart') }}"><x-ico n="cart"/><span class="bdg" @if (! $cartCount) hidden @endif>{{ bn_digits($cartCount) }}</span></a>
        {{-- My account: sign-in / sign-up or account links, plus language and currency. --}}
        <div class="dd acc">
            <button type="button" class="btn sm accb" data-dd aria-expanded="false" aria-haspopup="true" aria-label="{{ __('store.account') }}"><x-ico n="user"/><span class="acct">{{ __('store.account') }}</span><x-ico n="down" class="acct"/></button>
            <div class="ddm accm" hidden>
                @if ($customer)
                    <div class="acch"><b>{{ $customer->name }}</b><span>{{ $customer->email }}</span></div>
                    <a href="{{ route('account.dashboard') }}"><span class="al"><x-ico n="user"/>{{ __('store.account') }}</span></a>
                    <a href="{{ route('account.orders') }}"><span class="al"><x-ico n="receipt"/>{{ __('store.footer.orders') }}</span></a>
                    <a href="{{ route('account.downloads') }}"><span class="al"><x-ico n="dl"/>{{ __('store.footer.downloads') }}</span></a>
                    <form method="post" action="{{ route('logout') }}">@csrf<button type="submit"><x-ico n="arrow"/>{{ __('store.logout') }}</button></form>
                @else
                    <a class="btn sm" href="{{ route('login') }}">{{ __('store.login') }}</a>
                    <a class="btn sm out" href="{{ route('register') }}">{{ __('store.register') }}</a>
                @endif
                <div class="accs">{{ __('store.language') }}</div>
                <div class="accp">
                    @foreach (config('shebafile.locales') as $code => $meta)
                        <a href="{{ route('preferences.locale', $code) }}" hreflang="{{ $meta['hreflang'] }}" rel="nofollow" @class(['on' => $code === app()->getLocale()])>{{ $meta['native'] }}</a>
                    @endforeach
                </div>
                @if (count($codes) > 1)
                    <div class="accs">{{ __('store.currency') }}</div>
                    <div class="accp">
                        @foreach ($codes as $code)
                            <a href="{{ route('preferences.currency', $code) }}" rel="nofollow" @class(['on' => $code === current_currency()]) title="{{ t($currencies->get($code)['name']) }}">{{ $currencies->get($code)['symbol'] }} {{ $code }}</a>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
    <div class="hnav">
        <nav class="mnav" aria-label="{{ __('store.menu') }}">
            @foreach ($main as $i => $item)
                @switch($item['display'])
                    @case('categories')
                        <button type="button" data-mega="cat" aria-expanded="false" aria-controls="mega-cat">{{ $item['label'] }}<x-ico n="down"/></button>
                        @break
                    @case('software')
                        <button type="button" data-mega="soft" aria-expanded="false" aria-controls="mega-soft">{{ $item['label'] }}<x-ico n="down"/></button>
                        @break
                    @case('help')
                        <button type="button" data-mega="guide" aria-expanded="false" aria-controls="mega-guide">{{ $item['label'] }}<x-ico n="down"/></button>
                        @break
                    @case('deals')
                        <a href="{{ $item['url'] ?: route('shop', ['deal' => 1]) }}">{{ $item['label'] }}<span class="bdg">{{ bn_digits($nav['sale_count']) }}</span></a>
                        @break
                    @default
                        @if ($item['children'])
                            <button type="button" data-mega="m{{ $i }}" aria-expanded="false" aria-controls="mega-m{{ $i }}">{{ $item['label'] }}<x-ico n="down"/></button>
                        @elseif ($item['url'])
                            <a href="{{ $item['url'] }}" @if ($item['new_tab']) target="_blank" rel="noopener" @endif>{{ $item['label'] }}@if ($item['badge'])<span class="bdg">{{ $item['badge'] }}</span>@endif</a>
                        @endif
                @endswitch
            @endforeach
            {{-- Admin "header" menu. One short link shows inline; anything more is grouped under one dropdown so the row never overflows. --}}
            @php($single = count($headerMenu) === 1 && empty($headerMenu[0]['children']) && mb_strlen($headerMenu[0]['label']) <= 14 ? $headerMenu[0] : null)
            @if ($single && $single['url'])
                <a href="{{ $single['url'] }}" @if ($single['new_tab']) target="_blank" rel="noopener" @endif>{{ $single['label'] }}@if ($single['badge'])<span class="bdg">{{ $single['badge'] }}</span>@endif</a>
            @elseif ($headerMenu)
                <div class="mdd">
                    <button type="button" aria-haspopup="true">{{ $headerTitle ?: __('store.more') }}<x-ico n="down"/></button>
                    <div class="mddm">
                        @foreach ($headerMenu as $item)
                            @if ($item['url'])<a href="{{ $item['url'] }}" @if ($item['new_tab']) target="_blank" rel="noopener" @endif>@if ($item['icon'])<x-ico n="{{ \App\Support\Storefront::heroIcon($item['icon']) }}" class="two"/>@endif{{ $item['label'] }}@if ($item['badge'])<span class="mbdg">{{ $item['badge'] }}</span>@endif</a>
                            @else<span class="mddh">{{ $item['label'] }}</span>@endif
                            @foreach ($item['children'] as $child)
                                @if ($child['url'])<a class="sub" href="{{ $child['url'] }}" @if ($child['new_tab']) target="_blank" rel="noopener" @endif>@if ($child['icon'])<x-ico n="{{ \App\Support\Storefront::heroIcon($child['icon']) }}" class="two"/>@endif{{ $child['label'] }}@if ($child['badge'])<span class="mbdg">{{ $child['badge'] }}</span>@endif</a>@endif
                            @endforeach
                        @endforeach
                    </div>
                </div>
            @endif
        </nav>
    </div>

    {{-- Mega menus --}}
    @if ($main->contains('display', 'categories'))
        <div class="mega" id="mega-cat" hidden>
            <div class="megain m-cat">
                <div class="mlist" role="tablist">
                    @foreach (array_slice($cats, 0, 9) as $i => $cat)
                        <a href="{{ route('category.show', $cat['slug']) }}" data-mcat="{{ $i }}" @class(['on' => $i === 0])>
                            <x-ico n="{{ $cat['icon'] }}" class="two"/>{{ t($cat['name']) }}<small>{{ bn_digits($cat['count']) }}</small></a>
                    @endforeach
                    <a href="{{ route('shop') }}" class="mall">{{ __('store.all_categories') }}<x-ico n="arrow"/></a>
                </div>
                @foreach (array_slice($cats, 0, 9) as $i => $cat)
                    <div class="mpanel" data-mpanel="{{ $i }}" @if ($i) hidden @endif>
                        <div class="mh">{{ __('store.popular_in', ['name' => t($cat['name'])]) }}</div>
                        <div class="mprods">
                            @foreach ($cat['products'] as $p)
                                <a href="{{ route('product.show', $p['slug']) }}">
                                    @include('partials.store.thumb', ['src' => \App\Support\Thumbnails::url($p['path'], 240), 'type' => $p['type'], 'w' => 62])
                                    <span><b>{{ t($p['name']) }}</b><span>{{ $p['price'] > 0 ? money($p['price']) : __('store.free') }}</span></span></a>
                            @endforeach
                        </div>
                        @if ($cat['children'])
                            <div class="mh msub">{{ __('store.subcategories') }}</div>
                            <div class="mchips">
                                @foreach (array_slice($cat['children'], 0, 12) as $child)
                                    <a href="{{ route('category.show', $child['slug']) }}" title="{{ t($child['name']) }}"><x-ico n="right"/><span>{{ t($child['name']) }}</span></a>
                                @endforeach
                            </div>
                        @endif
                        <a class="lk" href="{{ route('category.show', $cat['slug']) }}">{{ __('store.view_category') }}<x-ico n="arrow"/></a>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @foreach ($main as $i => $item)
        @if ($item['display'] === 'links' && $item['children'])
            <div class="mega" id="mega-m{{ $i }}" hidden>
                @if ($hasCols($item))
                    <div class="megain m-cols">
                        @foreach (array_slice($item['children'], 0, 4) as $col)
                            <div class="mcol">
                                <h4>@if ($col['icon'])<x-ico n="{{ \App\Support\Storefront::heroIcon($col['icon']) }}" class="two"/>@endif
                                    @if ($col['url'])<a href="{{ $col['url'] }}" @if ($col['new_tab']) target="_blank" rel="noopener" @endif>{{ $col['label'] }}</a>@else{{ $col['label'] }}@endif</h4>
                                @foreach ($col['children'] as $link)
                                    <a href="{{ $link['url'] }}" @if ($link['new_tab']) target="_blank" rel="noopener" @endif>{{ $link['label'] }}@if ($link['badge'])<span class="mbdg">{{ $link['badge'] }}</span>@endif</a>
                                @endforeach
                            </div>
                        @endforeach
                        @for ($c = min(4, count($item['children'])); $c < 4; $c++)<div></div>@endfor
                @else
                    {{-- Plain sub-links: a grid of icon tiles --}}
                    <div class="megain m-links">
                        <div class="mtiles">
                            @foreach ($item['children'] as $link)
                                @continue(! $link['url'])
                                <a href="{{ $link['url'] }}" @if ($link['new_tab']) target="_blank" rel="noopener" @endif>
                                    <x-ico n="{{ $link['icon'] ? \App\Support\Storefront::heroIcon($link['icon']) : \App\Support\Storefront::iconFor($link['label'].' '.$link['url']) }}" class="two"/>
                                    <span>{{ $link['label'] }}</span>@if ($link['badge'])<span class="mbdg">{{ $link['badge'] }}</span>@endif</a>
                            @endforeach
                        </div>
                @endif
                    @include('partials.store.promo', ['p' => $bestCourse ?? $nav['deal'], 'label' => $bestCourse ? __('store.types.course') : __('store.deal_label')])
                    @if ($item['url'])<div class="mfoot"><span><x-ico n="inf"/>{{ __('store.mega_note') }}</span><a class="lk" href="{{ $item['url'] }}">{{ __('store.view_all') }}<x-ico n="arrow"/></a></div>@endif
                </div>
            </div>
        @endif
    @endforeach

    @if ($main->contains('display', 'software'))
        <div class="mega" id="mega-soft" hidden>
            <div class="megain m-soft">
                @foreach ($nav['software'] as $p)
                    <a class="stile" href="{{ route('product.show', $p['slug']) }}">
                        @include('partials.store.thumb', ['src' => \App\Support\Thumbnails::url($p['path'], 480), 'type' => $p['type'], 'w' => 240, 'ratio' => $p['ratio'] ?? '10:7'])
                        <div><b>{{ t($p['name']) }}</b><span>{{ $p['price'] > 0 ? money($p['price']) : __('store.free') }}</span></div></a>
                @endforeach
                <div class="mfoot"><span><x-ico n="bolt"/>{{ __('store.software_note') }}</span><a class="lk" href="{{ route('shop', ['type' => 'software']) }}">{{ __('store.all_software') }}<x-ico n="arrow"/></a></div>
            </div>
        </div>
    @endif


    @if ($main->contains('display', 'help'))
    <div class="mega" id="mega-guide" hidden>
        <div class="megain m-guide">
            <div>
                <div class="mh">{{ __('store.help') }}</div>
                @foreach ([
                    ['dl', 'account.downloads', 'footer.downloads', 'account.dashboard.downloads'],
                    ['receipt', 'account.orders', 'footer.orders', 'account.dashboard.orders'],
                ] as [$icon, $route, $label])
                    <a class="glink" href="{{ route($route) }}"><x-ico n="{{ $icon }}" class="two"/><span><b>{{ __('store.'.$label) }}</b></span></a>
                @endforeach
            </div>
            <div>
                <div class="mh">{{ __('store.product.faq') }}</div>
                @foreach (__('store.product.faqs') as $faq)
                    <details class="q sm"><summary>{{ $faq['q'] }}<x-ico n="down"/></summary><p>{{ $faq['a'] }}</p></details>
                @endforeach
            </div>
            <div class="sup">
                <b>{{ __('store.footer.contact') }}</b>
                @if (feature('knowledge_base') && Route::has('help.index'))<a class="lk" href="{{ route('help.index') }}"><x-ico n="book"/>{{ __('content.help.title') }}</a>@endif
                @if (Route::has('support.create'))<a class="lk" href="{{ route('support.create') }}"><x-ico n="chat"/>{{ __('content.help.contact') }}</a>@endif
                @if ($support)<a class="lk" href="mailto:{{ $support }}"><x-ico n="mail"/>{{ $support }}</a>@endif
                @if ($whatsapp)<a class="lk" href="https://wa.me/{{ preg_replace('/\D+/', '', $whatsapp) }}" rel="noopener" target="_blank"><x-ico n="wa"/>{{ bn_digits($whatsapp) }}</a>@endif
                <div class="supc">
                    <span class="supi"><x-ico n="head" class="two"/></span>
                    <span><b>{{ __('store.support_card.title') }}</b><small>{{ __('store.support_card.hours') }}</small></span>
                </div>
            </div>
        </div>
    </div>
    @endif
</header>

{{-- Mobile drawer --}}
{{-- Phone menu: a full-screen shop browser that rises from the bottom. Categories stand on the left, their products open on the right,
     the plain links of the admin menus run across the top and the account tools sit at thumb height. --}}
<div class="mob" id="mob" role="dialog" aria-modal="true" aria-label="{{ __('store.menu') }}" hidden>
    <div class="mbt">
        <form class="msr" action="{{ route('search') }}" method="get" role="search"><x-ico n="search"/><input type="search" name="q" placeholder="{{ __('store.search_placeholder') }}" aria-label="{{ __('store.search') }}"></form>
        <button type="button" class="mbx" data-mob-close aria-label="{{ __('store.close') }}"><x-ico n="x"/></button>
    </div>
    <nav class="mbl" aria-label="{{ __('store.menu') }}">
        <a href="{{ route('shop') }}">{{ __('store.shop.title') }}</a>
        @foreach ($menuLinks as $item)
            @if ($url = $menuUrl($item))<a href="{{ $url }}" @if ($item['new_tab'] ?? false) target="_blank" rel="noopener" @endif>{{ $item['label'] }}@if ($item['badge'] ?? null)<small>{{ $item['badge'] }}</small>@endif</a>@endif
        @endforeach
    </nav>
    <div class="mbg">
        <div class="mbr" role="tablist" aria-orientation="vertical" aria-label="{{ __('store.categories') }}">
            @foreach ($cats as $i => $cat)
                <button type="button" role="tab" id="mbt{{ $i }}" aria-controls="mbp{{ $i }}" aria-selected="{{ $i ? 'false' : 'true' }}" data-mtab><x-ico n="{{ $cat['icon'] }}"/>{{ t($cat['name']) }}</button>
            @endforeach
            @foreach ($menuGroups as $g => $item)
                <button type="button" role="tab" id="mbtg{{ $g }}" aria-controls="mbpg{{ $g }}" aria-selected="{{ $cats || $g ? 'false' : 'true' }}" data-mtab><x-ico n="{{ ! empty($item['icon']) ? \App\Support\Storefront::heroIcon($item['icon']) : 'list' }}"/>{{ $item['label'] }}</button>
            @endforeach
        </div>
        <div class="mbps">
            @foreach ($cats as $i => $cat)
                <div class="mbp" role="tabpanel" id="mbp{{ $i }}" aria-labelledby="mbt{{ $i }}" @if ($i) hidden @endif>
                    @foreach ($cat['products'] as $p)
                        <a class="mbi" href="{{ route('product.show', $p['slug']) }}">
                            @include('partials.store.thumb', ['src' => \App\Support\Thumbnails::url($p['path'], 240), 'type' => $p['type'], 'w' => 72])
                            <span><b>{{ t($p['name']) }}</b><i>{{ $p['price'] > 0 ? money($p['price']) : __('store.free') }}</i></span></a>
                    @endforeach
                    @foreach ($cat['children'] as $child)<a class="mbs" href="{{ route('category.show', $child['slug']) }}">{{ t($child['name']) }}</a>@endforeach
                    <a class="btn out sm" href="{{ route('category.show', $cat['slug']) }}">{{ __('store.view_all') }} ({{ bn_digits($cat['count']) }})</a>
                </div>
            @endforeach
            @foreach ($menuGroups as $g => $item)
                <div class="mbp" role="tabpanel" id="mbpg{{ $g }}" aria-labelledby="mbtg{{ $g }}" @if ($cats || $g) hidden @endif>
                    @foreach ($item['children'] as $child)
                        @if ($child['url'])<a class="mbs" href="{{ $child['url'] }}" @if ($child['new_tab']) target="_blank" rel="noopener" @endif>{{ $child['label'] }}</a>@elseif ($child['children'])<b class="mbh">{{ $child['label'] }}</b>@endif
                        @foreach ($child['children'] ?? [] as $link)<a class="mbs" href="{{ $link['url'] }}">{{ $link['label'] }}</a>@endforeach
                    @endforeach
                    @if ($item['url'])<a class="btn out sm" href="{{ $item['url'] }}">{{ __('store.view_all') }}</a>@endif
                </div>
            @endforeach
        </div>
    </div>
    <div class="mbd">
        <a href="{{ route('home') }}"><x-ico n="home"/>{{ __('store.shop.home') }}</a>
        <a href="{{ route('account.downloads') }}"><x-ico n="dl"/>{{ __('store.footer.downloads') }}</a>
        @foreach ($otherLocale as $code => $meta)
            <a href="{{ route('preferences.locale', $code) }}" hreflang="{{ $meta['hreflang'] }}" rel="nofollow"><x-ico n="globe"/>{{ $meta['native'] }}</a>
        @endforeach
        <button type="button" data-theme-toggle><x-ico n="moon" class="t-moon"/><x-ico n="sun" class="t-sun"/><span class="t-moon">{{ __('store.theme.dark_short') }}</span><span class="t-sun">{{ __('store.theme.light_short') }}</span></button>
    </div>
</div>
