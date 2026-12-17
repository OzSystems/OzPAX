@extends('console.layout')

@section('title', 'Aircraft types')
@section('crumbs', 'Aircraft types')
@section('heading', 'Aircraft types')
@section('lede', 'Every aircraft type filed across '.number_format($totalFlights).' recorded flights, most-flown first.')

@section('content')
    <h2>vatSys Performance.xml</h2>
    <div class="card">
        <form method="POST" action="{{ route('console.aircraft-types.check') }}" style="margin-bottom:10px">
            @csrf
            <button class="btn" type="submit">Check Performance.xml coverage</button>
            <span class="muted" style="margin-left:8px">
                @if ($lastCheck)
                    Last run {{ \Illuminate\Support\Carbon::parse($lastCheck['checked_at'])->format('j M Y H:i') }} UTC
                @else
                    Never run
                @endif
            </span>
        </form>

        @if (! $lastCheck)
            <p class="muted" style="margin:0">Run the check to compare every recorded type against the aircraft profiles in vatSys’s australia-dataset.</p>
        @elseif ($lastCheck['missing'] === [])
            <p style="margin:0"><span class="pill good">All covered</span> All {{ $lastCheck['observed_types'] }} recorded types are in the {{ number_format($lastCheck['dataset_types']) }} profiles in the dataset.</p>
        @else
            <details>
                <summary>Missing from Performance.xml ({{ count($lastCheck['missing']) }})</summary>
                <p class="muted">Filed on the network but not among the {{ number_format($lastCheck['dataset_types']) }} profiles in the dataset, so ATC has no performance data to plan with: these are the types to add.</p>
                <table>
                    <thead><tr><th>Type</th><th class="num">Flights</th></tr></thead>
                    <tbody>
                        @foreach ($lastCheck['missing'] as $type)
                            <tr><td class="mono">{{ $type['icao'] }}</td><td class="num">{{ number_format($type['flights']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </details>
        @endif
    </div>

    <h2>Types flown</h2>
    <div class="table-scroll">
        <table>
            <thead><tr><th>Type</th><th>Name</th><th class="num">Flights</th><th style="width:30%"></th></tr></thead>
            <tbody>
                @forelse ($types as $type)
                    <tr>
                        <td class="mono">{{ $type['icao'] }}</td>
                        <td>{{ $type['name'] ?? '—' }}</td>
                        <td class="num">{{ number_format($type['flights']) }}</td>
                        <td><div style="height:8px;border-radius:4px;background:var(--sky);width:{{ round($type['flights'] / $maxFlights * 100, 2) }}%"></div></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">No flights recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
