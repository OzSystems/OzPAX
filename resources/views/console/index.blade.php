@extends('console.layout')

@section('title', 'Passenger decisions')
@section('heading', 'Passenger decisions')
@section('lede', 'Why each passenger did or didn’t board each flight. Every boarding lock is recorded for '.config('passengers.decision_log_days').' days.')

@section('content')
    <div class="card">
        <form class="search" method="GET" action="{{ route('console.index') }}">
            <label>Passenger ID or name
                <input type="text" name="q" value="{{ $search }}" placeholder="e.g. 48213 or Julio Soto">
            </label>
            <label>Airport
                <input type="text" name="airport" value="{{ $airport }}" placeholder="YPPH" maxlength="8">
            </label>
            <label>Callsign
                <input type="text" name="callsign" value="{{ $callsign }}" placeholder="QFA123" maxlength="12">
            </label>
            <button type="submit">Search</button>
            @if ($search !== '' || $airport !== '' || $callsign !== '')
                <a href="{{ route('console.index') }}">Clear</a>
            @endif
        </form>
    </div>

    @if ($search !== '')
        <h2>Passengers matching “{{ $search }}”</h2>
        @if ($passengers->isEmpty())
            <div class="card empty">No passenger matches.</div>
        @else
            <div class="table-scroll">
                <table>
                    <thead><tr><th>ID</th><th>Name</th><th>Trip</th><th>Now</th><th>Status</th><th>Generated</th></tr></thead>
                    <tbody>
                        @foreach ($passengers as $p)
                            <tr>
                                <td class="mono"><a href="{{ route('console.passenger', $p) }}">{{ $p->id }}</a></td>
                                <td><a href="{{ route('console.passenger', $p) }}">{{ $p->name?->full_name ?? 'Passenger #'.$p->id }}</a></td>
                                <td class="mono">{{ $p->origin_icao }} → {{ $p->destination_icao }}</td>
                                <td class="mono">{{ $p->current_icao }}</td>
                                <td><span class="pill">{{ $p->status }}</span></td>
                                <td class="muted">{{ $p->generated_at?->format('j M H:i') }}Z</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif

    <h2>Latest boarding locks{{ $airport !== '' ? " at or to {$airport}" : '' }}{{ $callsign !== '' ? " for {$callsign}" : '' }}</h2>
    @if ($decisions->isEmpty())
        <div class="card empty">No boarding locks recorded yet.</div>
    @else
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Locked (UTC)</th><th>Flight</th><th>Route</th><th>Type</th>
                        <th class="num">Waiting</th><th class="num">Wanted (direct / connect)</th><th class="num">Boarded / seats</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($decisions as $d)
                        <tr>
                            <td class="muted">{{ $d->decided_at?->format('j M H:i:s') }}</td>
                            <td><a href="{{ route('console.decision', $d) }}"><strong>{{ $d->callsign }}</strong></a></td>
                            <td class="mono">{{ $d->dep }} → {{ $d->arr }}</td>
                            <td class="mono">{{ $d->aircraft_icao ?? '?' }}</td>
                            <td class="num">{{ number_format($d->waiting) }}</td>
                            <td class="num">{{ number_format($d->wanted_terminus) }} / {{ number_format($d->wanted_connection) }}</td>
                            <td class="num">{{ number_format($d->boarded) }} / {{ number_format($d->seats) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
