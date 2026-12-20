@extends('console.layout')

@php
    $decisionsHeld = auth()->user()->can(\App\Support\Access::VIEW_DECISIONS);
@endphp
@section('title', $decisionsHeld ? 'Passenger decisions' : 'Console')
@section('heading', $decisionsHeld ? 'Passenger decisions' : 'Console')
@if ($decisionsHeld)
    @section('lede', 'Why each passenger did or didn’t board each flight. Every boarding lock is recorded for '.config('passengers.decision_log_days').' days.')
@endif

@section('content')
    @can(\App\Support\Access::VIEW_REPORTS)
        <nav class="dev" aria-label="Reports">
            <span class="dev-label">Reports</span>
            <a class="btn" href="{{ route('console.activity') }}">Activity</a>
            <a class="btn" href="{{ route('console.viability') }}">Itinerary viability</a>
            <a class="btn" href="{{ route('console.visits') }}">Page visits</a>
            <a class="btn" href="{{ route('console.changes') }}">Airport changes</a>
            <a class="btn" href="{{ route('console.aircraft-types') }}">Aircraft types</a>
            <a class="btn" href="{{ route('console.international') }}">International airports</a>
        </nav>
    @endcan

    @can(\App\Support\Access::ADMIN)
        <nav class="dev admin" aria-label="Admin tools">
            <span class="dev-label">Admin</span>
            <form method="POST" action="{{ route('admin.itineraries.generate') }}" data-confirm="Generate a new batch of passenger itineraries now?">
                @csrf
                <button class="btn" type="submit">Generate itineraries</button>
            </form>
            <form method="POST" action="{{ route('admin.airports.reclassify') }}" data-confirm="Re-check which airports are in VATPAC airspace?">
                @csrf
                <button class="btn" type="submit">Reclassify VATPAC airports</button>
            </form>
            <form method="POST" action="{{ route('admin.passengers.purge') }}" data-confirm="Delete passengers stranded or cancelled over {{ \App\Jobs\PurgeUnflownPassengers::days() }} days ago who never took a flight?">
                @csrf
                <button class="btn" type="submit">Purge old stranded passengers</button>
            </form>
            <form method="POST" action="{{ route('admin.itineraries.clear') }}" data-confirm="Clear every itinerary under way? All waiting and boarded passengers will be removed. This cannot be undone.">
                @csrf
                <button class="btn danger" type="submit">Clear all itineraries</button>
            </form>
        </nav>
        <script>
            document.querySelectorAll('.admin form').forEach(form => form.addEventListener('submit', event => {
                if (! confirm(form.dataset.confirm)) {
                    event.preventDefault();
                    return;
                }
                form.closest('.admin').querySelectorAll('button').forEach(button => button.disabled = true);
                form.querySelector('button').textContent = 'Working…';
            }));
        </script>
    @endcan

    @if ($decisionsHeld)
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
            <label>Boarding locks
                <select name="kind">
                    <option value="">All</option>
                    @foreach (\App\Http\Controllers\ConsoleController::LOCK_KINDS as $value => $label)
                        <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit">Search</button>
            @if ($search !== '' || $airport !== '' || $callsign !== '' || $kind !== '')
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

    <h2>Latest boarding locks{{ $kind !== '' ? ' · '.strtolower(\App\Http\Controllers\ConsoleController::LOCK_KINDS[$kind]) : '' }}{{ $airport !== '' ? " at or to {$airport}" : '' }}{{ $callsign !== '' ? " for {$callsign}" : '' }}</h2>
    <p class="muted">Only flights leaving a VATPAC airport (domestic or outbound) decide who boards - nobody waits at an international airport. Inbound and overseas locks are from before that.</p>
    @if ($decisions->isEmpty())
        <div class="card empty">No boarding locks recorded yet.</div>
    @else
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Locked (UTC)</th><th>Flight</th><th>Route</th><th></th><th>Type</th>
                        <th class="num">Waiting</th><th class="num">Wanted (direct / connect)</th><th class="num">Boarded / seats</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($decisions as $d)
                        <tr>
                            <td class="muted">{{ $d->decided_at?->format('j M H:i:s') }}</td>
                            <td><a href="{{ route('console.decision', $d) }}"><strong>{{ $d->callsign }}</strong></a></td>
                            <td class="mono">{{ $d->dep }} → {{ $d->arr }}</td>
                            @php $k = $kinds[$d->id]; @endphp
                            <td><span class="pill {{ ['domestic' => '', 'outbound' => 'good', 'inbound' => 'quiet', 'overseas' => 'quiet'][$k] }}" title="{{ ['domestic' => 'VATPAC to VATPAC', 'outbound' => 'VATPAC to an international airport', 'inbound' => 'From an international airport to VATPAC', 'overseas' => 'Between international airports'][$k] }}">{{ ucfirst($k) }}</span></td>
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
    @endif
@endsection
