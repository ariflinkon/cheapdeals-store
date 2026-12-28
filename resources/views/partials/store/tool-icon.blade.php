{{-- A tool's icon: the uploaded custom icon when set, else the built-in sprite icon. Expects $card (ToolService::cards() row)
     or $tool (Tool model); optional $class. $card wins: on a tool's own page $tool is that page's tool. --}}
@php
    $iconUrl = isset($card) ? ($card['custom_icon'] ?? null) : $tool->customIconUrl();
    $iconName = isset($card) ? ($card['icon'] ?? 'calc') : $tool->icon;
@endphp
@if ($iconUrl)
    <img class="tico {{ $class ?? '' }}" src="{{ $iconUrl }}" alt="" width="40" height="40" loading="lazy" decoding="async">
@else
    <x-ico n="{{ $iconName ?: 'calc' }}" class="two {{ $class ?? '' }}"/>
@endif
