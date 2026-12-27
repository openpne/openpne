@extends('home.paper.frame')

@section('style')
    /* One side of one sheet. --s is found by the script: as many posts as fit, then as large as they fit. */
    .page { --s: 1; display: flex; flex-direction: column; font-size: calc(10.5pt * var(--s)); line-height: 1.6 }
    header { display: flex; justify-content: space-between; align-items: baseline; padding-bottom: 2mm; margin-bottom: 4mm; border-bottom: .5mm solid #000 }
    header h1 { font-size: 24pt; line-height: 1.2 }
    header p { font-size: 13pt; font-weight: 700 }
    .lead:has(.photo) { display: grid; grid-template-columns: 104mm 1fr; column-gap: 6mm }
    .lead .photo img { max-height: 100mm }
    /* Beside more posts it is smaller. */
    .lead:has(.photo):has(~ .rest article:nth-child(4)) { grid-template-columns: 88mm 1fr }
    .lead.wide { display: block }
    .lead.wide .photo { margin-bottom: 3mm }
    .lead.wide .photo img { max-height: 124mm }
    h2 { font-size: 1.3em; line-height: 1.35 }
    .lead h2 { font-size: 1.7em; margin-bottom: 1mm }
    .lead .body.short { font-size: 1.4em }
    .by { font-size: .86em }
    .rest { columns: 2; column-gap: 8mm; margin-top: 4mm; padding-top: 4mm; border-top: .2mm solid #000 }
    .rest article { break-inside: avoid; padding-bottom: 4mm }
    .rest article { display: flow-root }
    .rest .photo { float: left; width: 40%; margin: 1mm 3mm 1mm 0 }
    .rest .photo img { max-height: 45mm }
    .answer { padding-left: 1em; text-indent: -1em }
    .coming { margin-top: auto; padding-top: 3mm; border-top: .2mm solid #000 }
    .coming ul:has(li:nth-child(4)) { columns: 2; column-gap: 8mm; }
    .coming ul { list-style: none; margin-top: 1mm }
    .coming li { display: flex; gap: 3mm; break-inside: avoid; padding: 1mm 0; line-height: 1.45 }
    .coming .date { white-space: nowrap; min-width: 6.4em }
    footer { margin-top: 3mm; font-size: 7.5pt; line-height: 1.45; color: #333 }
@endsection

@section('paper')
    <main class="page">
        <header><h1>{{ $month->format('Y年n月') }}</h1><p>{{ sns_name() }}</p></header>
        @foreach ($stories as $n => $story)
            @if ($n === 1) <div class="rest"> @endif
            <article class="{{ $n === 0 ? 'lead' : '' }}">
                @if ($story->pictures !== []) <div class="photo"><img src="{{ $story->pictures[0]['url'] }}" alt=""></div> @endif
                <div class="words">
                @if ($story->title !== '') <h2>{{ $story->title }}</h2> @endif
                @foreach ($story->lines as $line) @if ($line['before']) <p class="answer">{{ $line['name'] }}「{{ $line['text'] }}」</p> @endif @endforeach
                @if ($story->paragraphs !== [])
                    <p class="body" data-text="{{ preg_replace('/([。！？」])　/u', '$1', implode('　', $story->paragraphs)) }}"></p>
                @endif
                <p class="by">{{ $story->day->format('n月j日') }}　{{ $story->author }}@if ($placed && $story->group !== '')　{{ $story->group }}@endif</p>
                @foreach ($story->lines as $line) @unless ($line['before']) <p class="answer">{{ $line['name'] }}「{{ $line['text'] }}」</p> @endunless @endforeach
                </div>
            </article>
            @if ($n > 0 && $loop->last) </div> @endif
        @endforeach
        @include('home.paper.coming')
        <footer>@include('home.paper.notice')</footer>
    </main>
@endsection

@section('arrange')
    const page = document.querySelector('.page');
    const rest = [...page.querySelectorAll('.rest article')];
    /* Cut at the end of a sentence, and said to be cut: words that stop midway can turn into others. */
    const cut = (text, most) => {
        if (text.length <= most) return text;
        const sentences = text.slice(0, most).match(/^[\s\S]*[。！？!?」]/u);
        return (sentences ? sentences[0] : text.slice(0, most) + '…') + '（つづきはサイトで）';
    };
    const lay = (posts, most, size) => {
        page.style.setProperty('--s', size);
        rest.forEach((post, n) => { post.hidden = n >= posts; });
        page.querySelectorAll('.body').forEach((body) => { body.classList.toggle('short', body.dataset.text.length < 60); body.textContent = cut(body.dataset.text, body.closest('.lead') ? most * 1.6 : most); });
        return page.scrollHeight <= page.clientHeight;
    };
    /* With little to tell, the photograph takes the width of the sheet. */
    const lead = page.querySelector('.lead');
    lead.classList.toggle('wide', rest.length < 4);
    if (! lay(rest.length, 2000, 1.15)) lead.classList.remove('wide');
    const lengths = [2000, 320, 200, 120, 80];
    const [posts, most] = (() => {
        for (let posts = Math.min(rest.length, 8); posts >= 0; posts--) {
            for (const most of posts > 4 ? lengths.slice(0, 4) : lengths) if (lay(posts, most, 1)) return [posts, most];
        }
        return [0, 80];
    })();
    let [low, high] = [1, 1.6];
    for (let n = 0; n < 8; n++) { const size = (low + high) / 2; if (lay(posts, most, size)) low = size; else high = size; }
    lay(posts, most, low);
@endsection
