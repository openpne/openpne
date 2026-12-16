import assert from 'node:assert/strict';
import { test } from 'node:test';
import { linkify } from './linkify.ts';

// Mirrors tests/Unit/Support/BodyTextTest.php for the shared linkify rules; escaping is not tested
// here.

test('http url becomes a url segment with the full href', () => {
    const segments = linkify('see https://example.com/x here');
    assert.deepEqual(segments, [
        { type: 'text', value: 'see ' },
        { type: 'url', href: 'https://example.com/x', visible: 'https://example.com/x' },
        { type: 'text', value: ' here' },
    ]);
});

test('www url gets an http scheme in the href, visible text unchanged', () => {
    const [, url] = linkify('go to www.example.com now');
    assert.deepEqual(url, { type: 'url', href: 'http://www.example.com', visible: 'www.example.com' });
});

test('trailing punctuation stays outside the url', () => {
    const url = linkify('visit https://example.com.').find((s) => s.type === 'url');
    assert.equal(url && url.type === 'url' && url.href, 'https://example.com');
});

test('multiple urls are each linked', () => {
    const urls = linkify('a https://a.example b http://b.example c').filter((s) => s.type === 'url');
    assert.equal(urls.length, 2);
});

test('non-http schemes are not linked', () => {
    assert.deepEqual(linkify('javascript:alert(1)'), [{ type: 'text', value: 'javascript:alert(1)' }]);
});

test('long url visible text is truncated but the href stays full', () => {
    const url = `https://example.com/${'a'.repeat(80)}`;
    const seg = linkify(url).find((s) => s.type === 'url');
    assert.ok(seg);
    assert.equal(seg.type === 'url' && seg.href, url);
    assert.ok(seg.type === 'url' && seg.visible.endsWith('...'));
    assert.equal(seg.type === 'url' && seg.visible.length, 57 + 3);
});

test('null and undefined render an empty text segment', () => {
    assert.deepEqual(linkify(null), [{ type: 'text', value: '' }]);
    assert.deepEqual(linkify(undefined), [{ type: 'text', value: '' }]);
});

test('full-width url truncation is char-based (intentional divergence from PHP mb_strwidth)', () => {
    // 50 code units (< 57) so nothing truncates here, where BodyText's display-width measure (90) would.
    const url = `http://${'あ'.repeat(40)}.jp`;
    const seg = linkify(url).find((s) => s.type === 'url');
    assert.ok(seg);
    assert.equal(seg.type === 'url' && seg.visible, url);
    assert.ok(seg.type === 'url' && !seg.visible.endsWith('...'));
});

// Shared with BodyTextTest::urlCutCases(): keep both tables identical.
const urlCutCases: [string, string, string[]][] = [
    ['hiragana after the url', 'https://youtu.be/dQw4w9WgXcQです', ['https://youtu.be/dQw4w9WgXcQ']],
    ['japanese right after the host', 'https://example.comです', ['https://example.com']],
    ['kanji after the url', 'https://example.com/a参照', ['https://example.com/a']],
    ['full-width period', 'https://example.com/a。次', ['https://example.com/a']],
    ['full-width comma', 'https://example.com/a、次', ['https://example.com/a']],
    ['full-width parentheses', '（https://example.com/a）', ['https://example.com/a']],
    ['corner brackets', '「https://example.com/a」', ['https://example.com/a']],
    ['japanese right before the url', 'こちらhttps://example.com/a', ['https://example.com/a']],
    ['ascii letter right before the url', 'xhttps://example.com/a', []],
    ['query and fragment', 'https://example.com/a?q=1&b=2#frag', ['https://example.com/a?q=1&b=2#frag']],
    [
        'percent-encoded japanese path',
        'https://ja.wikipedia.org/wiki/%E6%97%A5%E6%9C%AC%E8%AA%9E',
        ['https://ja.wikipedia.org/wiki/%E6%97%A5%E6%9C%AC%E8%AA%9E'],
    ],
    ['decoded japanese path stops at it', 'https://ja.wikipedia.org/wiki/日本語', ['https://ja.wikipedia.org/wiki/']],
    ['internationalized host', 'https://例え.jp/a', ['https://例え.jp/a']],
    ['a label mixing ascii and japanese ends the host', 'https://example.com東京.jp/path', ['https://example.com']],
    ['japanese after an internationalized host', 'https://日本語.jpです', ['https://日本語.jp']],
    ['www with an internationalized host', 'www.日本語.jp/a', ['www.日本語.jp/a']],
    ['a domain later in the sentence', 'https://example.comです。詳しくはexample.jp', ['https://example.com']],
    ['japanese then a dot and ascii', 'https://example.comを見て.NETを学ぶ', ['https://example.com']],
    ['a file name later in the sentence', 'https://nodejs.orgからNode.js 20を', ['https://nodejs.org']],
    ['two www hosts joined by japanese', 'www.a.jpとwww.b.jp', ['www.a.jp', 'www.b.jp']],
    ['internationalized label after ascii ones', 'https://sub.日本語.jp/path', ['https://sub.日本語.jp/path']],
    ['latin letters outside ascii', 'https://café.example/', ['https://café.example/']],
    ['closing parenthesis', '(https://example.com/a)', ['https://example.com/a']],
    ['closing bracket', '[https://example.com/a]', ['https://example.com/a']],
    ['trailing question and exclamation marks', 'https://example.com/a?! https://example.com/b,', ['https://example.com/a', 'https://example.com/b']],
    ['upper-case www', 'WWW.EXAMPLE.COM/a', ['WWW.EXAMPLE.COM/a']],
    ['underscore right before the url', '_https://example.com/a', []],
    ['localhost with a port', 'https://localhost:8080/x', ['https://localhost:8080/x']],
    ['ip address with a port', 'https://192.168.0.1:8080/x', ['https://192.168.0.1:8080/x']],
    ['punycode host', 'https://xn--r8jz45g.jp/a', ['https://xn--r8jz45g.jp/a']],
    ['www with japanese after', 'www.example.comです', ['www.example.com']],
    ['trailing ascii punctuation', 'https://example.com/a.', ['https://example.com/a']],
    ['ascii outside the OpenPNE 3 set kept', 'https://web.archive.org/web/*/example.com', ['https://web.archive.org/web/*/example.com']],
    ['apostrophe kept', "https://en.wikipedia.org/wiki/Schindler's_List", ["https://en.wikipedia.org/wiki/Schindler's_List"]],
    ['brackets and pipe kept', 'https://example.com/s?f[t]=1|2', ['https://example.com/s?f[t]=1|2']],
    ['upper-case scheme', 'HTTPS://EXAMPLE.COM/A', ['HTTPS://EXAMPLE.COM/A']],
    ['no unicode case folding into ascii', 'https://example.com/aſb', ['https://example.com/a']],
];

for (const [name, text, expected] of urlCutCases) {
    test(`url cut: ${name}`, () => {
        const hrefs = linkify(text).flatMap((s) => (s.type === 'url' ? [s.href] : []));
        assert.deepEqual(
            hrefs,
            expected.map((url) => (url.toLowerCase().startsWith('www.') ? `http://${url}` : url)),
        );
        assert.equal(linkify(text).map((s) => (s.type === 'url' ? s.visible : s.value)).join(''), text);
    });
}
