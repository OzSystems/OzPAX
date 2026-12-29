<ul class="flights">
    @foreach ($flights as $f)
        <li>
            <div><strong>{{ $f->dep }} &rarr; {{ $f->arr }}</strong><small>{{ collect([$airport($f->dep), $airport($f->arr)])->filter()->implode(' to ') }}</small></div>
            <div>{{ $f->callsign }}<small>{{ $f->aircraft_icao }}</small></div>
            <div class="when">{{ $f->landed_at->format('j M Y') }}<small>landed {{ $f->landed_at->format('H:i') }}Z</small></div>
            <div class="pax"><strong>{{ $n($f->pax) }}</strong><small>{{ Str::plural('passenger', $f->pax) }}</small></div>
        </li>
    @endforeach
</ul>
