@extends('console.layout')

@php
    $total = $byKind->map->sum('count');
    $endLabel = ['dep' => 'Departure', 'arr' => 'Arrival'];
    $runKinds = $kinds + ['kept' => ['label' => 'Back to as filed', 'pill' => 'quiet']];
@endphp

@section('title', 'Airport changes')
@section('crumbs', 'Airport changes')
@section('heading', 'Airport changes')
@section('lede', 'Every recorded flight whose departure or arrival isn’t what was filed, and why. Only overseas airports are rerouted; a flight that landed somewhere else is recorded where it landed.')

@section('content')
    <div class="grid">
        @foreach ($kinds as $kind => $info)
            <div class="stat card">
                <div class="label">{{ $info['label'] }}</div>
                <div class="value">{{ number_format($total[$kind] ?? 0) }}</div>
                <div class="muted">changed ends of flights</div>
            </div>
        @endforeach
    </div>

    @can(\App\Support\Access::ADMIN)
    <h2>Recalculate</h2>
    <div class="card">
        <p style="margin-top:0">
            Puts today’s rules back over every recorded flight: each end rerouted from what was filed, only if it’s
            overseas, to today’s nearest international destination. Diversions are kept. Preview first: it changes nothing and
            lists what would change, and why.
        </p>
        <div style="display:flex;gap:10px;flex-wrap:wrap">
            <form method="POST" action="{{ route('console.changes.recalculate') }}">
                @csrf
                <input type="hidden" name="mode" value="preview">
                <button class="btn" type="submit">Preview</button>
            </form>
            <form method="POST" action="{{ route('console.changes.recalculate') }}" onsubmit="return confirm('Recalculate every recorded flight against today’s rules?')">
                @csrf
                <input type="hidden" name="mode" value="apply">
                <button class="btn danger" type="submit">Recalculate all flights</button>
            </form>
        </div>
    </div>
    @endcan

    @foreach (array_filter([$lastPreview, $lastRun]) as $run)
        <h2>{{ $run['applied'] ? 'Last recalculation' : 'Last preview' }} <span class="muted" style="font-weight:400;font-size:14px">{{ \Illuminate\Support\Carbon::parse($run['ran_at'])->format('j M Y H:i') }} UTC</span></h2>
        <p class="muted" style="margin-top:0">
            {{ $run['applied'] ? 'Changed' : 'Would change' }} {{ number_format($run['flights_changed']) }} of {{ number_format($run['checked']) }} flights.
            @foreach ($run['by_kind'] as $kind => $n)
                <span class="pill {{ $runKinds[$kind]['pill'] ?? '' }}">{{ $runKinds[$kind]['label'] ?? $kind }} · {{ number_format($n) }}</span>
            @endforeach
            @if ($run['rows_capped'])
                Showing the first {{ count($run['rows']) }}.
            @endif
        </p>
        @if ($run['rows'] !== [])
            <details @if (! $run['applied']) open @endif>
                <summary>{{ count($run['rows']) }} changed {{ \Illuminate\Support\Str::plural('end', count($run['rows'])) }}</summary>
                <div class="table-scroll" style="margin-top:8px">
                    <table>
                        <thead><tr><th>Flight</th><th>Date</th><th>End</th><th>Filed</th><th>Was</th><th>Now</th><th>Why</th></tr></thead>
                        <tbody>
                            @foreach ($run['rows'] as $row)
                                <tr>
                                    <td class="mono">{{ $row['callsign'] }}</td>
                                    <td class="muted">{{ $row['date'] }}</td>
                                    <td>{{ $endLabel[$row['end']] }}</td>
                                    <td class="mono">{{ $row['filed'] }}</td>
                                    <td class="mono">{{ $row['was'] }}</td>
                                    <td class="mono"><strong>{{ $row['now'] }}</strong></td>
                                    <td>{{ $row['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    @endforeach

    @foreach ($kinds as $kind => $info)
        <h2><span class="pill {{ $info['pill'] }}">{{ $info['label'] }}</span></h2>
        <p class="muted" style="margin-top:0">{{ $info['about'] }}</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th>End</th><th>Filed</th><th></th><th>Recorded as</th><th class="num">Flights</th><th>Why</th><th>Latest</th></tr></thead>
                <tbody>
                    @forelse ($byKind[$kind] ?? [] as $change)
                        <tr>
                            <td>{{ $endLabel[$change['end']] }}</td>
                            <td class="mono">{{ $change['from'] }}</td>
                            <td>&rarr;</td>
                            <td class="mono"><strong>{{ $change['to'] }}</strong></td>
                            <td class="num">{{ number_format($change['count']) }}</td>
                            <td>{{ $change['reason'] }}</td>
                            <td class="muted">{{ $change['last'] }} <span class="mono">{{ implode(', ', $change['callsigns']) }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">None.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endforeach

    <h2>Codes we don’t recognise</h2>
    <p class="muted" style="margin-top:0">
        Filed as a departure or arrival, but not an airport anyone could place (a mistype, or a made-up code). A flight
        with an unknown arrival is recorded where it lands; one with an unknown departure is kept as filed, and its
        passengers can’t board it, since we can’t tell it’s parked there.
    </p>
    <div class="table-scroll">
        <table>
            <thead><tr><th>Code</th><th class="num">As departure</th><th class="num">As arrival</th><th>Recorded as</th></tr></thead>
            <tbody>
                @forelse ($unknownCodes as $code)
                    <tr>
                        <td class="mono">{{ $code['icao'] }}</td>
                        <td class="num">{{ number_format($code['as_dep']) }}</td>
                        <td class="num">{{ number_format($code['as_arr']) }}</td>
                        <td>
                            @foreach ($code['recorded_as'] as $as => $n)
                                <span class="pill quiet">{{ $as === 'kept' ? 'kept as filed' : $as }} · {{ $n }}</span>
                            @endforeach
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">None.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
