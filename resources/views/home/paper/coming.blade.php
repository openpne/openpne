{{-- What is still to come is no part of the month told above it, so it stands apart under a heading of its own. --}}
@if ($coming->isNotEmpty())
    <section class="coming">
        <h2>{{ $month->addMonth()->format('n') }}月の予定</h2>
        <ul>
            @foreach ($coming as $event)
                <li>
                    <b class="date">{{ $event->open_date->format('n月j日') }}（{{ $event->open_date->locale('ja')->isoFormat('dd') }}）</b>
                    <span class="what"><b>{{ $event->name }}</b><br>{{ implode('　', array_filter([$event->open_time ? \Illuminate\Support\Str::of($event->open_time)->substr(0, 5)->ltrim('0')->toString().' から' : '', $event->area])) }}</span>
                </li>
            @endforeach
        </ul>
    </section>
@endif
