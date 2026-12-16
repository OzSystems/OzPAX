@extends('console.layout')

@section('title', 'Page visits')
@section('crumbs', 'Page visits')
@section('heading', 'Page visits')
@section('lede', 'How often the maps and My stats are opened. Each browser counts at most once per page per hour.')

@section('content')
    <h2>Totals</h2>
    <div class="table-scroll">
        <table>
            <thead>
                <tr>
                    <th>Page</th>
                    <th class="num">This hour</th>
                    <th class="num">Last 24 hours</th>
                    <th class="num">Last 7 days</th>
                    <th class="num">Last 30 days</th>
                    <th class="num">All time</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($totals as $row)
                    <tr>
                        <td><strong>{{ $row['label'] }}</strong></td>
                        <td class="num">{{ number_format($row['hour']) }}</td>
                        <td class="num">{{ number_format($row['day']) }}</td>
                        <td class="num">{{ number_format($row['week']) }}</td>
                        <td class="num">{{ number_format($row['month']) }}</td>
                        <td class="num">{{ number_format($row['all']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <h2>Last 48 hours</h2>
    <p class="muted">One bar per hour, oldest on the left; hover for the hour and count. Times are UTC.</p>
    <div class="card">
        @foreach ($totals as $page => $row)
            <div class="hours-row">
                <div class="hours-label">{{ $row['label'] }}</div>
                <div class="hours" role="img" aria-label="{{ $row['label'] }}: {{ number_format($row['day']) }} visits in the last 24 hours">
                    @foreach ($hours as $hour)
                        @php $n = $byHour[$page][$hour->format('Y-m-d H')] ?? 0; @endphp
                        <span title="{{ $hour->format('j M H:00') }} · {{ $n }}" style="--h: {{ $n === 0 ? 0 : max(6, round($n / $peak * 100)) }}%"></span>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    <style>
        .hours-row { display: grid; grid-template-columns: 150px 1fr; align-items: end; gap: 12px; padding: 8px 0; border-top: 1px solid var(--rule); }
        .hours-row:first-child { border-top: 0; }
        .hours-label { font-size: 13.5px; font-weight: 600; color: var(--ink); align-self: center; }
        .hours { display: grid; grid-template-columns: repeat(48, 1fr); gap: 2px; height: 44px; align-items: end; }
        .hours span { display: block; height: var(--h); min-height: 2px; background: var(--accent); border-radius: 2px 2px 0 0; opacity: .85; }
        .hours span[style*="--h: 0%"] { background: var(--rule); opacity: 1; }
        .hours span:hover { opacity: 1; background: var(--ink); }
        @media (max-width: 640px) { .hours-row { grid-template-columns: 1fr; } }
    </style>
@endsection
