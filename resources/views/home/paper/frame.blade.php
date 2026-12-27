@php \App\Support\ScriptPolicy::open(); @endphp
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ sns_name() }} {{ $month->format('Y年n月') }}</title>
    <style>
        /* No margin on the sheet: the page draws its own, and a browser then has no room for its address and date lines. */
        @page { size: A4 portrait; margin: 0 }
        * { box-sizing: border-box; margin: 0; padding: 0 }
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact }
        /* Faces made to be read on paper first; "Yu Gothic" by itself prints thin on Windows. */
        body { font-family: "Hiragino Sans", "BIZ UDPGothic", "Yu Gothic Medium", "Noto Sans CJK JP", "Noto Sans JP", sans-serif; color: #000; background: #ddd; line-break: strict; overflow-wrap: anywhere }
        .page { position: relative; width: 210mm; height: 297mm; padding: 13mm 12mm 12mm; margin: 0 auto 6mm; background: #fff; overflow: hidden; break-after: page; break-inside: avoid }
        .page:last-of-type { break-after: auto }
        h1, h2 { word-break: auto-phrase; text-wrap: pretty }
        [hidden] { display: none !important }
        img { display: block; max-width: 100% }
        .by { color: #333 }
        .tools { position: sticky; top: 0; z-index: 1; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; padding: 10px 16px; margin-bottom: 6mm; background: #fff; border-bottom: 1px solid #888; font-size: 16px }
        .tools button { font: inherit; padding: 6px 20px }
        .tools [aria-current] { font-weight: 700; color: inherit; text-decoration: none }
        @media print { body { background: none } .tools { display: none } .page { margin: 0 } }
        @yield('style')
    </style>
</head>
<body>
    <nav class="tools">
        @foreach (['sheet' => '1 枚にまとめる', 'reading' => '大きな字で読む', 'vertical' => '縦書き'] as $name => $label)
            <a href="{{ route('home.paper', [$month->year, $month->month, $name]) }}" @if (request()->route('layout') === $name) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
        <button type="button" id="print">印刷する</button>
    </nav>
    @yield('paper')
    <script {!! \App\Support\ScriptPolicy::attribute() !!}>
        const ready = Promise.all([document.fonts.ready, ...[...document.images].map((image) => image.decode().catch(() => image.closest('figure, .photo')?.remove()))]);
        /* Shows one long flow of columns through a window on each page. `down`: the columns stand one below another. */
        function paginate(down) {
            const first = document.querySelector('.page');
            const flow = first.querySelector('.flow');
            const [step, length] = [(down ? flow.clientHeight : flow.clientWidth) + parseFloat(getComputedStyle(flow).columnGap), down ? flow.scrollHeight : flow.scrollWidth];
            const pages = Math.max(1, Math.ceil((length - 2) / step));
            for (let n = pages - 1; n > 0; n--) {
                const page = first.cloneNode(true);
                page.querySelector('.flow').style.transform = `translate${down ? 'Y' : 'X'}(${-n * step}px)`;
                first.after(page);
            }
            document.querySelectorAll('.page').forEach((page, n) => { page.querySelector('.number').textContent = `${n + 1} / ${pages}`; });
        }
        ready.then(() => { @yield('arrange') document.documentElement.dataset.arranged = ''; });
        document.getElementById('print').addEventListener('click', () => ready.then(() => window.print()));
    </script>
</body>
</html>
