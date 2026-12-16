{{--
    The OzPax mark: a passenger inside a ring, the lower arc in coral. Inline so it stays sharp at any size and needs
    no request. $on: 'dark' (light figure, bright coral) or 'light' (ink figure, deep coral). $class sizes it.
--}}
@php
    $on ??= 'dark';
    $figure = $on === 'dark' ? '#EEF2FB' : '#0A0F1C';
    $coral = $on === 'dark' ? '#FF8A5B' : '#D4430C';
@endphp
<svg class="{{ $class ?? 'brand-mark' }}" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
    <path d="M3.68 13.38A12.6 12.6 0 0 1 28.32 13.38" fill="none" stroke="{{ $figure }}" stroke-width="2.8" stroke-linecap="round"/>
    <path d="M28.32 18.62A12.6 12.6 0 0 1 3.68 18.62" fill="none" stroke="{{ $coral }}" stroke-width="2.8" stroke-linecap="round"/>
    <g transform="translate(16 15.6) scale(.9)"><circle cy="-3.3" r="2.5" fill="{{ $figure }}"/><path d="M-5.2 5.4C-5.2 2.4-2.9.6 0 .6C2.9.6 5.2 2.4 5.2 5.4C5.2 6.2 4.6 6.6 4 6.6H-4C-4.6 6.6-5.2 6.2-5.2 5.4Z" fill="{{ $figure }}"/></g>
</svg>
