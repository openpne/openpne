{{-- The page a group's tool runs inside. It is the same for everybody and draws nothing by itself: docs/internals/group-tools.md. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="{{ $policy }}">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title></title>
<style>html, body { margin: 0; height: 100%; background: transparent } iframe { display: block; border: 0; width: 100%; height: 100% }</style>
</head>
<body>
{{-- "kit" is what a tool has at hand. It runs in the inner frame, where the tool can change it: the site is not protected by anything here. --}}
@verbatim
<script type="text/plain" id="kit">
(function () {
    var outer = window.parent, port = null, waiting = [], asked = new Map(), next = 1, heard = [], versions = new Map(), words = {};
    var given, listing = 0, held = null;
    var started = new Promise(function (resolve) { given = resolve; });
    function send(message) { port ? port.postMessage(message) : waiting.push(message); }
    function ask(op, body) {
        return new Promise(function (resolve, reject) {
            var id = next++;
            if (op === 'list') { listing++; }
            asked.set(id, { op: op, resolve: resolve, reject: reject });
            send(Object.assign({ id: id, op: op }, body));
        });
    }
    function open(record) {
        versions.set(record.id, record.version);
        return { id: record.id, data: JSON.parse(record.data), by: record.by, at: record.at, roll: record.roll || null };
    }
    function failure(why) {
        var error = new Error(words[why] || words.failed || why);
        error.code = why;
        return error;
    }
    function pack(data) {
        var text = JSON.stringify(data);
        if (text === undefined) { throw new TypeError('openpne: data must be a value JSON can hold'); }
        return text;
    }
    function tell(list) {
        var records = list.map(open);
        heard.forEach(function (listener) { listener(records); });
    }
    function hear(event) {
        var message = event.data;
        if (message.op === 'records') {
            // Held while the tool waits for its list: it is not ready to draw before that.
            if (listing > 0) { held = message.records; return; }
            tell(message.records);
            return;
        }
        var call = asked.get(message.id);
        if (!call) { return; }
        asked.delete(message.id);
        message.refused ? call.reject(failure(message.refused)) : call.resolve(message.answer);
        if (call.op === 'list' && --listing === 0 && held) { setTimeout(tell, 0, held); held = null; }
    }
    window.addEventListener('message', function start(event) {
        if (event.source !== outer || !event.ports[0]) { return; }
        window.removeEventListener('message', start);
        words = event.data.words;
        port = event.ports[0];
        port.onmessage = hear;
        waiting.splice(0).forEach(function (message) { port.postMessage(message); });
        given(event.data);
    });
    var pressed = 0;
    ['pointerdown', 'keydown'].forEach(function (name) {
        window.addEventListener(name, function (event) {
            var at = event.target instanceof Element ? event.target.getBoundingClientRect() : { top: 0, height: 0 };
            pressed = name === 'pointerdown' ? event.clientY : at.top + at.height / 2;
        }, true);
    });
    function say(text, asks) {
        return new Promise(function (resolve) {
            var box = document.createElement('dialog');
            box.className = 'openpne-dialog';
            var line = document.createElement('p');
            line.textContent = String(text);
            var row = document.createElement('div');
            function button(label, answer, plain) {
                var one = document.createElement('button');
                one.type = 'button';
                one.textContent = label;
                if (plain) { one.className = 'secondary'; }
                one.onclick = function () { box.close(); resolve(answer); };
                row.appendChild(one);
                return one;
            }
            if (asks) { button(words.cancel || 'Cancel', false, true); }
            var yes = button(asks ? words.ok || 'OK' : words.close || 'Close', true);
            box.addEventListener('close', function () { box.remove(); resolve(false); });
            box.append(line, row);
            document.body.appendChild(box);
            box.showModal();
            // The frame is as tall as the tool, so its middle can be far off the screen: the box goes where was pressed.
            box.style.marginTop = Math.max(16, Math.min(pressed - box.offsetHeight / 2, window.innerHeight - box.offsetHeight - 16)) + 'px';
            yes.focus();
        });
    }
    var kit = {
        me: function () { return started.then(function (start) { return start.me; }); },
        people: function () { return started.then(function (start) { return start.people; }); },
        records: function () { return ask('list').then(function (records) { return records.map(open); }); },
        add: function (data) { return ask('add', { data: pack(data) }).then(open); },
        roll: function (count, sides, data) { return ask('roll', { count: count, sides: sides, data: pack(data === undefined ? null : data) }).then(open); },
        change: function (id, data) { return ask('change', { record: id, data: pack(data), version: versions.get(id) || 0 }).then(open); },
        remove: function (id) { return ask('remove', { record: id }).then(function () {}); },
        onChange: function (listener) { heard.push(listener); },
        confirm: function (text) { return say(text, true); },
        alert: function (text) { return say(text, false).then(function () {}); },
    };
    Object.defineProperty(window, 'openpne', { value: Object.freeze(kit) });
    window.alert = kit.alert;
    function fault(text) { send({ op: 'fault', text: String(text).slice(0, 300) }); }
    window.addEventListener('error', function (event) { if (event.message) { fault(event.message); } });
    window.addEventListener('unhandledrejection', function (event) {
        var why = event.reason;
        // A record that was not kept, and the tool did not say so.
        if (why && why.code) { event.preventDefault(); say(why.message, false); return; }
        fault(why && why.message ? why.message : why);
    });
    document.addEventListener('securitypolicyviolation', function (event) {
        // Its words come with the start, which can be later than the first of these.
        started.then(function () { fault(words.blocked + ' ' + event.blockedURI + ' (' + event.effectiveDirective + ')'); });
    });
    document.addEventListener('DOMContentLoaded', function () {
        var last = 0;
        function measure() {
            var height = Math.ceil(document.body.getBoundingClientRect().height + parseFloat(getComputedStyle(document.body).marginTop) + parseFloat(getComputedStyle(document.body).marginBottom));
            if (height !== last) { last = height; send({ op: 'height', height: height }); }
        }
        new ResizeObserver(measure).observe(document.body);
        measure();
    });
    // No policy of a browser stops WebRTC, which would tell its other end the address a person comes from. A page inside this
    // one would have it anew, so none is let load: they are taken away in the same turn they are put in.
    ['RTCPeerConnection', 'webkitRTCPeerConnection', 'RTCDataChannel', 'WebTransport'].forEach(function (name) { delete window[name]; });
    var all = Document.prototype.querySelectorAll, take = Element.prototype.remove, each = Array.prototype.forEach, attach = Element.prototype.attachShadow, call = Function.prototype.call;
    var within = call.bind(all), away = call.bind(take), over = call.bind(each), shadow = call.bind(attach);
    var withinRoot = call.bind(DocumentFragment.prototype.querySelectorAll), watch = call.bind(MutationObserver.prototype.observe);
    function guard(root, find) {
        watch(new MutationObserver(function () { over(find(root, 'iframe, frame, object, embed'), function (one) { away(one); }); }), root, { childList: true, subtree: true });
    }
    guard(document, within);
    Element.prototype.attachShadow = function (options) { var root = shadow(this, options); guard(root, withinRoot); return root; };
    outer.postMessage('ready', '*');
})();
</script>
<style id="look" type="text/plain">
:root { color-scheme: light }
:root[data-mode=dark] { color-scheme: dark }
*, ::before, ::after { box-sizing: border-box }
body { margin: 0; padding: 16px; background: var(--card); color: var(--foreground); font: 16px/1.6 var(--font); overflow-wrap: anywhere }
h1, h2, h3 { line-height: 1.35; margin: 1.2em 0 .5em; font-weight: 700 }
h1 { font-size: 20px } h2 { font-size: 18px } h3 { font-size: 16px }
body > :first-child, style + *, body > style + * > :first-child { margin-top: 0 } body > :last-child { margin-bottom: 0 }
button { font: inherit; min-height: 44px; padding: 8px 16px; border: 1px solid transparent; border-radius: 8px; background: var(--primary); color: var(--primary-foreground); cursor: pointer }
button.secondary { background: var(--secondary); color: var(--secondary-foreground) }
button.danger { background: var(--destructive); color: var(--destructive-foreground) }
button:disabled { opacity: .5; cursor: default }
input:not([type=checkbox], [type=radio], [type=range], [type=color]), select, textarea { font: inherit; min-height: 44px; max-width: 100%; padding: 8px 12px; border: 1px solid var(--field-border); border-radius: 8px; background: var(--field); color: var(--foreground) }
input[type=checkbox], input[type=radio] { width: 20px; height: 20px; accent-color: var(--link); vertical-align: middle }
:focus-visible { outline: 2px solid var(--ring); outline-offset: 2px }
table { border-collapse: collapse; width: 100% } th, td { padding: 8px; border-bottom: 1px solid var(--border); text-align: start }
.muted { color: var(--muted-foreground); font-size: 14px }
.openpne-dialog { max-width: min(420px, calc(100vw - 32px)); padding: 20px; border: 1px solid var(--border); border-radius: 12px; background: var(--card); color: var(--foreground) }
.openpne-dialog::backdrop { background: rgb(0 0 0 / .4) }
.openpne-dialog p { margin: 0 0 16px; white-space: pre-line } .openpne-dialog div { display: flex; justify-content: flex-end; gap: 8px }
</style>
<script>
(function () {
    'use strict';
    // The header or the frame around this page makes its origin one of nobody's. Without that, nothing runs here.
    if (window.parent === window || window.origin !== 'null') { return; }
    var host = window.parent;
    var text = function (id) { return document.getElementById(id).textContent; };
    var escape = function (value) { return String(value).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); };
    // Hinders, and does not prevent: a page inside the tool's could tell a server of its author's where people come from, by
    // WebRTC or by a bare connection, which no policy covers (docs/internals/group-tools.md, "What is left").
    var quiet = function (html) { return html.replace(/<(\/?)(iframe|frame|frameset|object|embed|link)\b/gi, '<$1x-$2'); };
    var WRITES = ['add', 'roll', 'change', 'remove'];

    window.addEventListener('message', function start(event) {
        if (event.source !== host || !event.ports[0]) { return; }
        window.removeEventListener('message', start);
        var given = event.data, site = event.ports[0], toTool = null;
        var colors = Object.keys(given.look).map(function (name) { return name + ':' + given.look[name]; }).join(';');

        var frame = document.createElement('iframe');
        frame.setAttribute('sandbox', 'allow-scripts allow-forms');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.title = given.name;
        document.documentElement.style.colorScheme = given.dark ? 'dark' : 'light';

        window.addEventListener('message', function ready(event) {
            if (event.source !== frame.contentWindow || event.data !== 'ready' || toTool !== null) { return; }
            var channel = new MessageChannel();
            toTool = channel.port1;
            toTool.onmessage = function (event) {
                var asked = event.data;
                if (asked === null || typeof asked !== 'object') { return; }
                // Opening a tool writes nothing in one's name: it takes a press or a key in the tool first. This page's own
                // activation is asked, which the tool cannot reach and a press elsewhere on the site does not give.
                if (WRITES.indexOf(asked.op) !== -1 && navigator.userActivation && !navigator.userActivation.hasBeenActive) {
                    toTool.postMessage({ id: asked.id, refused: 'untouched' });
                    return;
                }
                site.postMessage(asked);
            };
            site.onmessage = function (event) { toTool.postMessage(event.data); };
            frame.contentWindow.postMessage({ me: given.me, people: given.people, words: given.words }, '*', [channel.port2]);
        });
        frame.srcdoc = '<!DOCTYPE html><html lang="' + escape(given.lang) + '" data-mode="' + (given.dark ? 'dark' : 'light') + '" style="' + escape(colors) + '"><head><meta charset="utf-8">'
            + '<meta name="viewport" content="width=device-width, initial-scale=1"><style>' + text('look') + '</style><script>' + text('kit') + '<' + '/script>' + quiet(given.html);
        document.body.appendChild(frame);
    });
    host.postMessage('openpne-tool-frame', '*');
})();
</script>
@endverbatim
</body>
</html>
