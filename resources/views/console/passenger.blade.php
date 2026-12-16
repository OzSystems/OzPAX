@extends('console.layout')

@php
    $name = $passenger->name?->full_name ?? 'Passenger #'.$passenger->id;
    $place = fn (?string $icao) => $icao === null ? '—' : $icao.(isset($airportNames[$icao]) ? ' · '.$airportNames[$icao] : '');
    $statusTone = ['completed' => 'good', 'stranded' => 'bad', 'boarded' => 'warn', 'cancelled' => 'quiet'][$passenger->status] ?? '';
@endphp

@section('title', $name)
@section('crumbs', 'Passenger #'.$passenger->id)
@section('heading', $name)
@section('lede', $origin.' → '.$passenger->destination_icao)

@section('content')
    <div class="grid">
        <div class="card stat"><div class="label">Status</div><div class="value"><span class="pill {{ $statusTone }}">{{ $passenger->status }}</span></div></div>
        <div class="card stat"><div class="label">Started at</div><div class="value">{{ $origin }}</div><div class="muted">{{ $airportNames[$origin] ?? '' }}</div></div>
        <div class="card stat"><div class="label">Going to</div><div class="value">{{ $passenger->destination_icao }}</div><div class="muted">{{ $airportNames[$passenger->destination_icao] ?? '' }}</div></div>
        <div class="card stat"><div class="label">{{ $passenger->status === 'boarded' ? 'Boarded at' : 'Now at' }}</div><div class="value">{{ $passenger->current_icao }}</div></div>
        <div class="card stat"><div class="label">Flights taken</div><div class="value">{{ $history->count() }} <span class="muted" style="font-size:14px">of {{ config('passengers.max_hops') }} at most</span></div></div>
        <div class="card stat"><div class="label">Expires</div><div class="value" style="font-size:15px">{{ $passenger->expires_at?->format('j M H:i') }}Z</div></div>
    </div>

    <p><a href="{{ route('live') }}#passenger={{ $passenger->id }}">Show on the live map</a></p>

    <h2>Timeline</h2>
    <p class="muted">Every boarding lock at the airport while they were waiting there, and their own decision at each. Flights passed on for the same reason in a row are folded into one line. Times are UTC.</p>

    @if ($timeline->isEmpty())
        <div class="card empty">Nothing recorded.</div>
    @else
        <div class="card">
            <ol class="timeline">
                @foreach ($timeline as $row)
                    <li class="{{ $row['kind'] }}">
                        <div class="when">
                            {{ $row['at']?->format('j M H:i:s') }}
                            @if ($row['repeats'] !== [])
                                – {{ end($row['repeats'])['at']?->format('j M H:i:s') }}
                            @endif
                        </div>
                        <div class="what">
                            @if ($row['repeats'] !== [])
                                <strong>{{ count($row['repeats']) + 1 }} flights passed on:</strong>
                                {{ \Illuminate\Support\Str::after($row['text'], '. ') }}
                            @else
                                {{ $row['text'] }}
                            @endif
                            @if (! empty($row['decision_id']))
                                <a href="{{ route('console.decision', [$row['decision_id'], 'passenger' => $passenger->id]) }}">details</a>
                            @endif
                        </div>
                        @if ($row['repeats'] !== [])
                            <details>
                                <summary>Show the flights</summary>
                                <div class="mono">
                                    @foreach ([$row, ...$row['repeats']] as $r)
                                        <div>{{ $r['at']?->format('j M H:i') }} · <a href="{{ route('console.decision', [$r['decision_id'], 'passenger' => $passenger->id]) }}">{{ $r['callsign'] }}</a></div>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    @endif
@endsection
