{{-- Buying in four steps, then shortcuts by who is buying --}}
<section class="band">
    <div class="wrap">
        <div class="sech"><h2>{{ __('store.home.process_title') }}</h2></div>
        <ol class="way">
            @foreach (__('store.home.process') as $step)
                <li><span class="n">{{ bn_digits($loop->iteration) }}</span><b>{{ $step['title'] }}</b><p>{{ $step['text'] }}</p></li>
            @endforeach
        </ol>
        <div class="sech mt"><h2>{{ $d['heading'] ?? null ?: __('store.home.people_title') }}</h2><p>{{ $d['text'] ?? null ?: __('store.home.people_text') }}</p></div>
        <div class="who">
            @foreach (__('store.home.people') as $person)
                <a href="{{ route('search', ['q' => $person['q']]) }}"><x-ico n="{{ $person['icon'] }}"/><span><b>{{ $person['title'] }}</b>{{ $person['text'] }}</span></a>
            @endforeach
        </div>
    </div>
</section>
