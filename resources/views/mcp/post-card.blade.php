{{-- One file with nothing to fetch: it is drawn in a frame that may load nothing (docs/internals/mcp.md, "Cards"). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>OpenPNE</title>
<style>
:root {
    color-scheme: light dark;
    --ink: var(--color-text-primary, light-dark(#292725, #f4f3f1));
    --soft: var(--color-text-secondary, light-dark(#66625d, #a9a6a1));
    --line: var(--color-border-primary, light-dark(#dedcd8, #3b3936));
    --field: light-dark(#8d8a85, #7b7772);
    --bar: light-dark(#f1f0ed, #2e2c2a);
    --mine: light-dark(#0b63ce, #6ea8f7);
    --mine-bar: light-dark(#dbe8f9, #22395a);
    --on-mine: light-dark(#fff, #14202f);
    --bad: light-dark(#b3261e, #f19a92);
}
:root[data-theme=light] { color-scheme: light; }
:root[data-theme=dark] { color-scheme: dark; }
* { box-sizing: border-box; }
html { background: transparent; }
body { margin: 0; padding: 12px 14px; color: var(--ink); font: 14px/1.5 var(--font-sans, system-ui, sans-serif); overflow-wrap: anywhere; }
p, h2, ul { margin: 0; padding: 0; }
ul { list-style: none; }
h2 { font-size: 15px; font-weight: 600; }
.soft { color: var(--soft); font-size: 13px; }
.bad { color: var(--bad); font-size: 13px; }
.item + .item { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--line); }
.day { font-weight: 600; font-size: 13px; }
.options { margin-top: 8px; display: grid; gap: 6px; }
button { font: inherit; color: inherit; background: none; border: 1px solid var(--field); border-radius: 8px; min-height: 44px; padding: 8px 16px; cursor: pointer; }
button:focus-visible { outline: 2px solid var(--mine); outline-offset: 2px; }
button:disabled { cursor: progress; opacity: .55; }
button.go { background: var(--mine); border-color: var(--mine); color: var(--on-mine); font-weight: 600; }
button.text { border: 0; padding: 0; min-height: 36px; color: var(--mine); }
button.text:hover { text-decoration: underline; }
.choice { position: relative; isolation: isolate; overflow: hidden; display: flex; align-items: center; gap: 10px; width: 100%; min-height: 44px; padding: 6px 12px; text-align: left; border: 1px solid var(--line); border-radius: 8px; }
button.choice { border-color: var(--field); }
button.choice:hover { border-color: var(--mine); }
.choice .share { position: absolute; z-index: -1; inset: 0 auto 0 0; background: var(--bar); }
.choice.mine .share { background: var(--mine-bar); }
.choice .grow { flex: 1; min-width: 0; }
.choice .names { display: block; }
.mark { flex: none; width: 20px; height: 20px; border: 1px solid var(--field); border-radius: 50%; display: grid; place-items: center; }
.many .mark { border-radius: 5px; }
.mine .mark { background: var(--mine); border-color: var(--mine); color: var(--on-mine); }
.mark svg { width: 13px; height: 13px; }
.count { font-variant-numeric: tabular-nums; white-space: nowrap; }
.press { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 8px; }
.slots > li { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; padding: 8px 0; border-top: 1px solid var(--line); }
.slots { margin-top: 8px; border-bottom: 1px solid var(--line); }
.slots .grow { flex: 1 1 10em; min-width: 0; }
.foot { margin-top: 6px; }
.hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
@media (forced-colors: active) { .choice.mine { border: 2px solid Highlight; } }
</style>
</head>
<body>
<main id="card"></main>
<script type="application/json" id="texts">{!! json_encode($texts, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
<script>{!! $script !!}</script>
</body>
</html>
