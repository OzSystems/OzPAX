{{-- A homepage card's figure over the last 24 hours, 7 days and 30 days (HomeStats::PERIODS). --}}
<dl class="rows">
    @foreach (['day' => 'Last 24 hours', 'week' => 'Last 7 days', 'month' => 'Last 30 days'] as $period => $label)
        <div><dt>{{ $label }}</dt><dd>{{ number_format($figures[$period]) }}</dd></div>
    @endforeach
</dl>
