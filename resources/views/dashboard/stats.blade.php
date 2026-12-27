{{-- My stats: all time or one year. Swapped in place by public/js/dashboard.js. --}}
@php
    $n = fn ($v) => number_format((float) $v);
    $hm = fn (?int $m) => $m === null ? '—' : intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
    $pct = fn (?float $v) => $v === null ? '—' : round($v * 100).'%';
    $s = $summary;
    $period = $year === null ? 'all time' : 'in '.$year;
    $airport = fn (?string $icao) => $airportNames[$icao] ?? null;
@endphp

@if ($years !== [])
    <nav class="years" aria-label="Period">
        <a href="{{ route('my-stats') }}" @if ($year === null) aria-current="page" @endif>All time</a>
        @foreach ($years as $y)
            <a href="{{ route('my-stats', ['year' => $y]) }}" @if ($year === $y) aria-current="page" @endif>{{ $y }}</a>
        @endforeach
    </nav>
@endif

@if ($s['flights'] === 0)
    <section class="empty-state">
        <h2>No flights tracked{{ $year === null ? '' : ' '.$period }} yet</h2>
        <p class="sub">OzPax records a flight once it lands. To have yours counted:</p>
        <ol>
            <li>Connect to VATSIM with CID {{ $cid }} and file a flight plan departing from or arriving at an airport in VATPAC airspace.</li>
            <li>Sit at the departure airport before your filed departure time, so waiting passengers can board.</li>
            <li>Fly it and land at a different airport. The flight, and everyone on board, shows up here.</li>
        </ol>
    </section>
@else
    <section class="now now-flight" aria-label="Passengers flown">
        <div class="now-top">
            <strong>{{ $year ?? 'All time' }}</strong>
            <span>{{ $s['first']->format('j M Y') }} to {{ $s['latest']->format('j M Y') }}</span>
        </div>
        <div class="now-route totals">
            <div>
                <div class="now-icao">{{ $n($s['pax']) }}</div>
                <div class="now-name">{{ Str::plural('passenger', $s['pax']) }} flown</div>
            </div>
            @if ($rank)
                <div class="now-end">
                    <div class="now-icao">#{{ $n($rank['position']) }}</div>
                    <div class="now-name">of {{ $n($rank['pilots']) }} {{ Str::plural('pilot', $rank['pilots']) }}</div>
                </div>
            @endif
        </div>
        <div class="now-foot">
            <span class="now-pax"><b>{{ $n($s['unique_pax']) }}</b> different {{ Str::plural('person', $s['unique_pax']) }}</span>
            @if ($rank)
                <span class="now-pax"><b>{{ $rank['share'] >= 0.001 ? number_format($rank['share'] * 100, 1).'%' : '<0.1%' }}</b> of all passengers flown</span>
            @endif
        </div>
    </section>

    <dl class="figures" aria-label="Figures">
        <div class="figure"><dt>Flights</dt><dd>{{ $n($s['flights']) }}</dd><dd class="note">{{ $n($s['flights_with_pax']) }} with passengers</dd></div>
        <div class="figure"><dt>Flown to their destination</dt><dd>{{ $n($s['delivered']) }}</dd><dd class="note">{{ $n($s['connecting']) }} more to connect</dd></div>
        <div class="figure"><dt>Average load</dt><dd>{{ $s['avg_pax'] === null ? '—' : number_format($s['avg_pax'], 1) }}</dd><dd class="note">{{ $pct($s['avg_load']) }} of seats filled</dd></div>
        <div class="figure"><dt>Full flights</dt><dd>{{ $n($s['full_flights']) }}</dd><dd class="note">every seat taken</dd></div>
    </dl>
    <dl class="figures" aria-label="Distance and time">
        <div class="figure"><dt>Time flown</dt><dd>{{ $n(intdiv($s['minutes'], 60)) }}h {{ $s['minutes'] % 60 }}m</dd><dd class="note">takeoff to touchdown</dd></div>
        <div class="figure"><dt>Distance flown</dt><dd>{{ $n($s['distance_nm']) }}<small>nm</small></dd><dd class="note">airport to airport</dd></div>
        <div class="figure"><dt>Passenger-miles</dt><dd>{{ $n($s['pax_nm']) }}<small>nm</small></dd><dd class="note">each passenger &times; distance</dd></div>
        <div class="figure"><dt>Airports</dt><dd>{{ $n($s['airports']) }}</dd><dd class="note">on {{ $n($s['routes']) }} {{ Str::plural('route', $s['routes']) }}</dd></div>
    </dl>

    <div class="section-head">
        <h2>Passengers by month</h2>
        <span class="sub">{{ $year === null ? 'The last twelve months' : $year }}</span>
    </div>
    @php($peak = max(1, max(array_column($monthly, 'pax'))))
    <div class="panel chart">
        <div class="cols">
            @foreach ($monthly as $m)
                <div class="col {{ $m['pax'] === 0 ? 'empty' : '' }}" style="--h: {{ round($m['pax'] / $peak * 100, 1) }}%" tabindex="0">
                    <span class="col-bar"></span>
                    @if ($m['pax'] > 0)<span class="col-label">{{ $n($m['pax']) }}</span>@endif
                    <span class="tip">{{ $m['long'] }}: {{ $n($m['pax']) }} {{ Str::plural('passenger', $m['pax']) }} on {{ $n($m['flights']) }} {{ Str::plural('flight', $m['flights']) }}</span>
                </div>
            @endforeach
        </div>
        <div class="months">
            @foreach ($monthly as $m)
                <span class="{{ $m['current'] ? 'this-month' : '' }}">{{ $m['label'] }}</span>
            @endforeach
        </div>
    </div>

    <div class="section-head"><h2>Personal bests</h2></div>
    <ul class="flights bests">
        @foreach ([
            ['most_pax', 'Most passengers', fn ($f) => $n($f->pax)],
            ['most_delivered', 'Most flown to their destination', fn ($f) => $n($f->delivered)],
            ['longest', 'Longest flight', fn ($f) => $n($f->distance_nm).' nm'],
            ['longest_time', 'Longest time in the air', fn ($f) => $hm($f->minutes)],
        ] as [$key, $label, $value])
            @if ($f = $records[$key])
                <li>
                    <div><strong>{{ $label }}</strong></div>
                    <div>{{ $f->dep }} &rarr; {{ $f->arr }}<small>{{ $f->callsign }}</small></div>
                    <div class="when">{{ $f->landed_at->format('j M Y') }}</div>
                    <div class="pax"><strong>{{ $value($f) }}</strong></div>
                </li>
            @endif
        @endforeach
    </ul>

    <div class="tops">
        <section>
            <div class="section-head"><h2>Top routes</h2></div>
            @php($most = max(1, $routes->max('flights')))
            <div class="panel rows">
                @foreach ($routes as $r)
                    <div class="row">
                        <div class="row-name">{{ $r['dep'] }} &rarr; {{ $r['arr'] }}<small>{{ $r['distance_nm'] ? $n($r['distance_nm']).' nm · ' : '' }}{{ $n($r['pax']) }} {{ Str::plural('passenger', $r['pax']) }}</small></div>
                        <div class="row-num"><b>{{ $n($r['flights']) }}</b> {{ Str::plural('flight', $r['flights']) }}</div>
                        <div class="track"><div class="fill" style="width: {{ round($r['flights'] / $most * 100) }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </section>

        <section>
            <div class="section-head"><h2>Top airports</h2></div>
            @php($most = max(1, $airports->max(fn ($a) => $a['departures'] + $a['arrivals'])))
            <div class="panel rows">
                @foreach ($airports as $a)
                    <div class="row">
                        <div class="row-name" title="{{ $a['name'] }}">{{ $a['icao'] }}<small>{{ $a['name'] ?? 'Unknown airport' }}</small></div>
                        <div class="row-num" title="{{ $a['departures'] }} departures, {{ $a['arrivals'] }} arrivals"><b>{{ $n($a['departures'] + $a['arrivals']) }}</b> {{ Str::plural('visit', $a['departures'] + $a['arrivals']) }}</div>
                        <div class="track"><div class="fill" style="width: {{ round(($a['departures'] + $a['arrivals']) / $most * 100) }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </section>

        <section>
            <div class="section-head"><h2>Aircraft flown</h2></div>
            @php($most = max(1, $aircraft->max('flights')))
            <div class="panel rows">
                @foreach ($aircraft as $a)
                    <div class="row">
                        <div class="row-name" title="{{ $a['name'] }}">{{ $a['type'] }}<small>{{ $a['name'] ?? 'Unknown type' }} · {{ $hm($a['minutes']) }}</small></div>
                        <div class="row-num"><b>{{ $n($a['flights']) }}</b> {{ Str::plural('flight', $a['flights']) }}</div>
                        <div class="track"><div class="fill" style="width: {{ round($a['flights'] / $most * 100) }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </section>
    </div>

    @if ($frequentFlyers->isNotEmpty())
        <div class="section-head">
            <h2>Frequent flyers</h2>
            <span class="sub">Passengers who have chosen your flights more than once</span>
        </div>
        <ul class="flights flyers">
            @foreach ($frequentFlyers as $p)
                <li>
                    <div><strong>{{ $p->name ?? 'Passenger #'.$p->id }}</strong><small>{{ $p->status === 'completed' ? 'Arrived at' : 'Heading to' }} {{ $p->destination }}</small></div>
                    <div class="pax"><strong>{{ $n($p->legs) }}</strong><small>flights</small></div>
                </li>
            @endforeach
        </ul>
    @endif

    <div class="section-head" id="flight-log">
        <h2>Flight log</h2>
        <span class="sub">{{ $n($flights->total()) }} {{ Str::plural('flight', $flights->total()) }} {{ $period }}, newest first</span>
    </div>
    <ul class="flights log">
        @foreach ($flights as $f)
            <li>
                <div><strong>{{ $f->dep }} &rarr; {{ $f->arr }}</strong><small>{{ collect([$airport($f->dep), $airport($f->arr)])->filter()->implode(' to ') }}</small></div>
                <div>{{ $f->callsign }}<small>{{ $f->aircraft_icao }}</small></div>
                <div class="when">{{ $f->landed_at->format('j M Y') }}<small>landed {{ $f->landed_at->format('H:i') }}Z</small></div>
                <div>{{ $hm($f->minutes) }}<small>{{ $f->distance_nm !== null ? $n($f->distance_nm).' nm' : '' }}</small></div>
                <div class="load">{{ $f->pax > 0 ? $pct($f->load).' full' : 'Empty' }}<small>{{ $f->pax > 0 ? $n($f->delivered).' to their destination' : $n($f->capacity).' seats' }}</small></div>
                <div class="pax"><strong>{{ $n($f->pax) }}</strong><small>{{ Str::plural('passenger', $f->pax) }}</small></div>
            </li>
        @endforeach
    </ul>
    @if ($flights->hasPages())
        <nav class="pager" aria-label="Flight log pages">
            <span>@if ($flights->previousPageUrl())<a href="{{ $flights->previousPageUrl() }}">&larr; Newer</a>@endif</span>
            <span>Page {{ $flights->currentPage() }} of {{ $flights->lastPage() }}</span>
            <span>@if ($flights->nextPageUrl())<a href="{{ $flights->nextPageUrl() }}">Older &rarr;</a>@endif</span>
        </nav>
    @endif
@endif
