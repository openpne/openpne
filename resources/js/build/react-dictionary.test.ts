import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reactDictionary } from './react-dictionary.ts';

const kept = (keys: string[], react: string, php: string): string[] =>
    Object.keys(reactDictionary(Object.fromEntries(keys.map((key) => [key, `ja ${key}`])), react, php));

test('a key in the source of React is kept, however it reaches t()', () => {
    assert.deepEqual(kept(['Save', "Member's page", 'Say "hi"', 'Unused'], `t('Save'); const label = 'Member\\'s page'; t("Say \\"hi\\"")`, `__('Save'); __('Member\\'s page'); __('Say "hi"'); __('Unused')`), ['Save', "Member's page", 'Say "hi"']);
});

test('a key PHP hands over untranslated is kept, one it translates itself is not', () => {
    const php = `['label' => 'Anyone can join', 'other' => "Member's choice"]; __('Mail sent.'); trans_choice(\n    'One post', 2); throw new Refused(__('It\\'s gone'));`;

    assert.deepEqual(kept(['Anyone can join', "Member's choice", 'Mail sent.', 'One post', "It's gone"], '', php), ['Anyone can join', "Member's choice"]);
});

test('a key translated in one place and handed over in another is kept', () => {
    assert.deepEqual(kept(['Invite only'], '', `__('Invite only'); return 'Invite only';`), ['Invite only']);
});

test('part of a longer string of the PHP is not the key', () => {
    assert.deepEqual(kept(['Post'], '', `'Post a comment'; __('Post')`), []);
});

test('a key of unknown use is kept: the framework answers with some, which a page says through t()', () => {
    assert.deepEqual(kept(['Server Error', 'Saved.'], '', `__('Saved.')`), ['Server Error']);
});
