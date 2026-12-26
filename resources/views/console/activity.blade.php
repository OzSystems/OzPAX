@extends('console.layout')

@section('title', 'Activity')
@section('crumbs', 'Activity')
@section('heading', 'Activity')
@section('lede', 'What the scheduled jobs, admin buttons and outside services reported, newest first - the same lines as the log file. Kept '.config('passengers.activity_log_days').' days. Times are UTC.')

@php
    $label = fn (string $key) => ucfirst(str_replace('_', ' ', $key));
    $levelPill = ['info' => 'quiet', 'warning' => 'warn', 'error' => 'bad'];
    $tiered = fn (array $byTier) => collect($byTier)->map(fn ($n, $tier) => 'T'.$tier.' '.number_format($n))->implode(' · ');
@endphp

@section('content')
    <h2>Scheduled jobs</h2>
    <div class="table-scroll">
        <table>
            <thead>
                <tr><th>Job</th><th>Runs</th><th>Last run</th><th>Last said</th></tr>
            </thead>
            <tbody>
                @forelse ($health as $job)
                    <tr>
                        <td><strong>{{ $job['label'] }}</strong><br><span class="muted mono">{{ $job['source'] }}</span></td>
                        <td>
                            <span title="{{ $job['expression'] }}">{{ $job['every'] }}</span>
                            @if ($job['next'])<br><span class="muted" title="{{ $job['next']->format('j M Y H:i:s') }}Z">next {{ $job['next']->diffForHumans() }}</span>@endif
                        </td>
                        <td>
                            @if (! $job['reports'])
                                <span class="muted">Doesn't report here</span>
                            @elseif ($job['last'])
                                @if ($job['late'])
                                    <span class="pill bad">Late</span>
                                @elseif ($job['failed'])
                                    <span class="pill bad">Failed</span>
                                @else
                                    <span class="pill good">On time</span>
                                @endif
                                <span title="{{ $job['last']->format('j M Y H:i:s') }}Z">{{ $job['last']->diffForHumans() }}</span>
                            @else
                                <span class="pill bad">Not seen</span>
                            @endif
                        </td>
                        <td>
                            @if ($job['message'])
                                @if ($job['level'] === 'error' && ! $job['failed'])
                                    <span class="pill quiet" title="{{ $job['said']->format('j M Y H:i:s') }}Z">old error, {{ $job['said']->diffForHumans() }}</span>
                                @elseif ($job['level'] !== 'info')<span class="pill {{ $levelPill[$job['level']] ?? 'quiet' }}">{{ $job['level'] }}</span>@endif
                                {{ \Illuminate\Support\Str::limit($job['message'], 140) }}
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="muted">Couldn't read the schedule (php artisan schedule:list).</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="muted">
        Runs is read from the scheduler itself (php artisan schedule:list). Late means the job hasn't reported since it was last due: the scheduler or the queue worker may have stopped. Failed means its last run threw an error, shown under Last said.
        @if ($queue)
            {{ number_format($queue['pending']) }} job(s) waiting for the queue worker{{ $queue['oldest'] ? ', the oldest queued '.$queue['oldest']->diffForHumans() : '' }}@if ($queue['failed_24h'] !== null); {{ number_format($queue['failed_24h']) }} failed in the last 24 hours @endif.
        @endif
        {{ number_format($problems24h) }} warning(s) or error(s) in the last 24 hours.
    </p>

    <h2>Log</h2>
    <nav class="dev" aria-label="Filter">
        @foreach (\App\Http\Controllers\ActivityController::VIEWS as $key => [$name])
            <a class="btn" href="{{ route('console.activity', $key === 'all' ? [] : ['view' => $key]) }}" @if ($view === $key && ($key !== 'all' || ! $source)) aria-current="page" style="background: var(--accent); border-color: var(--accent); color: #fff" @endif>{{ $name }}</a>
        @endforeach
        @if ($view === 'all')
            <form method="GET" action="{{ route('console.activity') }}" style="margin-left: auto">
                <select name="source" onchange="this.form.submit()" aria-label="Source">
                    <option value="">Every source</option>
                    @foreach ($sources as $s)
                        <option value="{{ $s }}" @selected($source === $s)>{{ $s }}</option>
                    @endforeach
                </select>
            </form>
        @endif
    </nav>

    <p class="cat-legend">
        @foreach (\App\Http\Controllers\ActivityController::CATEGORIES as $key => [$name])
            <span class="cat-{{ $key }}">{{ $name }}</span>
        @endforeach
        <span class="is-error">Error</span>
    </p>

    @if ($entries->isEmpty())
        <p class="empty">Nothing recorded{{ $source ? ' from '.$source : '' }} yet.</p>
    @else
        <div class="table-scroll">
            <table class="activity">
                <thead>
                    <tr><th>When</th><th>Source</th><th>What happened</th></tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        @php $data = $entry->data ?? []; @endphp
                        @php $category = \App\Http\Controllers\ActivityController::categoryOf($entry->source); @endphp
                        <tr class="{{ $category ? 'cat-'.$category : '' }} {{ $entry->level === 'error' ? 'is-error' : '' }}">
                            <td class="mono" title="{{ $entry->created_at?->diffForHumans() }}">{{ $entry->created_at?->format('j M H:i') }}</td>
                            <td>
                                <a href="{{ route('console.activity', ['source' => $entry->source]) }}">{{ $entry->source }}</a>
                                @if ($entry->level !== 'info')<br><span class="pill {{ $levelPill[$entry->level] ?? 'quiet' }}">{{ $entry->level }}</span>@endif
                            </td>
                            <td>
                                {{ $entry->message }}

                                @if (! empty($data['tier_changes']))
                                    <details>
                                        <summary>{{ count($data['tier_changes']) }} airport(s) changed tier</summary>
                                        <table class="inner">
                                            <thead><tr><th>Airport</th><th>Tier</th><th class="num">Movements (8 weeks)</th></tr></thead>
                                            <tbody>
                                                @foreach ($data['tier_changes'] as $c)
                                                    <tr>
                                                        <td><strong class="mono">{{ $c['icao'] }}</strong> <span class="muted">{{ $c['name'] }}</span></td>
                                                        <td>
                                                            {{ $c['from'] === null ? 'new' : 'T'.$c['from'] }} &rarr; T{{ $c['to'] }}
                                                            @if ($c['from'] !== null)<span class="pill {{ $c['to'] < $c['from'] ? 'good' : 'warn' }}">{{ $c['to'] < $c['from'] ? 'up' : 'down' }}</span>@endif
                                                        </td>
                                                        <td class="num">{{ number_format($c['movements']) }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </details>
                                @endif

                                @php $rest = array_diff_key($data, ['tier_changes' => 1, 'tier_counts' => 1]); @endphp
                                @if ($rest !== [])
                                    <dl class="facts">
                                        @foreach ($rest as $key => $value)
                                            <div>
                                                <dt>{{ $label($key) }}</dt>
                                                <dd>
                                                    @if (in_array($key, ['by_tier', 'full_by_tier'], true) && is_array($value))
                                                        {{ $tiered($value) }}
                                                    @elseif (is_array($value) && array_is_list($value) && isset($value[0]) && is_array($value[0]))
                                                        {{ collect($value)->map(fn ($row) => collect($row)->filter(fn ($v) => is_scalar($v))->implode(' '))->take(20)->implode(', ') }}{{ count($value) > 20 ? ' and '.(count($value) - 20).' more' : '' }}
                                                    @elseif (is_array($value))
                                                        {{ json_encode($value) }}
                                                    @elseif (is_bool($value))
                                                        {{ $value ? 'yes' : 'no' }}
                                                    @else
                                                        {{ is_numeric($value) ? number_format((float) $value) : $value }}
                                                    @endif
                                                </dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($entries->hasPages())
            <p class="muted" style="display: flex; justify-content: space-between">
                <span>@if ($entries->previousPageUrl())<a href="{{ $entries->previousPageUrl() }}">&larr; Newer</a>@endif</span>
                <span>Page {{ $entries->currentPage() }} of {{ $entries->lastPage() }}</span>
                <span>@if ($entries->nextPageUrl())<a href="{{ $entries->nextPageUrl() }}">Older &rarr;</a>@endif</span>
            </p>
        @endif
    @endif

    <style>
        table.activity td:first-child { white-space: nowrap; }
        table.activity td:nth-child(2) { white-space: nowrap; }
        table.inner { margin-top: 8px; font-size: 13.5px; }
        table.inner th, table.inner td { padding: 5px 10px; }
        dl.facts { display: flex; flex-wrap: wrap; gap: 4px 18px; margin: 8px 0 0; font-size: 13px; }
        dl.facts div { display: flex; gap: 6px; }
        dl.facts dt { color: var(--muted); }
        dl.facts dd { margin: 0; font-weight: 600; color: var(--ink); }
        details summary { margin-top: 6px; }
        table.activity > tbody > tr > td:first-child { border-left: 4px solid transparent; }
        .cat-generation { --cat-bg: #eaf1fe; --cat-edge: #3b6fd8; }
        .cat-events { --cat-bg: #fdebf3; --cat-edge: #c2407e; }
        .cat-airports { --cat-bg: #e7f5ec; --cat-edge: #2f8a55; }
        .cat-upkeep { --cat-bg: #f1ecfb; --cat-edge: #7a55c7; }
        .cat-admin { --cat-bg: #fdf3df; --cat-edge: #c98a12; }
        .cat-services { --cat-bg: #e4f4f5; --cat-edge: #23868d; }
        .is-error { --cat-bg: #f4c4be; --cat-edge: #8f1a12; }
        table.activity > tbody > tr[class*="cat-"] > td, table.activity > tbody > tr.is-error > td { background: var(--cat-bg); }
        table.activity > tbody > tr[class*="cat-"] > td:first-child, table.activity > tbody > tr.is-error > td:first-child { border-left-color: var(--cat-edge); }
        table.activity > tbody > tr.is-error > td { color: #5c0f0a; }
        table.activity > tbody > tr.is-error a { color: #7a130c; font-weight: 700; }
        table.activity table.inner, table.activity table.inner td { background: rgba(255, 255, 255, .7); }
        .cat-legend { display: flex; flex-wrap: wrap; gap: 6px 8px; margin: 0 0 12px; font-size: 12.5px; font-weight: 600; }
        .cat-legend span { padding: 2px 10px; border-radius: 999px; background: var(--cat-bg); border-left: 4px solid var(--cat-edge); color: var(--ink); }
    </style>
@endsection
