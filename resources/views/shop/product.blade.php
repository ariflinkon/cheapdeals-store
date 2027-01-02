{{--
    Product page (ProductController::show): one sales page, top to bottom. Headline, what you get, the page sections built in the
    admin, order form, proof, questions, last call. The site's own menu and footer stay; no breadcrumb, cart button, wishlist or related grid.
--}}
@extends('layouts.app')

@use('App\Support\Storefront')
@php
    $p = $product;
    $name = t($p->name);
    $price = $p->price();
    // Price tiers (license / version): the default tier is shown first; the picker swaps prices in place.
    $tiers = $p->variants->where('is_active', true)->values();
    $tier = $tiers->isNotEmpty() ? $p->defaultVariant() : null;
    $regular = $tier ? (float) $tier->regular_price : (float) $p->regular_price;
    $price = $tier ? $tier->price() : $price;
    $isFree = $price <= 0;
    $onSale = $tier ? $price < $regular : $p->isOnSale();
    $fmt = Storefront::moneyFormat();
    $saleEnds = $onSale && $p->sale_ends_at?->isFuture() && now()->diffInDays($p->sale_ends_at) < 30 ? $p->sale_ends_at : null;
    $preorder = $p->is_preorder && $p->available_at?->isFuture() ? $p->available_at : null;
    $isCourse = $p->isCourse();
    // Phase 14: "coming soon" products cannot be bought yet; pre-orders can. Both may collect a waitlist.
    $comingSoon = ! $p->isPurchasable();
    $waitlist = $p->acceptsWaitlist();
    $launch = $comingSoon && $p->published_at?->isFuture() ? $p->published_at : null;
    $passItems = $p->type === 'membership' && feature('membership') ? $p->membershipProducts()->take(12) : collect();
    $access = $p->access_type === 'limited' && $p->access_days ? __('store.product.days', ['count' => bn_digits($p->access_days)]) : __('store.product.lifetime');
    $files = $p->activeFiles;
    $together ??= collect();
    // Version history: each file row is a version; its changelog is {bn, en} text or a list of lines.
    $changes = $files->filter(fn ($f) => filled($f->changelog))->sortByDesc(fn ($f) => $f->released_at ?? $f->updated_at)->map(function ($f) {
        $log = $f->changelog;
        $lines = is_array($log) && array_is_list($log)
            ? array_map(fn ($l) => is_array($l) ? t($l['text'] ?? $l['notes'] ?? $l) : (string) $l, $log)
            : preg_split('/\R+/', trim(t($log)));
        return ['version' => $f->version, 'name' => $f->name, 'date' => $f->released_at, 'lines' => array_values(array_filter(array_map('trim', $lines)))];
    })->filter(fn ($c) => $c['lines'])->values();
    $sample = $p->sample_file ? \App\Models\Product::imageUrl($p->sample_file) : null;
    $userEmail = $user?->email;
    $bn = app()->getLocale() === 'bn';
    $date = fn ($d) => $bn ? bn_digits($d->locale('bn')->translatedFormat('j F Y')) : $d->format('j M Y');

    $includes = array_values(array_filter([
        $files->count() ? ['dl', __('store.product.files', ['count' => bn_digits($files->count())])] : null,
        ['inf', $p->access_type === 'limited' && $p->access_days ? __('store.product.includes.limited', ['days' => bn_digits($p->access_days)]) : __('store.product.includes.access')],
        ['mail', __('store.product.includes.email')],
    ]));

    // Ads open the page with their own headline: ?h=name or utm_content=name (Product::hook).
    $hook = $p->hook(request('h')) ?? $p->hook(request('utm_content'));
    // The bold line of the short description is the headline, its list is the promise beside the picture.
    $pitch = \App\Support\SalesPitch::parse(t($p->short_description));
    $headline = $hook[0] ?? ($pitch['headline'] ?: $name);
    $lead = $hook[1] ?? $pitch['lead'];
    // Questions belong after the order form; everything else leads up to it.
    [$faqBlocks, $sections] = collect($blocks)->partition(fn ($b) => $b['type'] === 'faq');
    $sections = $sections->values();
    // The order button comes back after the second section and after the last one.
    $callAfter = array_unique([min(1, $sections->count() - 1), $sections->count() - 1]);
    // Sections shown only when there is something in them.
    $has = [
        'bundle' => $p->type === 'bundle' && $p->bundleProducts->isNotEmpty(),
        'pass' => $passItems->isNotEmpty(),
        'preview' => $video || $gallery->isNotEmpty() || $sample,
        'faq' => $faqBlocks->isEmpty(),
    ];
    $cta = $isFree ? __('store.product.get_free') : __('store.product.order_now');
    // Ratings imported from the old shop have a count but no review rows; bars and paging use the real rows.
    $reviewTotal = array_sum($distribution);
@endphp

@section('title', t($p->seo['title'] ?? null) ?: $name)
@section('description', t($p->seo['description'] ?? null) ?: Storefront::excerpt($p->short_description, 200))
@section('og_type', 'product')
@if ($image)@section('og_image', $image)@endif
@if ($p->visibility === 'hidden' || ($p->seo['noindex'] ?? false))@section('noindex', '1')@endif

@push('head')
<script type="application/ld+json">{!! json_encode(array_filter([
    '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $name, 'image' => $image,
    'description' => Storefront::excerpt($p->short_description, 300) ?: null, 'sku' => $p->sku ?: (string) $p->id,
    'brand' => ['@type' => 'Brand', 'name' => 'Cheap Deals'],
    'offers' => ['@type' => 'Offer', 'url' => $p->url(), 'priceCurrency' => 'BDT', 'price' => number_format($price, 2, '.', ''),
        'availability' => $preorder ? 'https://schema.org/PreOrder' : 'https://schema.org/InStock'],
    'aggregateRating' => $showReviews && $p->rating_count ? ['@type' => 'AggregateRating', 'ratingValue' => (float) $p->rating_avg, 'reviewCount' => $p->rating_count] : null,
]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endpush

@section('body_class', 'sell')

@section('content')
<section class="sph">
    <div class="wrap">
        <h1>{{ $headline }}</h1>
        @if ($lead !== '')<p class="splead">{{ $lead }}</p>@endif
        <div class="offa">
            @if (! $comingSoon)
                @include('shop.partials.order-button', ['class' => 'lt'])
            @else
                <p class="offs"><x-ico n="clock"/>{{ $launch ? __('store.product.launch_on', ['date' => $date($launch)]) : __('store.product.coming_soon') }}</p>
                @if ($waitlist)<a class="btn xl" href="#order"><x-ico n="bell"/>{{ __('store.product.notify_me') }}</a>@endif
            @endif
        </div>
    </div>
</section>

<section class="stage">
    <div class="wrap">
        <div class="stp">
            @include('partials.store.thumb', ['src' => $image, 'type' => $p->type, 'w' => 720, 'eager' => true, 'alt' => $name, 'ratio' => $p->imageRatio()])
        </div>
        <div class="stb">
            @if ($headline !== $name)<h2>{{ $name }}</h2>@endif
            @if ($pitch['points'])<ul class="ticks">@foreach ($pitch['points'] as $point)<li>{{ $point }}</li>@endforeach</ul>
            @elseif ($pitch['rest'] !== '')<div class="prose">{!! $pitch['rest'] !!}</div>@endif
            @if (($showReviews && $p->rating_count) || ($p->sales_count >= 10 && $p->shouldShowSalesCount()))
                <div class="offm">
                    @if ($showReviews && $p->rating_count)
                        <a href="#reviews">@include('partials.store.stars', ['rating' => $p->rating_avg])<b>{{ bn_digits(number_format($p->rating_avg, 1)) }}</b> ({{ __('store.product.reviews_count', ['count' => bn_digits($p->rating_count)]) }})</a>
                    @endif
                    @if ($p->sales_count >= 10 && $p->shouldShowSalesCount())
                        <span><x-ico n="users"/>{{ __($isCourse ? 'store.product.students' : 'store.product.buyers', ['count' => Storefront::num($p->sales_count)]) }}</span>
                    @endif
                </div>
            @endif
            @if ($p->live_preview_url || $video || $gallery->isNotEmpty())
                <a class="lk" href="{{ $p->live_preview_url ?: '#preview' }}" @if ($p->live_preview_url) target="_blank" rel="noopener nofollow" @endif><x-ico n="{{ $video ? 'play' : 'eye' }}"/>{{ $p->live_preview_url ? __('store.product.live_preview') : __('store.product.preview') }}</a>
            @endif
        </div>
    </div>
</section>

{{-- Sections built in the admin (Products → Page sections), full width. The look follows what the section holds. --}}
@if ($sections->isNotEmpty())
    <div class="pland" id="details">
        @php($tone = 0)
        @foreach ($sections as $i => $b)
            <div @class(['sx', \App\Support\SalesPitch::look($b), 'alt' => $b['type'] !== 'stats' && $tone++ % 2])>
                @includeIf('blocks.'.$b['type'], ['block' => $b['data'], 'id' => $b['id'], 'context' => $p])
                @if (in_array($i, $callAfter, true) && ! $comingSoon && $b['type'] !== 'stats')
                    <div class="callrow">@include('shop.partials.order-button')</div>
                @endif
            </div>
        @endforeach
    </div>
@endif

<div class="band pbody">
    <div class="wrap">
            @if ($description !== '')
                <section @if ($sections->isEmpty()) id="details" @endif>
                    <h2>{{ __('store.product.details') }}</h2>
                    <div @class(['prose' => ! ($p->meta['description_is_html'] ?? false), 'dhtml' => $p->meta['description_is_html'] ?? false])>{!! $description !!}</div>
                </section>
            @endif

            @if ($has['bundle'])
                <section id="bundle">
                    <h2>{{ __('store.product.bundle') }}</h2>
                    @php($worth = $p->bundleProducts->sum(fn ($b) => $b->price()))
                    @if ($worth > $price)<p class="muted">{{ __('store.product.bundle_worth', ['amount' => money($worth)]) }}</p>@endif
                    <div class="blist">
                        @foreach ($p->bundleProducts as $item)
                            <a class="li" href="{{ $item->url() }}">
                                @include('partials.store.thumb', ['src' => Storefront::image($item, 96), 'type' => $item->type, 'w' => 56])
                                <span><b>{{ t($item->name) }}</b><small>{{ Storefront::typeLabel($item) }}</small></span>
                                <s class="num">{{ money($item->price()) }}</s>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($has['pass'])
                <section id="pass">
                    <h2>{{ __('store.product.pass_includes') }}</h2>
                    <p class="muted">{{ __('store.product.pass_note') }}</p>
                    <div class="blist">
                        @foreach ($passItems as $item)
                            <a class="li" href="{{ $item->url() }}">
                                @include('partials.store.thumb', ['src' => Storefront::image($item, 96), 'type' => $item->type, 'w' => 56])
                                <span><b>{{ t($item->name) }}</b><small>{{ Storefront::typeLabel($item) }}</small></span>
                                <s class="num">{{ money($item->price()) }}</s>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif


            @if ($has['preview'])
                <section id="preview">
                    <h2>{{ __('store.product.gallery') }}</h2>
                    @if ($video)
                        @if ($video['embed'])
                            <div class="vid">
                                <button type="button" data-embed="{{ $video['embed'] }}" aria-label="{{ __('store.product.play_video') }}" @if ($video['poster']) style="background-image:url('{{ $video['poster'] }}')" @endif>
                                    <span><x-ico n="play"/></span>
                                </button>
                            </div>
                        @else
                            <a class="btn out" href="{{ $video['url'] }}" target="_blank" rel="noopener"><x-ico n="play"/>{{ __('store.product.watch_video') }}</a>
                        @endif
                    @endif
                    @if ($gallery->isNotEmpty())
                        <div class="pgal">
                            @foreach ($gallery as $img)
                                <a href="{{ $img['full'] }}" target="_blank" rel="noopener"><img src="{{ $img['thumb'] }}" alt="{{ $name }}" width="240" height="180" loading="lazy" decoding="async"></a>
                            @endforeach
                        </div>
                    @endif
                    @if ($sample)
                        <div class="row mt-s">
                            @if ($sample)<a class="btn out sm" href="{{ $sample }}" target="_blank" rel="noopener"><x-ico n="pdf"/>{{ __('store.product.sample') }}</a>@endif
                        </div>
                    @endif
                </section>
            @endif

            {{-- Inline checkout: this product only, same rules as the checkout page --}}
            @if ($comingSoon)
            <section id="order" class="wl">
                <div class="wlbox">
                    <span class="wlic"><x-ico n="bell" class="two"/></span>
                    <div>
                        <h2>{{ __('store.product.notify_title') }}</h2>
                        <p class="muted">{{ $launch ? __('store.product.launch_on', ['date' => $date($launch)]) : __('store.product.notify_text') }}</p>
                    </div>
                </div>
                @if ($waitlist)
                    @include('partials.store.waitlist-form', ['big' => true])
                @else
                    <p class="muted">{{ __('store.product.notify_closed') }}</p>
                @endif
            </section>
            @else
            <section id="order">
                @php($lay = \App\Support\CheckoutLayout::for($p))
                @php($blk = fn (string $b) => '--od:'.$lay['od'][$b].';--om:'.$lay['om'][$b])
                <div class="ordh">
                    <h2>{{ $isFree ? __('store.product.get_free') : __('store.product.order_now') }}</h2>
                    <p>{{ __('store.product.order_text') }}</p>
                    @if ($onSale && ! $tier)<p class="sv">{{ __('store.product.save', ['percent' => bn_digits($p->discountPercent()), 'amount' => money($regular - $price)]) }}</p>@endif
                @if ($saleEnds)
                        <div class="offc" data-countdown-wrap>
                            <span>{{ __('store.product.sale_ends') }}</span>
                            <div class="cd" data-countdown="{{ $saleEnds->toIso8601String() }}" data-bn="{{ $bn ? 1 : 0 }}">
                                @if (now()->diffInHours($saleEnds) >= 24)<span data-cd="d">00<small>{{ __('store.product.cd_days') }}</small></span>@endif
                                <span data-cd="h">00<small>{{ __('store.product.cd_hours') }}</small></span>
                                <span data-cd="m">00<small>{{ __('store.product.cd_minutes') }}</small></span>
                                @if (now()->diffInHours($saleEnds) < 24)<span data-cd="s">00<small>{{ __('store.product.cd_seconds') }}</small></span>@endif
                            </div>
                        </div>
                @endif
                    @if ($preorder)<p class="offs"><x-ico n="clock"/>{{ __('store.product.preorder_note', ['date' => $date($preorder)]) }}</p>@endif
                </div>
            @if ($tier)
                <fieldset class="tiers" data-tiers data-format='@json($fmt)' data-free="{{ __('store.free') }}">
                    <legend>{{ __('store.product.choose_tier') }}</legend>
                    @foreach ($tiers as $t)
                        @php($tp = $t->price())
                        <label class="tier">
                            <input type="radio" name="tier" value="{{ $t->id }}" data-price="{{ $tp }}" data-regular="{{ (float) $t->regular_price }}" data-name="{{ t($t->name) }}" @checked($t->id === $tier->id)>
                            <span class="tn"><b>{{ t($t->name) }}</b>@if ($t->activation_limit)<small>{{ trans_choice('store.product.activations', $t->activation_limit, ['count' => bn_digits($t->activation_limit)]) }}</small>@endif</span>
                            <span class="tp"><b>{{ $tp > 0 ? money($tp) : __('store.free') }}</b>@if ($tp < (float) $t->regular_price)<s>{{ money($t->regular_price) }}</s>@endif</span>
                        </label>
                    @endforeach
                </fieldset>
            @endif
                @if ($errors->any() && ! $errors->has('rating'))
                    <div class="alert err-box" role="alert">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
                @endif
                <form @class(['ic-co', 'two' => $lay['two']]) method="post" action="{{ route('checkout.express', $p->id) }}" data-once data-capture="{{ route('checkout.capture') }}" data-product="{{ $p->id }}" data-offer="{{ route('checkout.coupon', $p->id) }}" @if ($hasOffers) data-auto @endif @if ($lay['mobile'] === $lay['desktop']) data-same @endif>
                    @csrf
                    <input type="hidden" name="checkout_token" value="{{ $checkoutToken }}">
                    @if ($tier)<input type="hidden" name="variant" value="{{ $tier->id }}" data-variant-input>@endif
                    @foreach (['ic-main' => array_diff($lay['desktop'], $lay['side']), 'ic-side' => $lay['side']] as $wrap => $parts)
                        @continue(! $parts)
                        <div class="{{ $wrap }}">
                            @foreach ($parts as $b)
                                @switch($b)
                                    @case('fields')
                                        <div class="ofb" style="{{ $blk($b) }}">
                                            <div class="fld"><label class="l" for="co-name">{{ __('store.product.your_name') }} <i>*</i></label><input class="f" id="co-name" name="name" required maxlength="120" autocomplete="name" value="{{ old('name', $user?->name) }}" @error('name') aria-invalid="true" @enderror></div>
                                            <div class="fld"><label class="l" for="co-email">{{ __('checkout.email') }} <i>*</i></label><input class="f" id="co-email" type="email" name="email" required maxlength="191" autocomplete="email" placeholder="{{ __('store.product.email_note') }}" value="{{ old('email', $userEmail) }}" @if ($user) readonly @endif @error('email') aria-invalid="true" @enderror>@error('email')<p class="err">{{ $message }}</p>@enderror</div>
                                            @include('partials.store.checkout-fields', ['prefix' => 'ic', 'compact' => true, 'except' => ['note']])
                                        </div>
                                        @break
                                    @case('note')
                                        <div class="ofb" style="{{ $blk($b) }}">@include('partials.store.checkout-fields', ['prefix' => 'ic', 'only' => ['note']])</div>
                                        @break
                                    @case('offers')
                                        @if ($bumps->isNotEmpty() || $together->isNotEmpty())
                                            <div class="ofb" style="{{ $blk($b) }}">@include('shop.partials.offers')</div>
                                        @endif
                                        @break
                                    @case('consent')
                                        <div class="ofb" style="{{ $blk($b) }}">
                                            <label class="ck sm"><input type="checkbox" name="marketing_consent" value="1" @checked(old('marketing_consent'))>{{ __('checkout.marketing_consent') }}</label>
                                            @if ($terms = setting('checkout.terms_page_url'))
                                                <label class="ck sm"><input type="checkbox" name="terms" value="1" required><a href="{{ $terms }}" target="_blank" rel="noopener">{{ __('checkout.terms') }}</a></label>
                                            @endif
                                            <div class="capt">{{ captcha('checkout') }}</div>
                                            @error('captcha')<p class="err small">{{ $message }}</p>@enderror
                                        </div>
                                        @break
                                    @case('product')
                                        <div class="ofb li" style="{{ $blk($b) }}">
                                            @include('partials.store.thumb', ['src' => Storefront::image($p, 96), 'type' => $p->type, 'w' => 56])
                                            <span><b>{{ $name }}</b><small>@if ($tier)<span data-tier-name>{{ t($tier->name) }}</span> · @endif{{ $access }}</small></span>
                                            <b class="num" data-tier-price>{{ $isFree ? __('store.free') : money($price) }}</b>
                                        </div>
                                        @break
                                    @case('pay')
                                        @php($pay = \App\Support\CheckoutLayout::paymentBanner())
                                        <div class="ofb paycard" style="{{ $blk($b) }}">
                                            <span class="payimg"><img class="paywith" src="{{ $pay['image'] }}" width="1600" height="276" alt="{{ $pay['text'] ?: 'bKash, Nagad, Rocket, Visa, Mastercard' }}" loading="lazy"></span>
                                            @if ($pay['text'])<span class="paytxt"><x-ico n="shield"/>{{ $pay['text'] }}</span>@endif
                                        </div>
                                        @break
                                    @case('total')
                                        <div class="ofb tot" style="{{ $blk($b) }}"><div class="dc" data-offer-row @if ($offerDiscount <= 0) hidden @endif><span data-offer-label data-auto-label="{{ __('store.flow.offer_applied') }}" data-code-label="{{ __('checkout.discount') }}">{{ __('store.flow.offer_applied') }}</span><span class="num" data-offer-amount>− {{ money($offerDiscount) }}</span></div><div class="gt"><span>{{ __('store.product.total') }}</span><span class="num" data-total-text data-total="{{ $price }}" data-discount="{{ $offerDiscount }}" data-format='@json($fmt)'>{{ $isFree ? __('store.free') : money(max(0, $price - $offerDiscount)) }}</span></div></div>
                                        @break
                                    @case('button')
                                        <div class="ofb" style="{{ $blk($b) }}">
                                            @if (\App\Support\CheckoutLayout::couponBox() && ! $isFree)
                                                <div class="cpnbox" data-coupon>
                                                    <label class="l" for="co-coupon"><x-ico n="tag"/> {{ __('checkout.coupon.question') }}</label>
                                                    <div class="cpn">
                                                        <input class="f" type="text" id="co-coupon" name="coupon" value="{{ old('coupon') }}" placeholder="{{ __('checkout.coupon.label') }}" maxlength="40" autocomplete="off" autocapitalize="characters" data-coupon-input>
                                                        <button class="btn sm" type="button" data-coupon-apply>{{ __('checkout.coupon.apply') }}</button>
                                                    </div>
                                                    <p class="cpnmsg" role="status" data-coupon-msg data-fail="{{ __('checkout.coupon.try_again') }}"></p>
                                                </div>
                                            @endif
                                            <button class="btn wide xl" type="submit">
                                                @if ($isFree && $bumps->isEmpty() && $together->isEmpty())
                                                    {{ __('store.product.get_free') }}
                                                @else
                                                    <span>{{ __('store.product.pay', ['amount' => '']) }}</span><span data-total-text>{{ money(max(0, $price - $offerDiscount)) }}</span>
                                                @endif
                                            </button>
                                            <div class="secure"><x-ico n="shield"/>{{ __('store.product.secure') }}</div>
                                            @guest('web')<p class="muted small">{{ __('checkout.have_account') }} <a class="lk" href="{{ route('login') }}">{{ __('store.login') }}</a></p>@endguest
                                        </div>
                                        @break
                                @endswitch
                            @endforeach
                        </div>
                    @endforeach
                </form>
                <ul class="offi">@foreach ($includes as [$icon, $text])<li><x-ico n="{{ $icon }}"/>{{ $text }}</li>@endforeach</ul>
                @if ($waitlist)
                    <details class="wlmini">
                        <summary><x-ico n="bell"/>{{ __('store.product.notify_release') }}</summary>
                        @include('partials.store.waitlist-form', ['big' => false])
                    </details>
                @endif
            </section>
            @endif

            @include('partials.store.recent-orders', ['orders' => $recentOrders ?? []])

            {{-- Reviews: summary + first five rendered here; filters and "more" come from the JSON endpoint --}}
            @if ($showReviews)
                {{-- An empty review box says nothing to a visitor who cannot fill it, so it waits for the first review. --}}
                @if ($p->rating_count || $reviewTotal || $reviewBlock === null)
                <section id="reviews" data-reviews="{{ route('reviews.index', $p->slug) }}">
                    <h2>{{ __('store.product.reviews') }}</h2>
                    @if ($p->rating_count)
                        <div class="score">
                            <div class="bigs"><b>{{ bn_digits(number_format($p->rating_avg, 1)) }}</b>@include('partials.store.stars', ['rating' => $p->rating_avg])<small>{{ __('store.product.reviews_count', ['count' => bn_digits($p->rating_count)]) }}</small></div>
                            @if ($reviewTotal)<div>
                                @foreach ([5, 4, 3, 2, 1] as $star)
                                    @php($n = $distribution[$star] ?? 0)
                                    <button type="button" class="rbar" data-stars="{{ $star }}" aria-label="{{ __('store.product.stars_n', ['n' => bn_digits($star)]) }}">
                                        <span>{{ bn_digits($star) }}★</span><span class="bar"><i style="width:{{ $p->rating_count ? round($n / max(1, array_sum($distribution)) * 100) : 0 }}%"></i></span><span>{{ bn_digits($n) }}</span>
                                    </button>
                                @endforeach
                            </div>@endif
                        </div>
                    @endif
                    @if ($reviewTotal > 1)
                        <div class="rtools">
                            <div class="seg sm" role="group">
                                <button type="button" class="on" data-rsort="newest">{{ __('store.product.sort_newest') }}</button>
                                <button type="button" data-rsort="highest">{{ __('store.product.sort_highest') }}</button>
                                <button type="button" data-rsort="lowest">{{ __('store.product.sort_lowest') }}</button>
                            </div>
                            <button type="button" class="lk" data-stars="" hidden>{{ __('store.product.all_stars') }}</button>
                        </div>
                    @endif
                    <div class="rvs" data-list data-verified="{{ __('store.product.verified') }}" data-reply="{{ __('store.product.seller_reply') }}" data-locale="{{ $bn ? 'bn-BD' : 'en-GB' }}">
                        @forelse ($reviews as $r)
                            <article class="rv">
                                <header>@include('partials.store.stars', ['rating' => $r->rating])<b>{{ $r->displayName() }}</b>@if ($r->verified_purchase)<span class="vb"><x-ico n="seal"/>{{ __('store.product.verified') }}</span>@endif<time datetime="{{ $r->created_at->toDateString() }}">{{ $date($r->created_at) }}</time></header>
                                @if ($r->title)<h3>{{ $r->title }}</h3>@endif
                                @if ($r->body)<p>{{ $r->body }}</p>@endif
                                @if ($r->reply)<div class="reply"><b>{{ __('store.product.seller_reply') }}</b><p>{{ $r->reply }}</p></div>@endif
                            </article>
                        @empty
                            @unless ($p->rating_count)<p class="muted">{{ __('store.product.no_reviews') }}</p>@endunless
                        @endforelse
                    </div>
                    @if ($reviewTotal > $reviews->count())
                        <button type="button" class="btn out sm" data-more="2">{{ __('store.product.load_more') }}</button>
                    @endif

                    <div class="rform">
                        @if ($reviewBlock === null)
                            <details @if ($errors->has('rating')) open @endif>
                                <summary class="btn sm"><x-ico n="pen"/>{{ __('store.product.write_review') }}</summary>
                                <form method="post" action="{{ route('reviews.store', $p->slug) }}" class="stack" data-once>
                                    @csrf
                                    <fieldset class="rate">
                                        <legend>{{ __('store.product.pick_rating') }}</legend>
                                        @foreach ([5, 4, 3, 2, 1] as $star)
                                            <input type="radio" name="rating" value="{{ $star }}" id="rate{{ $star }}" @checked((int) old('rating') === $star) required><label for="rate{{ $star }}" title="{{ __('store.product.stars_n', ['n' => bn_digits($star)]) }}"><x-ico n="starf"/></label>
                                        @endforeach
                                    </fieldset>
                                    @error('rating')<p class="err">{{ $message }}</p>@enderror
                                    <div class="fld"><label class="l" for="rv-title">{{ __('store.product.review_title') }}</label><input class="f" id="rv-title" name="title" maxlength="120" value="{{ old('title') }}"></div>
                                    <div class="fld"><label class="l" for="rv-body">{{ __('store.product.review_body') }}</label><textarea class="f" id="rv-body" name="body" rows="4" maxlength="3000">{{ old('body') }}</textarea></div>
                                    <div class="capt">{{ captcha('review') }}</div>
                                    @error('captcha')<p class="err small">{{ $message }}</p>@enderror
                                    <button class="btn" type="submit">{{ __('store.product.submit_review') }}</button>
                                </form>
                            </details>
                        @elseif ($reviewBlock === 'login')
                            <p class="muted">{{ __('reviews.blocked.login') }} <a class="lk" href="{{ route('login') }}">{{ __('store.product.login_to_review') }}</a></p>
                        @elseif ($reviewBlock === 'buyers_only')
                            <p class="muted">{{ __('reviews.blocked.buyers_only') }}</p>
                        @endif
                    </div>
                </section>
                @endif
            @endif

            @if ($changes->isNotEmpty())
                <section id="changelog">
                    <h2>{{ __('store.product.changelog') }}</h2>
                    <ol class="chlog">
                        @foreach ($changes as $c)
                            <li>
                                <div class="chh"><b>{{ $c['version'] ? 'v'.$c['version'] : $c['name'] }}</b>@if ($loop->first)<span class="pill p-ok">{{ __('store.product.latest') }}</span>@endif @if ($c['date'])<time datetime="{{ $c['date']->toDateString() }}">{{ $date($c['date']) }}</time>@endif</div>
                                <ul>@foreach ($c['lines'] as $line)<li>{{ ltrim($line, "-*• \t") }}</li>@endforeach</ul>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif

            @if ($has['faq'])
                <section id="faq">
                    <h2>{{ __('store.product.faq') }}</h2>
                    @foreach (__('store.product.faqs') as $faq)
                        <details class="q" @if ($loop->first) open @endif><summary>{{ $faq['q'] }}<x-ico n="down"/></summary><p>{{ $faq['a'] }}</p></details>
                    @endforeach
                </section>
            @endif
    </div>
</div>
@foreach ($faqBlocks as $b)
    <div class="pland"><div class="sx">@include('blocks.faq', ['block' => $b['data'], 'id' => $b['id'], 'context' => $p])</div></div>
@endforeach

<div class="band askb">
    <div class="wrap">
            @if (feature('product_qa'))
                <section id="questions" data-questions="{{ route('questions.index', $p->slug) }}">
                    @if ($questions->isNotEmpty())<h2>{{ __('store.product.questions') }}</h2>@endif
                    <div data-list>
                        @foreach ($questions as $q)
                            <details class="q" data-id="{{ $q->id }}" @if ($loop->first) open @endif>
                                <summary>{{ $q->question }}<x-ico n="down"/></summary>
                                <p>{{ $q->answer }}</p>
                            </details>
                        @endforeach
                    </div>
                    @if ($questions->count() >= 5)
                        <button type="button" class="btn out sm" data-more="1">{{ __('store.product.load_more') }}</button>
                    @endif
                    <details class="ask">
                        <summary class="btn out sm"><x-ico n="chat"/>{{ __('store.product.ask') }}</summary>
                        <form method="post" action="{{ route('questions.store', $p->slug) }}" class="stack" data-ajax data-reset>
                            @csrf
                            <input type="text" name="website" value="" tabindex="-1" autocomplete="off" class="hp" aria-hidden="true">
                            <div class="fld"><label class="l" for="qa-q">{{ __('store.product.your_question') }}</label><textarea class="f" id="qa-q" name="question" rows="3" minlength="5" maxlength="1000" required></textarea></div>
                            @guest('web')
                                <div class="two-col">
                                    <div class="fld"><label class="l" for="qa-n">{{ __('store.product.your_name') }}</label><input class="f" id="qa-n" name="name" required maxlength="120" autocomplete="name"></div>
                                    <div class="fld"><label class="l" for="qa-e">{{ __('store.product.your_email') }}</label><input class="f" id="qa-e" type="email" name="email" required maxlength="191" autocomplete="email"></div>
                                </div>
                            @endguest
                            <p class="muted small">{{ __('store.product.ask_note') }}</p>
                            <button class="btn" type="submit">{{ __('store.product.ask') }}</button>
                            <output class="msg" aria-live="polite"></output>
                        </form>
                    </details>
                </section>
            @endif
    </div>
</div>

@unless ($comingSoon)
    <section class="lastcall">
        <div class="wrap">
            <h2>{{ $name }}</h2>
            <p>{{ __('store.product.last_call') }}</p>
            @include('shop.partials.order-button', ['class' => 'lt'])
        </div>
    </section>
@endunless

<div class="mcta" data-mcta>
    @if ($comingSoon)
        <b>{{ __('store.product.coming_soon') }}</b>
        @if ($waitlist)<a class="btn" href="#order"><x-ico n="bell"/>{{ __('store.product.notify_me') }}</a>@endif
    @else
        <span class="mctn">{{ $name }}</span>
        @include('partials.store.price', ['now' => $price, 'was' => $onSale ? $regular : null, 'live' => true])
        <a class="btn" href="#order">{{ $cta }}</a>
    @endif
</div>
@endsection
