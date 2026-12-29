import assert from 'node:assert/strict';
import { test } from 'node:test';
import { find } from './find.ts';

const row = (label: string, url: string) => ({ label, url, inApp: true });
const rows = [
    { label: null, items: [row('ダッシュボード', '/admin')] },
    { label: '設定', items: [row('登録設定', '/admin/registration'), row('リンクプレビュー設定', '/admin/links')] },
];
const index = {
    screens: { '/admin/registration': '入会 招待制 スパム' },
    places: [
        { label: 'CAPTCHAを必須にする', screen: '登録設定', url: '/admin/registration#captcha', words: 'ボットよけの確認です。' },
        { label: '登録の受け付け方', screen: '登録設定', url: '/admin/registration#mode', words: '招待制' },
    ],
    records: [],
};
const urls = (text: string, with_: typeof index | null = index) => find(text, rows, with_).map((hit) => hit.row.url);

test('takes letters a reader takes for the same', () => {
    assert.deepEqual(urls('ｃａｐｔｃｈａ'), ['/admin/registration#captcha']);
    assert.deepEqual(urls('だっしゅ'), ['/admin']);
});

test('puts the screens before the settings', () => {
    assert.deepEqual(urls('登録'), ['/admin/registration', '/admin/registration#mode']);
    assert.deepEqual(urls('招待制'), ['/admin/registration', '/admin/registration#mode']);
});

test('asks for every word, wherever each stands', () => {
    assert.deepEqual(urls('登録　ボット'), ['/admin/registration#captcha']);
    assert.deepEqual(urls('登録 ありません'), []);
    assert.deepEqual(urls('  '), []);
});

test('knows the names of the screens before the rest has arrived', () => {
    assert.deepEqual(urls('プレビュー', null), ['/admin/links']);
});

test('reads a word in Latin letters from its start', () => {
    const lines = { ...index, places: [{ label: 'Words offered', screen: 'Stickers', url: '/admin/stickers', words: 'Up to 50 lines, some-lines' }] };
    assert.deepEqual(urls('lin', lines), ['/admin/stickers']);
    assert.deepEqual(urls('ines', lines), []);
});
