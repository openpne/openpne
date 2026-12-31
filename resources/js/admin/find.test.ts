import assert from 'node:assert/strict';
import { test } from 'node:test';
import { find } from './find.ts';

const row = (label: string, url: string) => ({ label, url, inApp: true });
const rows = [
    { label: null, items: [row('ダッシュボード', '/admin')] },
    { label: 'サイトの管理', items: [row('設定', '/admin/settings'), row('配送の状況', 'https://example.com/delivery'), row('当番', '/admin/registration')] },
];
const index = {
    screens: [
        { ...row('ダッシュボード', '/admin'), within: null, words: '' },
        { ...row('設定', '/admin/settings'), within: 'サイトの管理', words: '' },
        { ...row('登録設定', '/admin/registration'), within: '設定 › 登録とメンバー', words: '入会 招待制 スパム' },
    ],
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

test('knows the rows of the sidebar before the rest has arrived, and those of packages after it', () => {
    assert.deepEqual(urls('設定', null), ['/admin/settings']);
    assert.deepEqual(urls('配送', null), ['https://example.com/delivery']);
    assert.deepEqual(urls('配送'), ['https://example.com/delivery']);
    assert.deepEqual(urls('当番'), ['/admin/registration']);
    assert.deepEqual(urls('設定'), ['/admin/settings', '/admin/registration']);
});

test('reads a word in Latin letters from its start', () => {
    const lines = { ...index, places: [{ label: 'Words offered', screen: 'Stickers', url: '/admin/stickers', words: 'Up to 50 lines, some-lines' }] };
    assert.deepEqual(urls('lin', lines), ['/admin/stickers']);
    assert.deepEqual(urls('ines', lines), []);
});
