@extends('layouts.dashboard')

@section('title', 'Network stats')
@section('heading', 'Network stats')
@section('lede', 'Every flight OzPax recorded landing, and the passengers it carried. Weeks run Monday 0000Z to Sunday 2359Z; all times UTC.')

@php
    $hours = fn (int $minutes) => number_format(intdiv($minutes, 60)).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
    $range = fn (array $p) => $p['from']->format('j M').' – '.$p['to']->subSecond()->format('j M');
    $rows = [
        'flights' => ['Flights', fn ($n) => number_format($n)],
        'pilots' => ['Pilots', fn ($n) => number_format($n)],
        'passengers' => ['Passengers moved', fn ($n) => number_format($n)],
        'delivered' => ['Journeys completed', fn ($n) => number_format($n)],
        'minutes' => ['Time in the air', $hours],
        'distance_nm' => ['Distance flown', fn ($n) => number_format($n).' nm'],
    ];
    $boards = [
        'flights' => ['Most flights', fn ($n) => number_format($n).' '.($n === 1 ? 'flight' : 'flights')],
        'passengers' => ['Most passengers moved', fn ($n) => number_format($n).' pax'],
        'minutes' => ['Most time in the air', $hours],
    ];
    $period = $periods[$chosen];
@endphp

@section('tabs')
    <nav class="tabs" aria-label="Period">
        @foreach ($periods as $key => $p)
            <a href="{{ route('stats', $key === 'week' ? [] : ['period' => $key]) }}" @if ($key === $chosen) aria-current="page" @endif>{{ $p['label'] }}</a>
        @endforeach
    </nav>
@endsection

@push('head')
    <style>
        .leaders { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px; margin-top: 16px; }
        .board h3 { margin: 0 0 10px; font-size: 15px; color: var(--ink); }
        .board ol { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
        .board li { display: flex; align-items: center; gap: 10px; }
        .board .place { flex: none; width: 26px; height: 26px; border-radius: 50%; display: grid; place-items: center; font-size: 13px; font-weight: 700; background: var(--tint); color: var(--muted); }
        .board .place-1 { background: #F6C445; color: #4A3500; }
        .board .place-2 { background: #D5DBE5; color: #2F3846; }
        .board .place-3 { background: #E2A877; color: #4A2508; }
        .board .who { font-weight: 600; color: var(--ink); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .board .value { margin-left: auto; font-weight: 700; color: var(--accent); font-variant-numeric: tabular-nums; white-space: nowrap; }
        .board .none { color: var(--muted); font-size: 14.5px; }
        th.chosen, td.chosen { background: #FFF4EE; }
        th.chosen { color: var(--accent); }
    </style>
@endpush

@section('content')
    <h2>Top pilots &middot; {{ $period['label'] }}</h2>
    <p class="sub">{{ $range($period) }}@if ($chosen !== 'last-week') &middot; so far @endif</p>

    <div class="leaders">
        @foreach ($boards as $key => [$title, $format])
            <section class="card board" aria-label="{{ $title }}">
                <h3>{{ $title }}</h3>
                @if ($period['leaders'][$key] === [])
                    <p class="none">No flights yet.</p>
                @else
                    <ol>
                        @foreach ($period['leaders'][$key] as $i => $pilot)
                            <li>
                                <span class="place place-{{ $i + 1 }}" aria-label="Place {{ $i + 1 }}">{{ $i + 1 }}</span>
                                <span class="who">{{ $pilot['name'] }}</span>
                                <span class="value">{{ $format($pilot['value']) }}</span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        @endforeach
    </div>

    <h2>Totals</h2>
    <p class="sub">This week and {{ $periods['month']['label'] }} are still under way.</p>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th></th>
                    @foreach ($periods as $key => $p)
                        <th class="num {{ $key === $chosen ? 'chosen' : '' }}">{{ $p['label'] }}<br><span style="font-weight:600;text-transform:none;letter-spacing:0">{{ $range($p) }}</span></th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $key => [$label, $format])
                    <tr>
                        <td>{{ $label }}</td>
                        @foreach ($periods as $pk => $p)
                            <td class="num {{ $pk === $chosen ? 'chosen' : '' }}">{{ $format($p['totals'][$key]) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endsection
