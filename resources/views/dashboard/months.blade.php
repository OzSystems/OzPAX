{{-- One bar a month of $key ('flights' or 'pax'); the months before it was recorded say so --}}
@php
    $peak = max(1, max(array_column($monthly, $key)));
    $missing = $from === null ? 0 : count(array_filter($monthly, fn ($m) => $m['end']->lte($from)));
@endphp
<div class="panel chart">
    <div class="cols">
        @if ($missing > 0)
            <div class="no-data" style="grid-column: span {{ $missing }}"><span>No data available{{ $missing < 12 ? ' before '.$from->format('j M Y') : '' }}</span></div>
        @endif
        @foreach (array_slice($monthly, $missing) as $m)
            <div class="col {{ $m[$key] === 0 ? 'empty' : '' }}" style="--h: {{ round($m[$key] / $peak * 100, 1) }}%" tabindex="0">
                <span class="col-bar"></span>
                @if ($m[$key] > 0)<span class="col-label">{{ $n($m[$key]) }}</span>@endif
                <span class="tip">{{ $m['long'] }}: @if ($key === 'pax'){{ $n($m['pax']) }} {{ Str::plural('passenger', $m['pax']) }} on @endif{{ $n($m['flights']) }} {{ Str::plural('flight', $m['flights']) }}</span>
            </div>
        @endforeach
    </div>
    <div class="months">
        @foreach ($monthly as $m)
            <span class="{{ $m['current'] ? 'this-month' : '' }}">{{ $m['label'] }}</span>
        @endforeach
    </div>
</div>
