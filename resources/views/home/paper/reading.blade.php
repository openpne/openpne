@extends('home.paper.frame')

@section('style')
    /* 14 points and one column, for eyes that find a newspaper small. Every post whole, in the order of the days. */
    .page { font-size: 14pt; line-height: 1.75 }
    .window { height: 260mm; overflow: hidden }
    .flow { height: 260mm; columns: 1; column-width: 186mm; column-gap: 10mm; column-fill: auto; widows: 2; orphans: 2 }
    header { margin-bottom: 7mm }
    header h1 { font-size: 30pt; line-height: 1.25 }
    header p { font-size: 15pt; font-weight: 700 }
    article { padding-top: 5mm; margin-bottom: 7mm; border-top: .3mm solid #000 }
    .top { break-inside: avoid; break-after: avoid }
    h2 { font-size: 20pt; line-height: 1.4 }
    .by { font-size: 12pt; margin-bottom: 2mm }
    .by b { font-size: 14pt; color: #000 }
    figure { display: flex; gap: 4mm; break-inside: avoid; margin: 3mm 0 }
    figure img { min-width: 0; max-height: 74mm; object-fit: contain; object-position: left top }
    figure.many img { flex: 1 1 0; max-height: 60mm }
    article p + p { margin-top: 1.5mm }
    .answer { padding-left: 1em; text-indent: -1em }
    .coming { break-inside: avoid; padding-top: 5mm; border-top: .3mm solid #000 }
    .coming ul { list-style: none }
    .coming li { display: flex; gap: 5mm; padding: 2mm 0; line-height: 1.5; break-inside: avoid }
    .coming .date { white-space: nowrap; min-width: 7.2em }
    footer { position: absolute; left: 12mm; right: 12mm; bottom: 7mm; display: flex; justify-content: space-between; align-items: end; gap: 10mm; font-size: 8.5pt; line-height: 1.4 }
    footer .number { white-space: nowrap; font-size: 10pt }
@endsection

@section('paper')
    <main class="page">
        <div class="window"><div class="flow">
            <header><p>{{ sns_name() }}</p><h1>{{ $month->format('Y年n月') }}</h1></header>
            @foreach (collect($stories)->sortBy(fn ($story) => $story->day) as $story)
                <article>
                    <div class="top">
                        <p class="by"><b>{{ $story->day->format('n月j日') }}（{{ $story->day->locale('ja')->isoFormat('dd') }}）</b>　{{ $story->author }}@if ($placed && $story->group !== '')　{{ $story->group }}@endif</p>
                        @if ($story->title !== '') <h2>{{ $story->title }}</h2> @endif
                        @if ($story->pictures !== [])
                            <figure class="{{ count($story->pictures) > 1 ? 'many' : '' }}">@foreach ($story->pictures as $picture)<img src="{{ $picture['url'] }}" alt="">@endforeach</figure>
                        @endif
                    </div>
                    @foreach ($story->lines as $line) @if ($line['before']) <p class="answer">{{ $line['name'] }}「{{ $line['text'] }}」</p> @endif @endforeach
                    @foreach ($story->paragraphs as $paragraph) <p>{{ $paragraph }}</p> @endforeach
                    @foreach ($story->lines as $line) @unless ($line['before']) <p class="answer">{{ $line['name'] }}「{{ $line['text'] }}」</p> @endunless @endforeach
                </article>
            @endforeach
            @include('home.paper.coming')
        </div></div>
        <footer><span>@include('home.paper.notice')</span><span class="number"></span></footer>
    </main>
@endsection

@section('arrange')
    paginate(false);
@endsection
