@extends('home.paper.frame')
@php
    // One or two digits stand side by side in a line that runs down; more are set upright one by one, as a newspaper does.
    $down = fn (string $text): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString((string) preg_replace_callback(
        '/(?<![0-9A-Za-z&#;])([0-9]+)(?![0-9A-Za-z;])/',
        fn (array $m): string => strlen($m[1]) === 1 ? mb_convert_kana($m[1], 'N') : (strlen($m[1]) === 2 ? "<span class=\"tcy\">{$m[1]}</span>" : mb_convert_kana($m[1], 'N')),
        // Upright marks, and no gap beside a number: the writer's space was for a line that runs across.
        e(strtr((string) preg_replace('/(?<=[0-9]) (?=[\p{Han}\p{Hiragana}\p{Katakana}])|(?<=[\p{Han}\p{Hiragana}\p{Katakana}、。]) (?=[0-9])/u', '', $text), ['?' => '？', '!' => '！'])),
    ));
@endphp

@section('style')
    /* Three tiers of 20 characters, read down and to the left. */
    .page { font-size: 11.2pt; line-height: 1.72 }
    .window { height: 262mm; overflow: hidden }
    .flow { writing-mode: vertical-rl; width: 186mm; height: 262mm; column-count: 3; column-gap: 8mm; column-fill: auto; text-align: justify; widows: 2; orphans: 2 }
    .tcy { text-combine-upright: all }
    header { margin-left: 6mm; line-height: 1.25 }
    header h1 { font-size: 27pt }
    header p { font-size: 13pt; font-weight: 700 }
    article { padding-right: 3mm; margin-left: 4mm; border-right: .2mm solid #000 }
    .top { break-inside: avoid; break-after: avoid }
    h2 { font-size: 16pt; line-height: 1.4; margin-left: 1.5mm; text-align: start }
    .by { font-size: 10pt; text-align: start }
    figure { break-inside: avoid; margin: 0 2mm 0 2.5mm }
    figure img { height: 100%; max-height: 82mm; width: auto; max-width: none }
    /* Words of some length go on below a smaller picture; a line or two would leave a hole there. */
    figure.small { float: left; width: 62mm; margin: 0 1mm 3mm 2.5mm }
    figure.small img { width: 100%; height: auto; max-height: 46mm; object-fit: contain }
    article { display: flow-root }
    .answer { padding-top: 1em; text-indent: -1em }
    .coming { padding-right: 3mm; margin-left: 4mm; border-right: .2mm solid #000 }
    .coming ul { list-style: none }
    .coming li { break-inside: avoid; margin-left: 1.5mm; text-align: start }
    footer { position: absolute; left: 12mm; right: 12mm; bottom: 7mm; display: flex; justify-content: space-between; align-items: end; gap: 10mm; font-size: 8pt; line-height: 1.4 }
    footer .number { white-space: nowrap; font-size: 10pt }
@endsection

@section('paper')
    <main class="page">
        <div class="window"><div class="flow">
            <header><h1>{{ $down($month->format('Y年n月')) }}</h1><p>{{ $down(sns_name()) }}</p></header>
            {{-- The best first, as on a front page, then by the days. --}}
            @foreach (collect($stories)->take(1)->concat(collect($stories)->skip(1)->sortBy(fn ($story) => $story->day)) as $story)
                <article>
                    <div class="top">
                        @if ($story->title !== '') <h2>{{ $down($story->title) }}</h2> @endif
                        <p class="by">{{ $down($story->day->format('n月j日')) }}　{{ $down($story->author) }}@if ($placed && $story->group !== '')　{{ $down($story->group) }}@endif</p>
                    </div>
                    @if ($story->pictures !== []) <figure class="{{ ! $loop->first && mb_strlen(implode('', $story->paragraphs)) > 100 ? 'small' : '' }}"><img src="{{ $story->pictures[0]['url'] }}" alt=""></figure> @endif
                    @foreach ($story->lines as $line) @if ($line['before']) <p class="answer">{{ $down($line['name']) }}「{{ $down($line['text']) }}」</p> @endif @endforeach
                    @foreach ($story->paragraphs as $paragraph) <p>{{ $down($paragraph) }}</p> @endforeach
                    @foreach ($story->lines as $line) @unless ($line['before']) <p class="answer">{{ $down($line['name']) }}「{{ $down($line['text']) }}」</p> @endunless @endforeach
                </article>
            @endforeach
            @if ($coming->isNotEmpty())
                <section class="coming">
                    <h2>{{ $down($month->addMonth()->format('n')) }}月の予定</h2>
                    <ul>
                        @foreach ($coming as $event)
                            <li><b>{{ $down($event->open_date->format('n月j日')) }}（{{ $event->open_date->locale('ja')->isoFormat('dd') }}）　{{ $down($event->name) }}</b><br>{{ $down(implode('　', array_filter([$event->open_time ? str_replace('時00分', '時', (string) preg_replace('/^0?(\d+):(\d+).*/', '$1時$2分から', $event->open_time)) : '', $event->area]))) }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div></div>
        <footer><span>@include('home.paper.notice')</span><span class="number"></span></footer>
    </main>
@endsection

@section('arrange')
    /* A picture that would go to the next tier and leave a hole is drawn as wide as what is left, down to 50 mm. */
    const flow = document.querySelector('.flow');
    const mm = 96 / 25.4;
    for (const figure of document.querySelectorAll('figure:not(.small)')) {
        const top = figure.previousElementSibling;
        const wide = figure.getBoundingClientRect().width + top.getBoundingClientRect().width + 12 * mm;
        const tiers = [...figure.closest('article').previousElementSibling?.getClientRects() ?? []];
        const last = tiers.at(-1);
        const left = last ? last.left - flow.getBoundingClientRect().left : Infinity;
        const room = left - top.getBoundingClientRect().width - 12 * mm;
        if (left < wide && room > 50 * mm) { const image = figure.firstElementChild; image.style.cssText = `width: ${room}px; height: auto`; }
    }
    paginate(true);
@endsection
